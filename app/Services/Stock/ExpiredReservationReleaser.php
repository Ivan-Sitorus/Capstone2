<?php

namespace App\Services\Stock;

use App\Enums\ReservationStatus;
use App\Models\StockReservation;
use App\Support\OpportunisticThrottle;
use Throwable;

/**
 * Single idempotent unit that releases expired stock reservations.
 *
 * Called by two entry points:
 * - the scheduled `stock:release-expired-reservations` command (vps/ops);
 * - opportunistically from order creation and cashier/customer availability
 *   reads, because Vercel Hobby and Android have no scheduler daemon.
 *
 * Correctness: releaseDue() is one conditional UPDATE whose WHERE clause
 * repeats `status = active`, `expires_at <= now` and `released_at IS NULL`.
 * Two processes may select the same candidate rows, but only the first UPDATE
 * changes them; the second matches zero rows. The throttle in the
 * opportunistic path is only a per-process cost guard.
 */
final class ExpiredReservationReleaser
{
    public const RELEASE_REASON = 'expired';

    private const THROTTLE_KEY = 'stock.expired-reservations';

    /**
     * Release expired reservations on the request path at most once per
     * configured interval per process. Disabled by config when it misbehaves.
     */
    public function releaseOpportunistically(): int
    {
        if (! (bool) config('stock.opportunistic_release.enabled', true)) {
            return 0;
        }

        $interval = max(0, (int) config('stock.opportunistic_release.interval_seconds', 60));

        // Cheap index lookup first: with nothing due the request pays only for
        // this exists() probe and the throttle window is not consumed, so a
        // hold that expires a moment later is still released promptly.
        try {
            if (! $this->hasDue()) {
                return 0;
            }

            if (! OpportunisticThrottle::allows(self::THROTTLE_KEY, $interval)) {
                return 0;
            }

            return $this->releaseDue((int) config('stock.opportunistic_release.limit', 200));
        } catch (Throwable $exception) {
            // Maintenance must never break a sale. The next interval retries.
            report($exception);

            return 0;
        }
    }

    /**
     * Release at most $limit expired holds. Safe to call repeatedly and from
     * several processes at once: each row changes state only once.
     */
    public function releaseDue(int $limit = 200): int
    {
        $limit = max(1, $limit);
        $now = now();

        // The outer WHERE clause repeats the candidate filters so a concurrent
        // release between candidate selection and UPDATE cannot be overwritten.
        return StockReservation::query()
            ->whereIn('id', function ($query) use ($limit, $now): void {
                $query->select('id')
                    ->from('stock_reservations')
                    ->where('status', ReservationStatus::Active->value)
                    ->where('expires_at', '<=', $now)
                    ->whereNull('released_at')
                    ->orderBy('id')
                    ->limit($limit);
            })
            ->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '<=', $now)
            ->whereNull('released_at')
            ->update([
                'status' => ReservationStatus::Released->value,
                'released_at' => $now,
                'release_reason' => self::RELEASE_REASON,
                'updated_at' => $now,
            ]);
    }

    /**
     * Cheap existence probe used before the opportunistic UPDATE.
     */
    public function hasDue(): bool
    {
        return StockReservation::query()
            ->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '<=', now())
            ->whereNull('released_at')
            ->exists();
    }
}
