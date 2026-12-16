<?php

namespace App\Http\Controllers\Customer;

use App\Actions\PlaceCustomerOrderAction;
use App\Enums\OrderStatus;
use App\Exceptions\MenuUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\CustomerSession;
use App\Support\QueryGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class CustomerOrderController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        try {
            return app(PlaceCustomerOrderAction::class)->handle($request);
        } catch (MenuUnavailableException $e) {
            // Menu yang dinonaktifkan/dihapus setelah di-cache di perangkat
            // harus muncul sebagai konflik, bukan 500.
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function history(Request $request): Response
    {
        // Rentang tanggal bersifat opsional. Bila dikirim, QueryGuard menolak
        // rentang yang melebihi limits.customer_history_max_days (HTTP 422
        // untuk permintaan JSON) sebelum query berjalan.
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        QueryGuard::assertDateRange(
            $request->input('from'),
            $request->input('to'),
            (int) config('limits.customer_history_max_days'),
        );

        // Nomor telepon berasal dari identitas sesi di sisi server, bukan dari
        // request. Parameter query `?phone=` yang dikendalikan penyerang diabaikan
        // agar endpoint tidak dapat dipakai membaca pesanan pelanggan lain.
        $phone = CustomerSession::phone();
        $perPage = max(1, (int) config('limits.customer_history_per_page', 10));

        $orders = $phone === null
            ? new LengthAwarePaginator([], 0, $perPage)
            : Order::with([
                'items' => fn ($q) => $q->select(['id', 'order_id', 'menu_id', 'quantity', 'subtotal']),
                'items.menu' => fn ($q) => $q->select(['id', 'name']),
            ])
                ->select(['id', 'public_id', 'order_code', 'receipt_token', 'status', 'total_amount', 'created_at', 'payment_method', 'customer_name', 'phone'])
                ->where('phone', $phone)
                ->where('status', '!=', OrderStatus::Draft->value)
                ->when($request->filled('from'), fn ($q) => $q->where(
                    'created_at',
                    '>=',
                    Carbon::parse($request->input('from'))->startOfDay(),
                ))
                ->when($request->filled('to'), fn ($q) => $q->where(
                    'created_at',
                    '<',
                    Carbon::parse($request->input('to'))->startOfDay()->addDay(),
                ))
                ->latest()
                ->paginate($perPage)
                ->withQueryString()
                ->through(fn ($o) => [
                    'id' => $o->id,
                    'public_id' => $o->public_id,
                    'order_code' => $o->order_code,
                    'status' => $o->status,
                    'total_amount' => $o->total_amount,
                    'created_at' => $o->created_at->toISOString(),
                    'payment_method' => $o->payment_method,
                    'customer_name' => $o->customer_name,
                    'receipt_url' => $o->receipt_url,
                    'itemsSummary' => $o->items
                        ->map(fn ($i) => "{$i->quantity}x ".($i->menu?->name ?? 'Menu dihapus'))
                        ->join(', '),
                    'items' => $o->items->map(fn ($i) => [
                        'name' => $i->menu?->name ?? 'Menu dihapus',
                        'quantity' => $i->quantity,
                        'subtotal' => (float) $i->subtotal,
                    ])->values()->toArray(),
                ]);

        return Inertia::render('Customer/History/Index', ['orders' => $orders]);
    }

    public function showStatus(Order $order): Response|RedirectResponse
    {
        if ($order->status === OrderStatus::Draft) {
            return redirect()->route('customer.payment.choose', ['order' => $order->public_id]);
        }

        $order->load(['items.menu', 'cafeTable']);

        return Inertia::render('Customer/Order/Status', [
            'order' => [
                'id' => $order->id,
                'public_id' => $order->public_id,
                'order_code' => $order->order_code,
                'status' => $order->status,
                'total_amount' => $order->total_amount,
                'payment_method' => $order->payment_method,
                'created_at' => $order->created_at->toISOString(),
                'qris_status' => $order->qris_status,
                'rejection_note' => $order->rejection_note,
                'table_number' => $order->cafeTable?->table_number,
                'items' => $order->items->map(fn ($item) => [
                    'name' => $item->menu?->name ?? 'Menu dihapus',
                    'quantity' => (int) $item->quantity,
                    'subtotal' => (int) $item->subtotal,
                ])->values(),
            ],
        ]);
    }
}
