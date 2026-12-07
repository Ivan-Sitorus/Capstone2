<?php

namespace App\Services;

use App\Actions\Receivable\CreateReceivableAction;
use App\Actions\Receivable\ReceivableLedger;
use App\Actions\Receivable\RecordReceivablePaymentAction;
use App\Actions\Receivable\VoidReceivablePaymentAction;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Entry point baca dan facade use case piutang.
 *
 * Admin (Filament) dan kasir (React) memakai service ini supaya bentuk data,
 * validasi, dan perhitungan status selalu sama. Setiap write didelegasikan ke
 * satu Action di App\Actions\Receivable; masing-masing Action memiliki tepat
 * satu unit transaksi/retry. Definisi SQL saldo aktif tinggal di
 * ReceivableLedger agar guard tulis dan filter baca tidak berbeda.
 *
 * Transaction: delegated to the write actions (recordPayment, voidPayment,
 * createReceivable); this class owns no transaction itself.
 * Side effects: none directly; see the delegated actions.
 * Caller: Filament receivable pages, CashierReceivableController,
 * CashierOrderController.
 */
class ReceivableService
{
    public function __construct(
        private readonly CreateReceivableAction $createReceivableAction,
        private readonly RecordReceivablePaymentAction $recordPaymentAction,
        private readonly VoidReceivablePaymentAction $voidPaymentAction,
    ) {}

    /**
     * Subquery SQL nominal pembayaran aktif untuk satu baris `orders`.
     *
     * Dipakai daftar piutang, filter status, dan hitungan pesanan aktif agar
     * definisi "lunas" tidak berbeda antar-layar.
     */
    public static function paidAmountSql(): string
    {
        return ReceivableLedger::paidAmountSql();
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
     * Catat pembayaran piutang.
     *
     * @param  array{amount: int|string, payment_method: string, payment_date?: mixed, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function recordPayment(Order $order, array $data, User $actor): OrderPayment
    {
        return $this->recordPaymentAction->handle($order, $data, $actor);
    }

    /**
     * Void (bukan hapus) baris pembayaran. Hanya admin; jejak audit tetap ada.
     *
     * @throws AuthorizationException
     */
    public function voidPayment(OrderPayment $payment, User $actor, string $reason): OrderPayment
    {
        return $this->voidPaymentAction->handle($payment, $actor, $reason);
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
        return $this->createReceivableAction->handle($data, $actor);
    }
}
