<?php

namespace App\Actions;

use App\Models\Order;
use App\Services\Orders\OrderPaymentChoice;
use Illuminate\Http\JsonResponse;

/**
 * HTTP adapter untuk konfirmasi draft dengan pembayaran tunai.
 *
 * Transisi draft -> submitted dan pemilihan kode order ada di
 * OrderPaymentChoice; action hanya memetakan hasil ke response JSON yang sama.
 *
 * Caller: CustomerPaymentController.
 */
class ChooseCashAction
{
    public function __construct(
        protected OrderPaymentChoice $choice,
    ) {}

    public function handle(Order $order): JsonResponse
    {
        $orderCode = $this->choice->chooseCash($order);

        if ($orderCode === null) {
            return $this->invalidStatus();
        }

        return response()->json(['message' => 'ok', 'order_code' => $orderCode]);
    }

    private function invalidStatus(): JsonResponse
    {
        return response()->json(['message' => 'Status pesanan tidak valid.'], 409);
    }
}
