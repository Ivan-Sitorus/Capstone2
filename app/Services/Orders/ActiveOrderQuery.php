<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Services\ReceivableService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu definisi pesanan aktif dan hitungannya untuk semua layar kasir.
 *
 * Aktif = belum selesai/dibatalkan dan terlihat oleh kasir (pesanan kasir
 * atau pesanan QR tunai/QRIS), termasuk submitted yang belum diterima kasir.
 * Hitungan `pending` menggabungkan submitted + pending karena keduanya
 * menunggu aksi kasir. Hitungan memakai satu query agregat, bukan memuat
 * koleksi pesanan.
 *
 * Transaction: no (read-only).
 * Side effects: none (read-only).
 * Caller: CashierActiveOrdersController, DashboardService.
 */
final class ActiveOrderQuery
{
    public function query(): Builder
    {
        return Order::query()
            ->whereNotIn('status', [
                OrderStatus::Draft->value,
                OrderStatus::Completed->value,
                OrderStatus::Cancelled->value,
            ])
            ->cashierVisible();
    }

    /**
     * Daftar aktif yang sudah dipersempit filter pencarian, tanggal, metode,
     * dan tab status. Filter status hanya berlaku untuk daftar, bukan hitungan.
     */
    public function filteredQuery(ActiveOrderFilters $filters): Builder
    {
        $query = $this->applyFilters($this->query(), $filters);

        return match ($filters->status) {
            // Tab `pending` mencakup submitted (belum diterima) + pending
            // (sudah diterima, belum diproses): keduanya menunggu aksi kasir.
            'pending' => $query->whereIn('status', [OrderStatus::Submitted->value, OrderStatus::Pending->value]),
            'processing' => $query->where('status', OrderStatus::Processing->value),
            'unpaid' => $query
                ->where('payment_method', PaymentMethod::PayLater->value)
                ->whereRaw(ReceivableService::paidAmountSql().' < orders.total_amount'),
            default => $query,
        };
    }

    /**
     * Terapkan filter yang juga memengaruhi hitungan tab: pencarian kode
     * pesanan, tanggal pesanan, dan metode pembayaran.
     */
    private function applyFilters(Builder $query, ActiveOrderFilters $filters): Builder
    {
        return $query
            ->when(
                $filters->search !== null,
                fn (Builder $q) => $q->whereLike('order_code', '%'.$filters->search.'%'),
            )
            ->when(
                $filters->date !== null,
                fn (Builder $q) => $q->whereDate('created_at', $filters->date),
            )
            ->when(
                $filters->method !== null,
                fn (Builder $q) => $q->where('payment_method', $filters->method),
            );
    }

    /**
     * @return array{all: int, pending: int, processing: int, unpaid: int, belum_bayar: int}
     */
    public function aggregateCounts(?ActiveOrderFilters $filters = null): array
    {
        $paidSubquery = ReceivableService::paidAmountSql();

        $row = $this->applyFilters($this->query(), $filters ?? new ActiveOrderFilters)
            ->selectRaw(
                'COUNT(*) AS aggregate_all, '
                .'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END), 0) AS aggregate_pending, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS aggregate_processing, '
                ."COALESCE(SUM(CASE WHEN payment_method = ? AND {$paidSubquery} < orders.total_amount THEN 1 ELSE 0 END), 0) AS aggregate_unpaid",
                [
                    OrderStatus::Submitted->value,
                    OrderStatus::Pending->value,
                    OrderStatus::Processing->value,
                    PaymentMethod::PayLater->value,
                ],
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
