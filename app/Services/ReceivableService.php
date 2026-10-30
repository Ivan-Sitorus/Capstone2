<?php

namespace App\Services;

use App\Enums\MenuStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Exceptions\MenuUnavailableException;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\Stock\StockReservationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya jalur pencatatan piutang dan pembayaran order.
 *
 * Admin (Filament) dan kasir (React) memakai service ini supaya bentuk data,
 * validasi, dan perhitungan status selalu sama.
 */
class ReceivableService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected StockReservationService $stockReservations,
    ) {}

    /**
     * Catat pembayaran piutang. Nominal divalidasi terhadap sisa hutang di
     * dalam transaksi dan baris order dikunci agar dua kasir tidak bisa
     * mencatat pembayaran yang sama secara bersamaan.
     *
     * @param  array{amount: int|string, payment_method: string, payment_date?: mixed, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function recordPayment(Order $order, array $data, User $actor): OrderPayment
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_method !== PaymentMethod::PayLater) {
                throw ValidationException::withMessages([
                    'amount' => 'Pesanan ini bukan pesanan bayar nanti.',
                ]);
            }

            $amount = (int) ($data['amount'] ?? 0);
            $remaining = $locked->remaining_amount;

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran harus lebih dari 0.',
                ]);
            }

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran melebihi sisa hutang (Rp '.number_format($remaining, 0, ',', '.').').',
                ]);
            }

            $method = PaymentMethod::tryFrom((string) ($data['payment_method'] ?? ''));

            if ($method === null || $method === PaymentMethod::PayLater) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Metode pembayaran tidak valid.',
                ]);
            }

            $payment = $locked->orderPayments()->create([
                'amount' => $amount,
                'payment_date' => $data['payment_date'] ?? now(),
                'payment_method' => $method->value,
                'cashier_id' => $actor->id,
                'note' => $data['note'] ?? null,
            ]);

            $locked->refresh()->recalculatePaymentStatus();

            return $payment;
        });
    }

    /**
     * Void (bukan hapus) baris pembayaran. Hanya admin; jejak audit tetap ada.
     *
     * @throws AuthorizationException
     */
    public function voidPayment(OrderPayment $payment, User $actor, string $reason): OrderPayment
    {
        if ($actor->role !== UserRole::Admin) {
            throw new AuthorizationException('Hanya admin yang dapat membatalkan pembayaran.');
        }

        return DB::transaction(function () use ($payment, $reason) {
            $lockedPayment = OrderPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = Order::query()->whereKey($lockedPayment->order_id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->voided_at !== null) {
                return $lockedPayment;
            }

            $note = trim((string) $lockedPayment->note);
            $voidNote = 'Void: '.$reason;

            $lockedPayment->forceFill([
                'voided_at' => now(),
                'note' => $note === '' ? $voidNote : $note.' | '.$voidNote,
            ])->save();

            $lockedOrder->refresh()->recalculatePaymentStatus();

            return $lockedPayment->refresh();
        });
    }

    /**
     * Buat pesanan piutang lengkap dengan item, cost_price, dan potong stok.
     * Dipakai halaman admin "Buat Piutang"; kasir memakai PlaceCashierOrderAction.
     *
     * @param  array{
     *     customer_name: string,
     *     phone?: ?string,
     *     cashier_id: int|string,
     *     items: array<int, array{menu_id: int|string, quantity: int|string, price_type?: ?string}>,
     *     paid_amount?: int|string
     * }  $data
     */
    public function createReceivable(array $data, User $actor): Order
    {
        return DB::transaction(function () use ($data, $actor) {
            $items = $data['items'] ?? [];

            if ($items === []) {
                throw ValidationException::withMessages([
                    'items' => 'Minimal 1 item dalam piutang.',
                ]);
            }

            $menuIds = collect($items)->pluck('menu_id')->unique()->all();
            $menus = Menu::query()->whereIn('id', $menuIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $order = Order::create([
                'cashier_id' => $data['cashier_id'] ?? $actor->id,
                'customer_name' => $data['customer_name'] ?? null,
                'phone' => $data['phone'] ?? null,
                'order_type' => OrderType::Cashier->value,
                'payment_method' => PaymentMethod::PayLater->value,
                'status' => OrderStatus::Unpaid->value,
                'total_amount' => 0,
            ]);

            $total = 0;
            $rows = [];
            $quantities = [];

            foreach (array_values($items) as $position => $item) {
                $menu = $menus->get($item['menu_id']);

                if (! $menu || $menu->status !== MenuStatus::Active) {
                    throw new MenuUnavailableException(
                        'Menu '.($menu?->name ?? "#{$item['menu_id']}").' tidak tersedia.'
                    );
                }

                $quantity = (int) $item['quantity'];

                if ($quantity <= 0) {
                    throw ValidationException::withMessages([
                        'items' => 'Jumlah item minimal 1.',
                    ]);
                }

                $menuId = (int) $menu->id;
                $quantities[$menuId] = ($quantities[$menuId] ?? 0) + $quantity;

                $useDiscount = ($item['price_type'] ?? 'normal') === 'discount' && $menu->discounted_price !== null;
                $unitPrice = (int) ($useDiscount ? $menu->discounted_price : $menu->price);
                $subtotal = $unitPrice * $quantity;

                $rows[] = [
                    'order_id' => $order->id,
                    'menu_id' => $menu->id,
                    'item_position' => $position,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'cost_price' => (int) $menu->cost_price,
                    'subtotal' => $subtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $total += $subtotal;
            }

            // Piutang juga memotong stok langsung; pakai availability yang sama
            // dengan pesanan QR/kasir agar hold QR tidak dijual dua kali.
            $this->stockReservations->ensureAvailable($quantities);

            OrderItem::insert($rows);
            $order->update(['total_amount' => $total]);

            $paidAmount = (int) ($data['paid_amount'] ?? 0);

            if ($paidAmount < 0 || $paidAmount > $total) {
                throw ValidationException::withMessages([
                    'paid_amount' => 'Nominal dibayar harus antara 0 dan total pesanan.',
                ]);
            }

            // Stok dipotong saat piutang dibuat supaya sama dengan alur kasir.
            $this->inventoryService->processSaleForOrder($order->refresh());

            if ($paidAmount > 0) {
                $this->recordPayment($order, [
                    'amount' => $paidAmount,
                    'payment_method' => PaymentMethod::Cash->value,
                    'payment_date' => now(),
                    'note' => 'Pembayaran awal',
                ], $actor);
            }

            return $order->refresh();
        });
    }
}
