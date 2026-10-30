<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Inertia\Inertia;
use Inertia\Response;

class CashierActiveOrdersController extends Controller
{
    public function index(): Response
    {
        $orders = Order::with(['items.menu', 'cafeTable', 'cashier', 'orderPayments'])
            ->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
            ->where(function ($q) {
                // Pesanan dari kasir: selalu ditampilkan
                $q->where('order_type', OrderType::Cashier->value)
                  // Pesanan dari pelanggan via QR:
                    ->orWhere(fn ($q2) => $q2->where('order_type', OrderType::Qr->value)
                        ->where(fn ($q3) =>
                            // Tunai: ditampilkan begitu dipilih.
                            $q3->where('payment_method', PaymentMethod::Cash->value)
                               // QRIS: bukti opsional, jadi semua QRIS yang belum
                               // selesai harus terlihat kasir untuk diterima.
                                ->orWhere('payment_method', PaymentMethod::Qris->value)
                        )
                    );
            })
            ->latest()
            ->get();

        $counts = [
            'all' => $orders->count(),
            'pending' => $orders->where('status', OrderStatus::Pending)->count(),
            'processing' => $orders->where('status', OrderStatus::Processing)->count(),
            'belum_bayar' => $orders->filter(fn ($o) => ! $o->is_paid)->count(),
        ];

        $ordersData = $orders->map(fn ($o) => [
            'id' => $o->id,
            'order_code' => $o->order_code,
            'status' => $o->status,
            'payment_method' => $o->payment_method,
            'customer_name' => $o->customer_name,
            'table_number' => $o->cafeTable?->table_number,
            'created_at' => $o->created_at->toISOString(),
            'itemsSummary' => $o->items->map(fn ($i) => $i->quantity.'x '.($i->menu?->name ?? 'Menu dihapus'))->join(', '),
            'total_amount' => $o->total_amount,
            'paid_amount' => $o->paid_amount,
            'remaining_amount' => $o->remaining_amount,
            'is_paid' => $o->is_paid,
            'phone' => $o->phone,
            'last_payment_date' => $o->orderPayments
                ->whereNull('voided_at')
                ->sortByDesc('payment_date')
                ->first()?->payment_date?->toISOString(),
            'payment_proof_url' => $o->payment_proof_url,
            'rejection_note' => $o->rejection_note,
            'qris_note' => $o->qris_note,
            'qris_status' => $o->qris_status,
            'items' => $o->items->map(fn ($i) => [
                'name' => $i->menu?->name ?? 'Menu dihapus',
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'subtotal' => $i->subtotal,
            ]),
        ]);

        return Inertia::render('Cashier/ActiveOrders', [
            'orders' => $ordersData,
            'counts' => $counts,
        ]);
    }
}
