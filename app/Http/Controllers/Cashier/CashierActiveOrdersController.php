<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\ActiveOrderFilters;
use App\Services\Orders\ActiveOrderQuery;
use App\Services\Orders\SubmittedOrderReaper;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CashierActiveOrdersController extends Controller
{
    public function __construct(
        private readonly ActiveOrderQuery $activeOrders,
        private readonly SubmittedOrderReaper $submittedReaper,
    ) {}

    public function index(Request $request): Response
    {
        // Tanpa scheduler (Vercel Hobby/Android), daftar aktif juga menjadi
        // titik reaper oportunistik agar submitted kedaluwarsa tidak tampil.
        $this->submittedReaper->reapOpportunistically();

        // `date` masuk ke whereDate() dan `method`/`status` ke klausa SQL,
        // jadi validasi dulu agar nilai liar tidak pernah sampai ke database.
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date'],
            'method' => ['nullable', 'in:cash,qris,pay_later'],
            'status' => ['nullable', 'in:all,pending,processing,unpaid'],
        ]);

        $filters = ActiveOrderFilters::fromArray($validated);

        $perPage = max(1, (int) config('limits.per_page', 25));

        // Hitung seluruh tab dengan satu query agregat. Jangan memuat
        // koleksi pesanan untuk menghitung, karena jumlah pesanan aktif bisa
        // tumbuh tanpa batas. Hitungan mengikuti pencarian/tanggal/metode,
        // tetapi tidak mengikuti tab aktif agar semua tab tetap punya angka.
        $counts = $this->activeOrders->aggregateCounts($filters->withoutStatus());

        $orders = $this->activeOrders->filteredQuery($filters)
            ->with([
                'items' => fn ($q) => $q->select(['id', 'order_id', 'menu_id', 'quantity', 'unit_price', 'subtotal']),
                'items.menu' => fn ($q) => $q->select(['id', 'name']),
                'cafeTable:id,table_number',
                'orderPayments' => fn ($q) => $q->select(['id', 'order_id', 'amount', 'payment_date', 'voided_at']),
            ])
            // Cursor memakai id (auto-increment) sebagai urutan stabil satu
            // kolom. created_at tidak dipakai sebagai kolom cursor karena
            // SQLite menyimpan datetime sebagai teks sehingga nilai ISO-8601
            // Carbon tidak sebanding secara leksikografis.
            ->orderByDesc('id')
            ->cursorPaginate($perPage)
            // Cursor mempertahankan filter di URL prev/next; tanpa ini
            // halaman kedua kembali ke daftar tanpa pencarian/tanggal/metode.
            ->withQueryString()
            ->through(fn (Order $o) => [
                'id' => $o->id,
                'public_id' => $o->public_id,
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
            'orders' => $orders,
            'counts' => $counts,
            'filters' => $filters->toArray(),
        ]);
    }
}
