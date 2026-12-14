<?php

namespace App\Services\Stock;

use App\Enums\ReservationStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Order;
use App\Models\StockReservation;
use App\Support\Database\SqliteRetry;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for the stock_reservations ledger.
 *
 * QR orders call reserveForOrder() inside their create transaction: the hold
 * reduces MenuStockService availability without touching batches. Cashier and
 * QR creation now validate aggregate ingredient demand first through
 * AggregateStockValidator; ensureAvailable() remains for flows that only need
 * the per-menu check (e.g. receivable creation). Confirmation calls
 * consumeForOrder() after the batch deduction succeeded; cancellation and the
 * scheduled expiry command call releaseForOrder() / releaseExpired().
 *
 * Transaction: the caller owns the reservation transaction; reserveForOrder()
 * opens its own immediate transaction when called standalone. releaseExpired()
 * delegates to ExpiredReservationReleaser, the single atomic release unit
 * shared by the scheduler and the opportunistic request path.
 * Side effects: rows in stock_reservations; availability for the menus.
 * Caller: order actions, order confirmation paths, cancel, scheduler.
 */
final class StockReservationService
{
    public function __construct(
        private readonly MenuStockService $menuStock,
        private readonly ExpiredReservationReleaser $expiredReservations = new ExpiredReservationReleaser,
    ) {}

    public static function ttlMinutes(): int
    {
        return max(1, (int) config('limits.stock_reservation_ttl_minutes', 30));
    }

    /**
     * Reject the order when any recipe-tracked menu has fewer available
     * servings (physical stock minus active holds) than requested.
     *
     * @param  array<int|string, int|string>  $quantities  menu id => servings
     *
     * @throws InsufficientStockException
     */
    public function ensureAvailable(array $quantities): void
    {
        $quantities = $this->normalize($quantities);

        if ($quantities === []) {
            return;
        }

        $this->assertSufficient($quantities, $this->availability($quantities));
    }

    /**
     * Hold servings for a QR order. Menus without a recipe are unlimited and
     * therefore never stored.
     *
     * @param  array<int|string, int|string>  $quantities  menu id => servings
     * @return int number of reservation rows inserted
     *
     * @throws InsufficientStockException
     */
    public function reserveForOrder(Order $order, array $quantities): int
    {
        $quantities = $this->normalize($quantities);

        if ($quantities === []) {
            return 0;
        }

        $unit = function () use ($order, $quantities): int {
            $availability = $this->availability($quantities);
            $this->assertSufficient($quantities, $availability);

            $now = now();
            $expiresAt = $now->copy()->addMinutes(self::ttlMinutes());
            $rows = [];

            foreach ($quantities as $menuId => $quantity) {
                if ($availability[$menuId] === null) {
                    continue;
                }

                $rows[] = [
                    'order_id' => $order->id,
                    'menu_id' => $menuId,
                    'quantity' => $quantity,
                    'status' => ReservationStatus::Active->value,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rows !== []) {
                // Unique (order_id, menu_id) is the idempotency backstop: a
                // replay cannot silently create a second hold for one menu.
                DB::table('stock_reservations')->insert($rows);
            }

            return count($rows);
        };

        if (DB::connection()->transactionLevel() > 0) {
            return $unit();
        }

        // Standalone callers get the same atomic read-check-insert unit as the
        // order actions: BEGIN IMMEDIATE serialises writers and SqliteRetry
        // retries only SQLITE_BUSY.
        return SqliteRetry::run(fn (): int => DB::transaction($unit, 1));
    }

    /**
     * Mark the order's active holds as used. The caller must already have
     * deducted the batches in the same transaction.
     */
    public function consumeForOrder(Order $order): int
    {
        $now = now();

        return StockReservation::query()
            ->where('order_id', $order->id)
            ->where('status', ReservationStatus::Active->value)
            ->update([
                'status' => ReservationStatus::Consumed->value,
                'consumed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * Drop the order's active holds so the stock becomes sellable again.
     */
    public function releaseForOrder(Order $order, string $reason): int
    {
        return self::releaseActiveReservationsForOrder((int) $order->getKey(), $reason);
    }

    /**
     * Conditional release for one order. Shared with callers that only hold
     * an order id (e.g. the stale-draft reaper) so release semantics stay in
     * one place and a repeated call never double-releases.
     */
    public static function releaseActiveReservationsForOrder(int $orderId, string $reason): int
    {
        $now = now();

        return StockReservation::query()
            ->where('order_id', $orderId)
            ->where('status', ReservationStatus::Active->value)
            ->update([
                'status' => ReservationStatus::Released->value,
                'released_at' => $now,
                'release_reason' => $reason,
                'updated_at' => $now,
            ]);
    }

    /**
     * Release every hold whose TTL elapsed. Availability already ignores
     * expired rows; this keeps the ledger accurate.
     *
     * Thin compatibility delegate: all release logic lives in
     * ExpiredReservationReleaser so the command and request path cannot drift.
     */
    public function releaseExpired(int $limit = 200): int
    {
        return $this->expiredReservations->releaseDue($limit);
    }

    /**
     * Compute availability inside the caller's immediate transaction.
     *
     * SQLite has no row locks. Correctness comes from the caller's
     * `BEGIN IMMEDIATE` transaction (configured as the runtime default),
     * which serialises this read with the reservation insert that follows.
     *
     * @param  array<int, int>  $quantities
     * @return array<int, int|null>
     */
    private function availability(array $quantities): array
    {
        return $this->menuStock->availableServingsForMenus(array_keys($quantities));
    }

    /**
     * @param  array<int, int>  $quantities
     * @param  array<int, int|null>  $availability
     *
     * @throws InsufficientStockException
     */
    private function assertSufficient(array $quantities, array $availability): void
    {
        foreach ($quantities as $menuId => $quantity) {
            // A null entry means the menu has no recipe (unlimited); a missing
            // entry means the menu is gone/soft-deleted and cannot be sold.
            if (! array_key_exists($menuId, $availability)) {
                throw new InsufficientStockException('Stok habis');
            }

            $available = $availability[$menuId];

            if ($available !== null && $available < $quantity) {
                throw new InsufficientStockException('Stok habis');
            }
        }
    }

    /**
     * @param  array<int|string, int|string>  $quantities
     * @return array<int, int>
     */
    private function normalize(array $quantities): array
    {
        $normalized = [];

        foreach ($quantities as $menuId => $quantity) {
            $menuId = (int) $menuId;
            $quantity = (int) $quantity;

            if ($menuId <= 0 || $quantity <= 0) {
                continue;
            }

            $normalized[$menuId] = ($normalized[$menuId] ?? 0) + $quantity;
        }

        ksort($normalized);

        return $normalized;
    }
}
