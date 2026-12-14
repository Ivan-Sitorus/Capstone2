<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Use case: mengonfirmasi pesanan draft dengan pembayaran QRIS dan
 * mengembalikan gambar QR dari setting.
 *
 * Transisi draft -> pending dan pemilihan metode terjadi dalam satu
 * conditional update sehingga dua konfirmasi bersamaan tidak bisa sama-sama
 * berhasil.
 *
 * Transaction: no (satu conditional update order).
 * Side effects: orders (status, payment_method); cache `qris_settings`.
 * Caller: CustomerPaymentController.
 */
class ChooseQrisAction
{
    public function handle(Order $order): JsonResponse
    {
        if ($order->status !== OrderStatus::Draft) {
            return $this->invalidStatus();
        }

        $affected = Order::query()
            ->whereKey($order->getKey())
            ->where('status', OrderStatus::Draft->value)
            ->update([
                'status' => OrderStatus::Pending->value,
                'payment_method' => PaymentMethod::Qris->value,
            ]);

        if ($affected !== 1) {
            return $this->invalidStatus();
        }

        $order->refresh();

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

    private function invalidStatus(): JsonResponse
    {
        return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
    }
}
