<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\Orders\OrderLineBuilder;
use App\Services\Stock\StockReservationService;
use App\Support\Formatter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya jalur pencatatan piutang dan pembayaran order.
 *
 * Admin (Filament) dan kasir (React) memakai service ini supaya bentuk data,
 * validasi, dan perhitungan status selalu sama.
 *
 * Transaction: yes (recordPayment, voidPayment, createReceivable).
 * Side effects: orders, order_items, order_payments, stock_movements, ingredient_batches.
 * Caller: Filament receivable pages, CashierReceivableController, CashierOrderController.
 */
class ReceivableService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected StockReservationService $stockReservations,
        protected OrderLineBuilder $lineBuilder,
    ) {}

    /**
     * Subquery SQL nominal pembayaran aktif untuk satu baris `orders`.
     *
     * Dipakai daftar piutang, filter status, dan hitungan pesanan aktif agar
     * definisi "lunas" tidak berbeda antar-layar.
     */
    public static function paidAmountSql(): string
    {
        return '(SELECT COALESCE(SUM(op.amount), 0) FROM order_payments op WHERE op.order_id = orders.id AND op.voided_at IS NULL)';
    }

    /**
     * Terapkan filter status piutang pada query `orders`.
     */
    public function applyStatusFilter(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'unpaid' => $query->whereRaw(self::paidAmountSql().' < orders.total_amount'),
            'paid' => $query->whereRaw(self::paidAmountSql().' >= orders.total_amount'),
            default => $query,
        };
    }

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
                    'amount' => 'Jumlah pembayaran melebihi sisa hutang ('.Formatter::rupiah($remaining).').',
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

            $order = Order::create([
                'cashier_id' => $data['cashier_id'] ?? $actor->id,
                'customer_name' => $data['customer_name'] ?? null,
                'phone' => $data['phone'] ?? null,
                'order_type' => OrderType::Cashier->value,
                'payment_method' => PaymentMethod::PayLater->value,
                'status' => OrderStatus::Unpaid->value,
                'total_amount' => 0,
            ]);

            $lines = $this->lineBuilder->build(
                $order,
                $items,
                function (Menu $menu, array $item): int {
                    $useDiscount = ($item['price_type'] ?? 'normal') === 'discount'
                        && $menu->discounted_price !== null;

                    return (int) ($useDiscount ? $menu->discounted_price : $menu->price);
                },
                requirePositiveQuantity: true,
            );

            // Piutang juga memotong stok langsung; pakai availability yang sama
            // dengan pesanan QR/kasir agar hold QR tidak dijual dua kali.
            $this->stockReservations->ensureAvailable($lines['quantities']);

            OrderItem::insert($lines['rows']);
            $order->update(['total_amount' => $lines['total']]);

            $paidAmount = (int) ($data['paid_amount'] ?? 0);

            if ($paidAmount < 0 || $paidAmount > $lines['total']) {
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
