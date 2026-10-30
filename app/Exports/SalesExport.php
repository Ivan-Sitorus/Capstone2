<?php

namespace App\Exports;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SalesExport extends AbstractXlsxExport
{
    public function headers(): array
    {
        return [
            'Kode Pesanan',
            'Tanggal & Waktu',
            'Pelanggan',
            'Kasir',
            'Tipe Pesanan',
            'Metode Pembayaran',
            'Status',
            'Subtotal',
            'Diskon',
            'Total',
        ];
    }

    protected function rowsForPeriod(string $periodStart, string $periodEnd): iterable
    {
        [$start, $end] = $this->range($periodStart, $periodEnd);

        $itemTotals = DB::table('order_items')
            ->selectRaw('order_id, SUM(subtotal) AS subtotal_total')
            ->groupBy('order_id');

        $query = DB::table('orders')
            ->leftJoinSub($itemTotals, 'item_totals', 'item_totals.order_id', '=', 'orders.id')
            ->leftJoin('users', 'users.id', '=', 'orders.cashier_id')
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->select([
                'orders.id as id',
                'orders.order_code',
                'orders.created_at',
                'orders.customer_name',
                'users.name as cashier_name',
                'orders.order_type',
                'orders.payment_method',
                'orders.status',
                'orders.total_amount',
            ])
            ->selectRaw('COALESCE(item_totals.subtotal_total, 0) AS subtotal_total');

        foreach ($query->lazyById($this->chunkSize(), 'orders.id', 'id') as $row) {
            $subtotal = (int) $row->subtotal_total;
            $total = (int) $row->total_amount;

            yield [
                (string) $row->order_code,
                Carbon::parse($row->created_at)->format('Y-m-d H:i:s'),
                $row->customer_name ?: '-',
                $row->cashier_name ?: '-',
                OrderType::tryFrom((string) $row->order_type)?->label() ?? (string) $row->order_type,
                $row->payment_method
                    ? PaymentMethod::tryFrom((string) $row->payment_method)?->label() ?? (string) $row->payment_method
                    : '-',
                OrderStatus::tryFrom((string) $row->status)?->label() ?? (string) $row->status,
                $subtotal,
                max(0, $subtotal - $total),
                $total,
            ];
        }
    }
}
