<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Services\CafeProfileService;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptController extends Controller
{
    /**
     * Struk publik dialamatkan oleh token struk UUID v4 yang sulit ditebak.
     * Sengaja tidak ada kedaluwarsa, tanda tangan, atau varian cetak/PDF.
     */
    public function showByReceiptToken(Order $order): Response
    {
        $order->load(['items.menu', 'cafeTable', 'cashier', 'orderPayments']);

        $items = $order->items->map(fn ($item) => [
            'name' => $item->menu?->name ?? 'Menu dihapus',
            'unit_price' => (int) $item->unit_price,
            'quantity' => (int) $item->quantity,
            'subtotal' => (int) $item->subtotal,
        ]);

        $subtotal = (int) $order->items->sum(fn ($item) => $item->unit_price * $item->quantity);
        $discount = max(0, $subtotal - (int) $order->total_amount);

        $profile = app(CafeProfileService::class)->profile();

        return Inertia::render('Receipt/Show', [
            'order' => [
                'id' => $order->id,
                'public_id' => $order->public_id,
                'receipt_token' => $order->receipt_token,
                'order_code' => $order->order_code,
                'status' => $order->status?->value,
                'status_label' => $order->status?->label(),
                'payment_method' => $order->payment_method?->value,
                'payment_label' => $order->payment_method?->label(),
                'total_amount' => (int) $order->total_amount,
                'paid_amount' => $order->paid_amount,
                'remaining_amount' => $order->remaining_amount,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'customer_name' => $order->customer_name,
                'phone' => $order->phone,
                'created_at' => $order->created_at?->toISOString(),
                'cashier_name' => $order->cashier?->name,
                'table_number' => $order->cafeTable?->table_number,
                'items' => $items,
                'payments' => $order->orderPayments
                    ->whereNull('voided_at')
                    ->map(fn ($payment) => [
                        'amount' => (int) $payment->amount,
                        'payment_date' => $payment->payment_date?->toISOString(),
                        'payment_label' => $payment->payment_method?->label(),
                    ])
                    ->values(),
            ],
            'cafe' => array_merge($profile, [
                'receipt_title' => Setting::get('receipt_title') ?: $profile['name'],
                'receipt_header' => (string) Setting::get('receipt_header', ''),
                'receipt_footer' => (string) Setting::get('receipt_footer', ''),
            ]),
            'receiptUrl' => $order->receipt_url,
        ]);
    }
}
