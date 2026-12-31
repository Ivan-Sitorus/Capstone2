<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Services\Stock\StockReservationService;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reaper for abandoned customer draft orders.
 *
 * A Draft order persists from "Lanjut Pembayaran" through payment choice and
 * the QRIS upload/skip decision. Cash and proof-disabled QRIS (`qris_proof`
 * off) submit when the customer presses "Konfirmasi Pembayaran"; proof-enabled
 * QRIS stays Draft on the QR upload page until proof upload or skip, and back
 * from that page leaves the Draft in place. Its stock reservation TTL is the
 * natural lifetime; once TTL plus a small margin has elapsed the draft is
 * deleted and any active reservation is released first. Non-draft orders are
 * never touched.
 *
 * Called opportunistically from order creation and stock availability reads
 * (the hooks that already release expired reservations) and from the
 * scheduled `stock:release-expired-reservations` command.
 *
 * Transaction: per-draft conditional delete; read-only probe otherwise.
 * Side effects: orders, order_items, stock_reservations.
 * Caller: order actions, MenuStockService availability decorator, expiry command.
 */
final class DraftOrderReaper
{
    /** Cushion past the reservation TTL before an abandoned draft is removed. */
    public const MARGIN_MINUTES = 5;

    /**
     * Reap stale drafts on the request path. The existence probe keeps the
     * common case to one indexed query before any write happens; the work is
     * idempotent and safe to run from several processes at once.
     */
    public function reapOpportunistically(): int
    {
        if (! (bool) config('stock.opportunistic_release.enabled', true)) {
            return 0;
        }

        try {
            $limit = max(1, (int) config('stock.opportunistic_release.limit', 200));

            return $this->reapDue($limit);
        } catch (Throwable $exception) {
            // Maintenance must never break a sale. The next request retries.
            report($exception);

            return 0;
        }
    }

    /**
     * Delete at most $limit stale Draft orders, releasing each order's active
     * reservations first. Only rows that are still Draft are eligible.
     */
    public function reapDue(int $limit = 200): int
    {
        $limit = max(1, $limit);
        $cutoff = now()->subMinutes(StockReservationService::ttlMinutes() + self::MARGIN_MINUTES);

        if (! Order::query()
            ->where('status', OrderStatus::Draft->value)
            ->where('created_at', '<=', $cutoff)
            ->exists()) {
            return 0;
        }

        $ids = Order::query()
            ->where('status', OrderStatus::Draft->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $reaped = 0;

        foreach ($ids as $id) {
            $deleted = SqliteRetry::run(fn (): bool => DB::transaction(function () use ($id): bool {
                $draft = Order::query()
                    ->whereKey($id)
                    ->where('status', OrderStatus::Draft->value)
                    ->first();

                if ($draft === null) {
                    return false;
                }

                // Release through the existing stock reservation service path
                // before deleting; order deletion cascades its reservation
                // rows, so doing this first keeps the ledger consistent on
                // any database and guarantees stock is freed before the row
                // disappears.
                StockReservationService::releaseActiveReservationsForOrder(
                    (int) $draft->getKey(),
                    ExpiredReservationReleaser::RELEASE_REASON,
                );

                $draft->delete();

                return true;
            }, 1));

            if ($deleted) {
                $reaped++;
            }
        }

        return $reaped;
    }
}
