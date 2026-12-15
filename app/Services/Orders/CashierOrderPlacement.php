<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MenuUnavailableException;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\InventoryService;
use App\Services\Stock\AggregateStockValidator;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * Use case: membuat pesanan kasir dan langsung memotong stok.
 *
 * Transaction: yes (order, item, validasi stok, dan pemotongan batch).
 * Side effects: orders, order_items, stock_movements, ingredient_batches.
 * Caller: PlaceCashierOrderAction, seeders/CLI.
 */
final class CashierOrderPlacement
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected OrderLineBuilder $lineBuilder,
        protected AggregateStockValidator $aggregateStock,
        protected ExpiredReservationReleaser $expiredReservations,
        protected DraftOrderReaper $draftReaper,
        protected SubmittedOrderReaper $submittedReaper,
    ) {}

    /**
     * @param  array{
     *     payment_method: string,
     *     customer_name?: string|null,
     *     phone?: string|null,
     *     has_discount_access?: bool,
     *     items: array<int, array{menu_id: int|string, quantity: int|string}>
     * }  $data
     *
     * @throws InsufficientStockException
     * @throws MenuUnavailableException
     */
    public function place(array $data, ?int $cashierId = null): Order
    {
        // No scheduler on Vercel Hobby/Android: clear expired holds and stale
        // drafts before this sale reads availability. Idempotent.
        $this->expiredReservations->releaseOpportunistically();
        $this->draftReaper->reapOpportunistically();
        $this->submittedReaper->reapOpportunistically();

        return DB::transaction(function () use ($data, $cashierId): Order {
            $order = Order::create([
                'cashier_id' => $cashierId,
                'order_type' => OrderType::Cashier->value,
                'payment_method' => $data['payment_method'],
                'customer_name' => $data['customer_name'] ?? null,
                'phone' => $data['phone'] ?? null,
                'status' => $data['payment_method'] === PaymentMethod::PayLater->value
                    ? OrderStatus::Unpaid->value
                    : OrderStatus::Pending->value,
                'total_amount' => 0,
            ]);

            $hasDiscountAccess = (bool) ($data['has_discount_access'] ?? false);

            // Kunci menu selama transaksi dan susun baris dari baris terbaru:
            // grid/cache POS bisa saja masih menampilkan menu yang dinonaktifkan
            // antara muat halaman dan kirim.
            $lines = $this->lineBuilder->build(
                $order,
                $data['items'],
                fn (Menu $menu): int => $menu->priceFor($hasDiscountAccess),
            );

            // Kasir mengurangi stok langsung. Validasi memakai kebutuhan total
            // seluruh baris pesanan per bahan, bukan ketersediaan per menu:
            // dua menu yang berbagi bahan tidak boleh sama-sama lolos hanya
            // karena masing-masing masih terlihat tersedia. Kunci bahan di
            // dalam transaksi ini mencegah dua kasir menjual stok yang sama.
            $this->aggregateStock->assertSufficient($lines['quantities']);

            // Bulk insert melewati event `creating` milik HasPublicId, jadi
            // `public_id` harus dibuat per baris sebelum insert.
            OrderItem::insert(array_map(
                static fn (array $row): array => [
                    ...$row,
                    PublicId::COLUMN => PublicId::generate(),
                ],
                $lines['rows'],
            ));

            $order->update(['total_amount' => $lines['total']]);

            $this->inventoryService->processSaleForOrder($order);

            return $order;
        });
    }
}
