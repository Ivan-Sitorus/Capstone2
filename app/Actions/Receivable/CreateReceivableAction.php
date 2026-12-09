<?php

namespace App\Actions\Receivable;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Exceptions\InsufficientStockException;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Orders\OrderLineBuilder;
use App\Services\Stock\AggregateStockValidator;
use App\Support\Database\SqliteRetry;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Use case: create a receivable order with its lines, stock deduction, and
 * optional initial payment.
 *
 * Transaction: yes. One SqliteRetry unit wraps one DB::transaction
 * (`BEGIN IMMEDIATE`). The initial payment is written through the shared
 * ReceivablePaymentLedger inside that unit, so creation never opens a nested
 * transaction/retry and no Action calls another Action.
 * Stock guard: AggregateStockValidator sums demand per ingredient, matching
 * cashier/QR order creation instead of the old per-menu availability precheck.
 * Side effects: orders, order_items, stock_movements, ingredient_batches,
 * order_payments.
 * Caller: ReceivableService (Filament Buat Piutang).
 */
final class CreateReceivableAction
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly OrderLineBuilder $lineBuilder,
        private readonly AggregateStockValidator $aggregateStock,
        private readonly ReceivablePaymentLedger $paymentLedger,
    ) {}

    /**
     * @param  array{
     *     customer_name: string,
     *     phone?: ?string,
     *     cashier_id: int|string,
     *     items: array<int, array{menu_id: int|string, quantity: int|string, price_type?: ?string}>,
     *     paid_amount?: int|string
     * }  $data
     */
    public function handle(array $data, User $actor): Order
    {
        return SqliteRetry::run(fn (): Order => DB::transaction(function () use ($data, $actor): Order {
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

            // Piutang memotong stok langsung. Validasi memakai kebutuhan total
            // seluruh baris per bahan, sama dengan pesanan QR/kasir, supaya dua
            // menu yang berbagi bahan tidak lolos hanya karena masing-masing
            // masih terlihat tersedia. Petakan ke ValidationException agar
            // pemanggil HTTP/Filament menerima 422, bukan RuntimeException 500.
            try {
                $this->aggregateStock->assertSufficient($lines['quantities']);
            } catch (InsufficientStockException $e) {
                throw ValidationException::withMessages([
                    'items' => $e->getMessage(),
                ]);
            }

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

            $paidAmount = (int) ($data['paid_amount'] ?? 0);

            if ($paidAmount < 0 || $paidAmount > $lines['total']) {
                throw ValidationException::withMessages([
                    'paid_amount' => 'Nominal dibayar harus antara 0 dan total pesanan.',
                ]);
            }

            // Stok dipotong saat piutang dibuat supaya sama dengan alur kasir.
            $this->inventoryService->processSaleForOrder($order->refresh());

            if ($paidAmount > 0) {
                $this->paymentLedger->record(
                    $order,
                    [
                        'amount' => $paidAmount,
                        'payment_method' => PaymentMethod::Cash->value,
                        'payment_date' => now(),
                        'note' => 'Pembayaran awal',
                    ],
                    $actor,
                );
            }

            return $order->refresh();
        }, 1));
    }
}
