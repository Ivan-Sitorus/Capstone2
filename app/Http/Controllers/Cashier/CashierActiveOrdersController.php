<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

class CashierActiveOrdersController extends Controller
{
    public function index(): Response
    {
        $perPage = max(1, (int) config('limits.per_page', 25));

        // Hitung seluruh tab dengan satu query agregat. Jangan memuat
        // koleksi pesanan untuk menghitung, karena jumlah pesanan aktif bisa
        // tumbuh tanpa batas.
        $counts = $this->aggregateCounts();

        $orders = $this->activeOrdersQuery()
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
            ->through(fn (Order $o) => [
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
            'orders' => $orders,
            'counts' => $counts,
        ]);
    }

    /**
     * Pesanan aktif = semua pesanan kasir yang belum selesai/dibatalkan,
     * ditambah pesanan QR tunai/QRIS (bukti QRIS opsional).
     */
    private function activeOrdersQuery(): Builder
    {
        return Order::query()
            ->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
            ->where(function (Builder $q) {
                // Pesanan dari kasir: selalu ditampilkan
                $q->where('order_type', OrderType::Cashier->value)
                  // Pesanan dari pelanggan via QR:
                    ->orWhere(fn (Builder $q2) => $q2->where('order_type', OrderType::Qr->value)
                        ->where(fn (Builder $q3) =>
                            // Tunai: ditampilkan begitu dipilih.
                            $q3->where('payment_method', PaymentMethod::Cash->value)
                               // QRIS: bukti opsional, jadi semua QRIS yang belum
                               // selesai harus terlihat kasir untuk diterima.
                                ->orWhere('payment_method', PaymentMethod::Qris->value)
                        )
                    );
            });
    }

    /**
     * @return array{all: int, pending: int, processing: int, unpaid: int, belum_bayar: int}
     */
    private function aggregateCounts(): array
    {
        // Sama dengan accessor Order::paid_amount: non-utang selalu dianggap
        // lunas, utang lunas bila total pembayaran tidak void >= total_amount.
        $paidSubquery = '(SELECT COALESCE(SUM(op.amount), 0) FROM order_payments op WHERE op.order_id = orders.id AND op.voided_at IS NULL)';

        $row = $this->activeOrdersQuery()
            ->selectRaw(
                'COUNT(*) AS aggregate_all, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS aggregate_pending, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS aggregate_processing, '
                ."COALESCE(SUM(CASE WHEN payment_method = ? AND {$paidSubquery} < orders.total_amount THEN 1 ELSE 0 END), 0) AS aggregate_unpaid",
                [OrderStatus::Pending->value, OrderStatus::Processing->value, PaymentMethod::PayLater->value],
            )
            ->first();

        $unpaid = (int) ($row?->aggregate_unpaid ?? 0);

        return [
            'all' => (int) ($row?->aggregate_all ?? 0),
            'pending' => (int) ($row?->aggregate_pending ?? 0),
            'processing' => (int) ($row?->aggregate_processing ?? 0),
            // `belum_bayar` dipertahankan untuk kompatibilitas UI lama;
            // `unpaid` adalah nama yang dipakai kontrak pagination.
            'unpaid' => $unpaid,
            'belum_bayar' => $unpaid,
        ];
    }
}
