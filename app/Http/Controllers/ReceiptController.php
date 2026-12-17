<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Services\CafeProfileService;
use App\Support\CustomerSession;
use App\Support\Feature;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptController extends Controller
{
    /**
     * Halaman pesanan/struk terpadu dialamatkan oleh `public_id` UUID v4 yang
     * sulit ditebak. Sengaja tidak ada kedaluwarsa, tanda tangan, atau varian
     * cetak/PDF. Pemilik pesanan yang masih Draft diarahkan ke halaman
     * pembayaran; publik yang membuka Draft mendapat 404.
     */
    public function show(Order $order): Response|RedirectResponse
    {
        $isOwner = CustomerSession::owns($order);

        if ($order->status === OrderStatus::Draft) {
            if ($isOwner) {
                return redirect()->route('customer.payment.choose', ['order' => $order->public_id]);
            }

            abort(404);
        }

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
                'created_at' => $order->created_at?->toISOString(),
                'cashier_name' => $order->cashier?->name,
                'table_number' => $order->cafeTable?->table_number,
                'qris_status' => $order->qris_status?->value,
                'rejection_note' => $order->rejection_note,
                'items' => $items,
                'payments' => $order->orderPayments
                    ->whereNull('voided_at')
                    ->map(fn ($payment) => [
                        'amount' => (int) $payment->amount,
                        'payment_date' => $payment->payment_date?->toISOString(),
                        'payment_label' => $payment->payment_method?->label(),
                        'payment_method' => $payment->payment_method?->value,
                    ])
                    ->values(),
            ],
            'cafe' => array_merge($profile, [
                'receipt_title' => Setting::get('receipt_title') ?: $profile['name'],
                'receipt_header' => (string) Setting::get('receipt_header', ''),
            ]),
            'receiptUrl' => $order->receipt_url,
            'isOwner' => $isOwner,
            'qrisProofEnabled' => Feature::enabled('qris_proof'),
            'whatsappShareEnabled' => Feature::enabled('receipt_whatsapp'),
        ]);
    }
}
