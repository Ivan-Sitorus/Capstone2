<?php

namespace App\Actions;

use App\Enums\MenuStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Exceptions\MenuUnavailableException;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\InventoryService;
use App\Services\Stock\StockReservationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PlaceCashierOrderAction
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected StockReservationService $stockReservations,
    ) {}

    public function handle(StoreOrderRequest $request): array
    {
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
            $total = 0;
            $itemsToInsert = [];
            $quantities = [];

            $menuIds = collect($request->items)->pluck('menu_id')->unique()->all();
            // Kunci menu yang dirujuk selama transaksi dan periksa ulang
            // statusnya dari baris terbaru: grid/cache POS bisa saja masih
            // menampilkan menu yang dinonaktifkan antara muat halaman dan kirim.
            $menus = Menu::whereIn('id', $menuIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($request->items as $position => $item) {
                $menu = $menus->get($item['menu_id']);

                if (! $menu || $menu->status !== MenuStatus::Active) {
                    throw new MenuUnavailableException(
                        'Menu '.($menu?->name ?? "#{$item['menu_id']}").' tidak tersedia.'
                    );
                }

                $menuId = (int) $menu->id;
                $quantities[$menuId] = ($quantities[$menuId] ?? 0) + (int) $item['quantity'];

                $unitPrice = $menu->priceFor($hasDiscountAccess);
                $subtotal = $unitPrice * (int) $item['quantity'];

                $itemsToInsert[] = [
                    'order_id' => $order->id,
                    'menu_id' => $menu->id,
                    'item_position' => $position,
                    'quantity' => $item['quantity'],
                    'unit_price' => $unitPrice,
                    'cost_price' => (int) $menu->cost_price,
                    'subtotal' => $subtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $total += $subtotal;
            }

            // Kasir mengurangi stok langsung, jadi validasi memakai aturan
            // availability yang sama dengan pesanan QR. Pemeriksaan diulang di
            // dalam transaksi agar dua kasir tidak menjual porsi yang sama.
            $this->stockReservations->ensureAvailable($quantities);

            OrderItem::insert($itemsToInsert);

            $order->update(['total_amount' => $total]);
            $orderModel = $order;

            $this->inventoryService->processSaleForOrder($order);
        });

        return [
            'order_id' => $orderModel?->id,
            'order_total' => $orderModel?->total_amount,
            'order_code' => $orderModel?->order_code,
        ];
    }
}
