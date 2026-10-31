<?php

namespace App\Services\Stock;

use App\Enums\ReservationStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\StockReservation;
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
 * Transaction: the caller owns the transaction (except releaseExpired, which
 * is a single atomic UPDATE and is invoked by the scheduler).
 * Side effects: rows in stock_reservations; availability for the menus.
 * Caller: order actions, order confirmation paths, cancel, scheduler.
 */
final class StockReservationService
{
    public function __construct(
        private readonly MenuStockService $menuStock,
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

        $this->assertSufficient($quantities, $this->lockedAvailability($quantities));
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

        $availability = $this->lockedAvailability($quantities);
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
            DB::table('stock_reservations')->insert($rows);
        }

        return count($rows);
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
        $now = now();

        return StockReservation::query()
            ->where('order_id', $order->id)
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
     */
    public function releaseExpired(): int
    {
        $now = now();

        return StockReservation::query()
            ->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '<=', $now)
            ->update([
                'status' => ReservationStatus::Released->value,
                'released_at' => $now,
                'release_reason' => 'expired',
                'updated_at' => $now,
            ]);
    }

    /**
     * Compute availability while holding the ingredient rows that the
     * referenced menus depend on. Locking in id order keeps concurrent order
     * creation from racing past the reservation check.
     *
     * @param  array<int, int>  $quantities
     * @return array<int, int|null>
     */
    private function lockedAvailability(array $quantities): array
    {
        $menuIds = array_keys($quantities);

        $ingredientIds = DB::table('menu_ingredients')
            ->whereIn('menu_id', $menuIds)
            ->whereNotNull('ingredient_id')
            ->distinct()
            ->pluck('ingredient_id')
            ->map(static fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($ingredientIds !== []) {
            Ingredient::query()
                ->whereIn('id', $ingredientIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }

        return $this->menuStock->availableServingsForMenus($menuIds);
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
