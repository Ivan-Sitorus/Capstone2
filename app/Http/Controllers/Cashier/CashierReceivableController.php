<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\ReceivableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CashierReceivableController extends Controller
{
    public function index(Request $request, ReceivableService $receivableService): Response
    {
        $rules = [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:unpaid,paid'],
            'order_from' => ['nullable', 'date'],
            'order_to' => ['nullable', 'date'],
            'payment_from' => ['nullable', 'date'],
            'payment_to' => ['nullable', 'date'],
        ];

        // Bandingkan rentang hanya jika batas awal diisi; after_or_equal
        // terhadap field kosong akan selalu gagal.
        if ($request->filled('order_from')) {
            $rules['order_to'][] = 'after_or_equal:order_from';
        }

        if ($request->filled('payment_from')) {
            $rules['payment_to'][] = 'after_or_equal:payment_from';
        }

        $request->validate($rules);

        $query = Order::query()
            ->where('payment_method', PaymentMethod::PayLater->value)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->with([
                'cashier:id,name',
                'items.menu:id,name',
                'orderPayments' => fn ($q) => $q->with('cashier:id,name')->orderBy('payment_date'),
            ])
            ->when($request->search, fn ($q) => $q->where(function ($sub) use ($request) {
                $term = '%'.$request->search.'%';
                $sub->where('order_code', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('phone', 'like', $term);
            }))
            // Tanggal pesanan adalah dasar utama filter piutang.
            ->when($request->order_from, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->order_to, fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
            // Filter tambahan: piutang yang memiliki pembayaran aktif pada rentang itu.
            ->when($request->payment_from || $request->payment_to, fn ($q) => $q->whereHas(
                'orderPayments',
                fn ($payment) => $payment
                    ->whereNull('voided_at')
                    ->when($request->payment_from, fn ($p, $date) => $p->whereDate('payment_date', '>=', $date))
                    ->when($request->payment_to, fn ($p, $date) => $p->whereDate('payment_date', '<=', $date))
            ));

        // paid_amount adalah agregat, jadi filter memakai subquery portabel
        // yang sama dengan hitungan pesanan aktif.
        $receivableService->applyStatusFilter($query, $request->status);

        $perPage = max(1, (int) config('limits.per_page', 25));

        $orders = $query->latest()->paginate($perPage)->withQueryString();

        $orders->through(fn (Order $order) => [
            'id' => $order->id,
            'order_code' => $order->order_code,
            'customer_name' => $order->customer_name,
            'phone' => $order->phone,
            'total_amount' => (int) $order->total_amount,
            'paid_amount' => $order->paid_amount,
            'remaining_amount' => $order->remaining_amount,
            'is_paid' => $order->is_paid,
            'status' => $order->status->value,
            'created_at' => $order->created_at->toISOString(),
            'cashier_name' => $order->cashier?->name,
            'last_payment_date' => $order->orderPayments
                ->whereNull('voided_at')
                ->sortByDesc('payment_date')
                ->first()?->payment_date?->toISOString(),
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->menu?->name ?? 'Menu dihapus',
                'quantity' => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'subtotal' => (int) $item->subtotal,
            ])->values(),
            'payments' => $order->orderPayments->map(fn ($payment) => [
                'id' => $payment->id,
                'amount' => (int) $payment->amount,
                'payment_method' => $payment->payment_method->value,
                'payment_date' => $payment->payment_date->toISOString(),
                'cashier_name' => $payment->cashier?->name,
                'note' => $payment->note,
                'voided_at' => $payment->voided_at?->toISOString(),
            ])->values(),
        ]);

        return Inertia::render('Cashier/Receivables/Index', [
            'orders' => $orders,
            'filters' => $request->only([
                'search',
                'status',
                'order_from',
                'order_to',
                'payment_from',
                'payment_to',
            ]),
        ]);
    }

    public function recordPayment(
        Request $request,
        Order $order,
        ReceivableService $receivableService,
    ): JsonResponse|RedirectResponse {
        if ($order->payment_method !== PaymentMethod::PayLater) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => 'Pesanan ini bukan piutang.'], 409);
            }

            return back()->withErrors(['amount' => 'Pesanan ini bukan piutang.']);
        }

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'in:cash,qris,transfer'],
            'payment_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $payment = $receivableService->recordPayment($order, $validated, $request->user());
        } catch (ValidationException $e) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'message' => collect($e->errors())->flatten()->first(),
                    'errors' => $e->errors(),
                ], 422);
            }

            return back()->withErrors($e->errors())->withInput();
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Pembayaran berhasil dicatat.',
                'payment_id' => $payment->id,
                'paid_amount' => $order->refresh()->paid_amount,
                'remaining_amount' => $order->remaining_amount,
                'is_paid' => $order->is_paid,
            ]);
        }

        return back()->with('success', 'Pembayaran berhasil dicatat.');
    }
}
