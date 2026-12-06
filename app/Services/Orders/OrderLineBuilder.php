<?php

namespace App\Services\Orders;

use App\Enums\MenuStatus;
use App\Exceptions\MenuUnavailableException;
use App\Models\Menu;
use App\Models\Order;
use Illuminate\Validation\ValidationException;

/**
 * Menyusun baris `order_items` dari daftar item pesanan.
 *
 * Menu dibaca ulang di dalam transaksi `BEGIN IMMEDIATE` pemanggil agar harga,
 * status aktif, dan cost snapshot berasal dari baris terbaru, bukan cache POS.
 * Harga per item diserahkan ke pemanggil supaya diskon kasir/pelanggan dan
 * price_type admin tetap memakai aturan masing-masing.
 *
 * Transaction: no (caller owns the immediate transaction; SQLite has no row
 * locks, so the read snapshot is serialised by the caller, not by SELECT locks).
 * Side effects: none (read-only; returns rows for insertion).
 * Caller: PlaceCashierOrderAction, PlaceCustomerOrderAction, ReceivableService.
 */
final class OrderLineBuilder
{
    /**
     * @param  array<int, array{menu_id: int|string, quantity: int|string}>  $items
     * @param  callable(Menu, array{menu_id: int|string, quantity: int|string}): int  $unitPrice
     * @return array{
     *     rows: array<int, array<string, mixed>>,
     *     quantities: array<int, int>,
     *     total: int
     * }
     *
     * @throws MenuUnavailableException
     * @throws ValidationException
     */
    public function build(
        Order $order,
        array $items,
        callable $unitPrice,
        bool $requirePositiveQuantity = false,
    ): array {
        $menuIds = collect($items)->pluck('menu_id')->unique()->all();

        $menus = Menu::query()
            ->whereIn('id', $menuIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $rows = [];
        $quantities = [];
        $total = 0;

        foreach (array_values($items) as $position => $item) {
            $menu = $menus->get($item['menu_id']);

            if (! $menu || $menu->status !== MenuStatus::Active) {
                throw new MenuUnavailableException(
                    'Menu '.($menu?->name ?? "#{$item['menu_id']}").' tidak tersedia.'
                );
            }

            $quantity = (int) $item['quantity'];

            if ($requirePositiveQuantity && $quantity <= 0) {
                throw ValidationException::withMessages([
                    'items' => 'Jumlah item minimal 1.',
                ]);
            }

            $menuId = (int) $menu->id;
            $quantities[$menuId] = ($quantities[$menuId] ?? 0) + $quantity;

            $price = (int) $unitPrice($menu, $item);
            $subtotal = $price * $quantity;

            $rows[] = [
                'order_id' => $order->id,
                'menu_id' => $menu->id,
                'item_position' => $position,
                'quantity' => $quantity,
                'unit_price' => $price,
                'cost_price' => (int) $menu->cost_price,
                'subtotal' => $subtotal,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $total += $subtotal;
        }

        return [
            'rows' => $rows,
            'quantities' => $quantities,
            'total' => $total,
        ];
    }
}
