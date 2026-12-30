<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Use case: pelanggan memilih metode pembayaran untuk draft order.
 *
 * Transisi draft -> submitted dan pemilihan metode terjadi dalam conditional
 * update `WHERE status = draft` sehingga dua konfirmasi bersamaan hanya
 * menghasilkan satu pemenang; pemanggil yang kalah menerima null. Status
 * `submitted` berarti pesanan sudah dikonfirmasi pelanggan tetapi belum
 * diterima kasir.
 *
 * Transaction: yes (chooseCash di dalam retryOnCodeCollision; chooseQris satu
 * conditional update). chooseQris adalah jalur lewati unggah bukti QRIS
 * (qris-init); unggahan bukti Draft ditangani UploadQrisProofAction.
 * Side effects: orders (status, payment_method, order_code).
 * Caller: ChooseCashAction, ChooseQrisAction, seeders/CLI.
 */
final class OrderPaymentChoice
{
    /**
     * Konfirmasi draft dengan tunai dan tetapkan kode order unik.
     *
     * @return string|null kode order saat berhasil, null bila status bukan draft
     *                     atau sudah dikonfirmasi lebih dulu
     */
    public function chooseCash(Order $order): ?string
    {
        if ($order->status !== OrderStatus::Draft) {
            return null;
        }

        $orderCode = null;
        $confirmed = false;

        Order::retryOnCodeCollision(function () use ($order, &$orderCode, &$confirmed): void {
            $confirmed = false;

            DB::transaction(function () use ($order, &$orderCode, &$confirmed): void {
                $code = Order::generateCode();

                $affected = Order::query()
                    ->whereKey($order->getKey())
                    ->where('status', OrderStatus::Draft->value)
                    ->update([
                        'status' => OrderStatus::Submitted->value,
                        'payment_method' => PaymentMethod::Cash->value,
                        'order_code' => $code,
                    ]);

                if ($affected === 1) {
                    $orderCode = $code;
                    $confirmed = true;
                }
            });
        });

        return $confirmed ? $orderCode : null;
    }

    /**
     * Konfirmasi draft dengan QRIS.
     *
     * @return Order|null order yang sudah di-refresh saat berhasil, null bila
     *                    status bukan draft atau sudah dikonfirmasi lebih dulu
     */
    public function chooseQris(Order $order): ?Order
    {
        if ($order->status !== OrderStatus::Draft) {
            return null;
        }

        $affected = Order::query()
            ->whereKey($order->getKey())
            ->where('status', OrderStatus::Draft->value)
            ->update([
                'status' => OrderStatus::Submitted->value,
                'payment_method' => PaymentMethod::Qris->value,
            ]);

        if ($affected !== 1) {
            return null;
        }

        $order->refresh();

        return $order;
    }
}
