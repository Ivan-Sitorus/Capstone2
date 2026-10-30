<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Use case: memilih pembayaran tunai untuk pesanan pending.
 *
 * Transaction: yes (update order di dalam retryOnCodeCollision).
 * Side effects: orders (payment_method, order_code).
 * Caller: CustomerPaymentController.
 */
class ChooseCashAction
{
    public function handle(Order $order): JsonResponse
    {
        if ($order->status !== OrderStatus::Pending) {
            return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
        }
        Order::retryOnCodeCollision(function () use ($order) {
            DB::transaction(function () use ($order) {
                $order->update([
                    'payment_method' => PaymentMethod::Cash->value,
                    'order_code' => Order::generateCode(),
                ]);
            });
        });

        return response()->json(['message' => 'ok', 'order_code' => $order->fresh()->order_code]);
    }
}
