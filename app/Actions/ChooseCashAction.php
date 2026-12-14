<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Use case: mengonfirmasi pesanan draft dengan pembayaran tunai.
 *
 * Transisi draft -> pending dan pemilihan metode terjadi dalam satu
 * conditional update: dua konfirmasi bersamaan hanya menghasilkan satu
 * pemenang, yang kalah mendapat 409.
 *
 * Transaction: yes (update order di dalam retryOnCodeCollision).
 * Side effects: orders (status, payment_method, order_code).
 * Caller: CustomerPaymentController.
 */
class ChooseCashAction
{
    public function handle(Order $order): JsonResponse
    {
        if ($order->status !== OrderStatus::Draft) {
            return $this->invalidStatus();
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
                        'status' => OrderStatus::Pending->value,
                        'payment_method' => PaymentMethod::Cash->value,
                        'order_code' => $code,
                    ]);

                if ($affected === 1) {
                    $orderCode = $code;
                    $confirmed = true;
                }
            });
        });

        if (! $confirmed) {
            return $this->invalidStatus();
        }

        return response()->json(['message' => 'ok', 'order_code' => $orderCode]);
    }

    private function invalidStatus(): JsonResponse
    {
        return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
    }
}
