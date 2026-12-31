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
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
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
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', 'string', Rule::in(['all', 'pending', 'processing', 'completed'])],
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

        if ($phone !== null && ! CustomerSession::isValidPhone($phone)) {
            $phone = null;
        }

        $remembered = CustomerSession::rememberedOrderIds();
        $perPage = max(1, (int) config('limits.customer_history_per_page', 10));
        $status = $validated['status'] ?? 'all';

        $orders = $phone === null && $remembered === []
            ? new LengthAwarePaginator([], 0, $perPage)
            : Order::with([
                'items' => fn ($q) => $q->select(['id', 'order_id', 'menu_id', 'quantity', 'subtotal']),
                'items.menu' => fn ($q) => $q->select(['id', 'name']),
            ])
                ->select(['id', 'public_id', 'order_code', 'status', 'total_amount', 'created_at', 'payment_method', 'phone'])
                ->where(function ($q) use ($phone, $remembered) {
                    if ($phone !== null) {
                        $q->where('phone', $phone);
                    }

                    if ($remembered !== []) {
                        $phone === null
                            ? $q->whereIn('id', $remembered)
                            : $q->orWhereIn('id', $remembered);
                    }
                })
                ->where('status', '!=', OrderStatus::Draft->value)
                ->when($status === 'pending', fn ($q) => $q->whereIn('status', [
                    OrderStatus::Submitted->value,
                    OrderStatus::Pending->value,
                ]))
                ->when($status === 'processing', fn ($q) => $q->where('status', OrderStatus::Processing->value))
                ->when($status === 'completed', fn ($q) => $q->where('status', OrderStatus::Completed->value))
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
                ->paginate($perPage);

        $orders = $orders
            ->withQueryString()
            ->through(fn ($o) => [
                'id' => $o->id,
                'public_id' => $o->public_id,
                'order_code' => $o->order_code,
                'status' => $o->status,
                'total_amount' => $o->total_amount,
                'created_at' => $o->created_at->toISOString(),
                'payment_method' => $o->payment_method,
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

        return Inertia::render('Customer/History/Index', [
            'orders' => $orders,
            'filters' => ['status' => $status],
        ]);
    }
}
