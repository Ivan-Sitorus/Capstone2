<?php

namespace App\Actions;

use App\Http\Requests\StoreOrderRequest;
use App\Services\Orders\CashierOrderPlacement;
use Illuminate\Support\Facades\Auth;

/**
 * HTTP adapter untuk use case pembuatan pesanan kasir.
 *
 * FormRequest sudah memvalidasi input sebelum action dipanggil; action hanya
 * meneruskan data tervalidasi dan identitas kasir ke CashierOrderPlacement
 * lalu memetakan Order ke payload flash yang sama seperti sebelumnya.
 *
 * Caller: CashierOrderCreateController.
 */
class PlaceCashierOrderAction
{
    public function __construct(
        protected CashierOrderPlacement $placement,
    ) {}

    public function handle(StoreOrderRequest $request): array
    {
        $order = $this->placement->place([
            'payment_method' => $request->payment_method,
            'customer_name' => $request->customer_name,
            'phone' => $request->phone,
            'has_discount_access' => $request->input('has_discount_access', false),
            'items' => $request->items,
        ], Auth::id());

        return [
            // Nilai ini diteruskan ke flash dan dapat dipakai untuk membangun
            // tautan detail pesanan; pakai route key, bukan primary key numerik.
            'id' => $order->id,
            'public_id' => $order->public_id,
            'order_id' => $order->getRouteKey(),
            'order_total' => $order->total_amount,
            'order_code' => $order->order_code,
        ];
    }
}
