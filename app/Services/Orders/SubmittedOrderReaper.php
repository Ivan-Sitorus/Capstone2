<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Services\Stock\StockReservationService;
use App\Support\Database\SqliteRetry;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reaper for submitted customer orders the cashier never accepted.
 *
 * A submitted order already has its payment method chosen by the customer but
 * has not been accepted by the cashier yet. It must be accepted within
 * `limits.customer_acceptance_ttl_minutes` (default 15 minutes) or it is
 * cancelled automatically and its active stock reservation is released.
 *
 * Because there is no dedicated submitted_at column, the TTL clock is the
 * order's `updated_at`, which is stamped by the draft -> submitted transition.
 * Submitted-state writes (proof upload/resubmit, QRIS rejection) preserve
 * `updated_at` so they cannot extend the acceptance window.
 *
 * Race safety: the cancel is a conditional update `WHERE status = submitted`
 * (and still due); a concurrent cashier acceptance changes the status first,
 * so the reaper matches zero rows and never overwrites an accepted order.
 *
 * Transaction: per-order conditional update + reservation release; read-only
 * probe otherwise.
 * Side effects: orders, stock_reservations.
 * Caller: order placement actions, MenuStockService availability decorator,
 * expiry command.
 */
final class SubmittedOrderReaper
{
    /** Default customer acceptance window in minutes. */
    public const DEFAULT_TTL_MINUTES = 15;

    public const REJECTION_NOTE = 'Tidak diterima kasir (kedaluwarsa)';

    public static function ttlMinutes(): int
    {
        return max(1, (int) config(
            'limits.customer_acceptance_ttl_minutes',
            self::DEFAULT_TTL_MINUTES,
        ));
    }

    /**
     * Batas bawah `updated_at` untuk submitted order yang masih boleh
     * diterima: order dengan `updated_at <= cutoff` sudah kedaluwarsa meski
     * reaper belum sempat berjalan.
     */
    public static function cutoff(): Carbon
    {
        return now()->subMinutes(self::ttlMinutes());
    }

    /**
     * Cancel stale submitted orders on the request path, bounded per call and
     * at most once per HTTP request. Maintenance must never break a sale;
     * failures are reported and the next request retries.
     */
    public function reapOpportunistically(): int
    {
        if (! (bool) config('stock.opportunistic_release.enabled', true)) {
            return 0;
        }

        $request = app()->bound('request') ? app('request') : null;
        $guardKey = 'submitted_order_reaper.reaped';

        if ($request instanceof Request && $request->attributes->getBoolean($guardKey)) {
            return 0;
        }

        if ($request instanceof Request) {
            $request->attributes->set($guardKey, true);
        }

        try {
            $limit = max(1, (int) config('stock.opportunistic_release.limit', 200));

            return $this->reapDue($limit);
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }

    /**
     * Cancel at most $limit due submitted orders and release their active
     * reservations. Already accepted/cancelled rows are never touched.
     */
    public function reapDue(int $limit = 200): int
    {
        $limit = max(1, $limit);
        $cutoff = self::cutoff();

        if (! Order::query()
            ->where('status', OrderStatus::Submitted->value)
            ->where('updated_at', '<=', $cutoff)
            ->exists()) {
            return 0;
        }

        $ids = Order::query()
            ->where('status', OrderStatus::Submitted->value)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $reaped = 0;

        foreach ($ids as $id) {
            $cancelled = SqliteRetry::run(fn (): bool => DB::transaction(function () use ($id, $cutoff): bool {
                $cancelledAt = now();

                $affected = Order::query()
                    ->whereKey($id)
                    ->where('status', OrderStatus::Submitted->value)
                    ->where('updated_at', '<=', $cutoff)
                    ->update([
                        'status' => OrderStatus::Cancelled->value,
                        'rejection_note' => self::REJECTION_NOTE,
                        'cancelled_at' => $cancelledAt,
                    ]);

                if ($affected !== 1) {
                    return false;
                }

                StockReservationService::releaseActiveReservationsForOrder(
                    (int) $id,
                    ExpiredReservationReleaser::RELEASE_REASON,
                );

                return true;
            }, 1));

            if ($cancelled) {
                $reaped++;
            }
        }

        return $reaped;
    }
}
