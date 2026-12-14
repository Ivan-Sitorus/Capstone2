<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\InventoryService;
use App\Services\Orders\DraftOrderReaper;
use App\Services\Orders\OrderLineBuilder;
use App\Services\Stock\AggregateStockValidator;
use App\Services\Stock\ExpiredReservationReleaser;
use App\Support\PublicId;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Use case: membuat pesanan kasir dan langsung memotong stok.
 *
 * Transaction: yes (order, item, validasi stok, dan pemotongan batch).
 * Side effects: orders, order_items, stock_movements, ingredient_batches.
 * Caller: CashierOrderCreateController.
 */
class PlaceCashierOrderAction
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected OrderLineBuilder $lineBuilder,
        protected AggregateStockValidator $aggregateStock,
        protected ExpiredReservationReleaser $expiredReservations,
        protected DraftOrderReaper $draftReaper,
    ) {}

    public function handle(StoreOrderRequest $request): array
    {
        // No scheduler on Vercel Hobby/Android: clear expired holds and stale
        // drafts before this sale reads availability. Idempotent.
        $this->expiredReservations->releaseOpportunistically();
        $this->draftReaper->reapOpportunistically();

        $orderModel = null;

        DB::transaction(function () use ($request, &$orderModel) {
            $order = Order::create([
                'cashier_id' => Auth::id(),
                'order_type' => OrderType::Cashier->value,
                'payment_method' => $request->payment_method,
                'customer_name' => $request->customer_name,
                'phone' => $request->phone,
                'status' => $request->payment_method === PaymentMethod::PayLater->value
                    ? OrderStatus::Unpaid->value
                    : OrderStatus::Pending->value,
                'total_amount' => 0,
            ]);

            $hasDiscountAccess = (bool) $request->input('has_discount_access', false);

            // Kunci menu selama transaksi dan susun baris dari baris terbaru:
            // grid/cache POS bisa saja masih menampilkan menu yang dinonaktifkan
            // antara muat halaman dan kirim.
            $lines = $this->lineBuilder->build(
                $order,
                $request->items,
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
            $orderModel = $order;

            $this->inventoryService->processSaleForOrder($order);
        });

        return [
            // Nilai ini diteruskan ke flash dan dapat dipakai untuk membangun
            // tautan detail pesanan; pakai route key, bukan primary key numerik.
            'id' => $orderModel?->id,
            'public_id' => $orderModel?->public_id,
            'order_id' => $orderModel?->getRouteKey(),
            'order_total' => $orderModel?->total_amount,
            'order_code' => $orderModel?->order_code,
        ];
    }
}
