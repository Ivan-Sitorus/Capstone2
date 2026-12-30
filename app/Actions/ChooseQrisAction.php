<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\Setting;
use App\Services\Orders\OrderPaymentChoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * HTTP adapter untuk konfirmasi draft dengan pembayaran QRIS tanpa bukti
 * (jalur lewati unggah bukti di halaman QrisUpload; unggahan bukti Draft
 * ditangani UploadQrisProofAction sebagai commit point QRIS).
 *
 * Transisi draft -> submitted ada di OrderPaymentChoice; action hanya memuat
 * pengaturan QRIS dan memetakan hasil ke response JSON yang sama.
 *
 * Caller: CustomerPaymentController.
 */
class ChooseQrisAction
{
    public function __construct(
        protected OrderPaymentChoice $choice,
    ) {}

    public function handle(Order $order): JsonResponse
    {
        $confirmed = $this->choice->chooseQris($order);

        if ($confirmed === null) {
            return $this->invalidStatus();
        }

        [$qrisImage, $qrisName] = Cache::remember('qris_settings', 600, fn () => [
            asset('storage/'.(Setting::get('qris_image') ?? '')),
            Setting::get('qris_name') ?? '',
        ]);

        return response()->json([
            'qris_image' => $qrisImage,
            'qris_name' => $qrisName,
            'total_amount' => $confirmed->total_amount,
        ]);
    }

    private function invalidStatus(): JsonResponse
    {
        return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
    }
}
