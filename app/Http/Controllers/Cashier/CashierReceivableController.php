<?php

namespace App\Http\Controllers\Cashier;

use App\Actions\Receivable\Exceptions\ReceivablePaymentException;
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
        ];

        // Bandingkan rentang hanya jika batas awal diisi; after_or_equal
        // terhadap field kosong akan selalu gagal.
        if ($request->filled('order_from')) {
            $rules['order_to'][] = 'after_or_equal:order_from';
        }

        $request->validate($rules);

        $query = Order::query()
            ->where('payment_method', PaymentMethod::PayLater->value)
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Draft->value])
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
            // Tanggal pesanan adalah satu-satunya rentang tanggal pada piutang.
            ->when($request->order_from, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->order_to, fn ($q, $date) => $q->whereDate('created_at', '<=', $date));

        // paid_amount adalah agregat, jadi filter memakai subquery portabel
        // yang sama dengan hitungan pesanan aktif.
        $receivableService->applyStatusFilter($query, $request->status);

        $perPage = max(1, (int) config('limits.per_page', 25));

        $orders = $query->latest()->paginate($perPage)->withQueryString();

        $orders->through(fn (Order $order) => [
            'id' => $order->id,
            'public_id' => $order->public_id,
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

        if ($order->status === OrderStatus::Cancelled) {
            return $this->cancelledOrderResponse($request);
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
            $status = $e instanceof ReceivablePaymentException && $e->status === 409 ? 409 : 422;

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'message' => collect($e->errors())->flatten()->first(),
                    'errors' => $e->errors(),
                ], $status);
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

    private function cancelledOrderResponse(Request $request): JsonResponse|RedirectResponse
    {
        $message = 'Pesanan sudah dibatalkan dan tidak dapat menerima pembayaran.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 409);
        }

        return back()->withErrors(['amount' => $message]);
    }
}
