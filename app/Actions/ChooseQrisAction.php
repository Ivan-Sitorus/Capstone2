<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Use case: memilih pembayaran QRIS dan mengembalikan gambar QR dari setting.
 *
 * Transaction: no (satu update order).
 * Side effects: orders (payment_method); cache `qris_settings`.
 * Caller: CustomerPaymentController.
 */
class ChooseQrisAction
{
    public function handle(Order $order): JsonResponse
    {
        if ($order->status !== OrderStatus::Pending) {
            return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
        }
        $order->update(['payment_method' => PaymentMethod::Qris->value]);

        [$qrisImage, $qrisName] = Cache::remember('qris_settings', 600, fn () => [
            asset('storage/'.(Setting::get('qris_image') ?? '')),
            Setting::get('qris_name') ?? '',
        ]);

        return response()->json([
            'qris_image' => $qrisImage,
            'qris_name' => $qrisName,
            'total_amount' => $order->total_amount,
        ]);
    }
}
