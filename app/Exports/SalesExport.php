<?php

namespace App\Exports;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ekspor penjualan satu berkas dengan tiga sheet logis.
 *
 * Sheet `Penjualan` berisi satu baris per pesanan (dengan kolom bulan untuk
 * agregasi), `Item Pesanan` memecah pesanan menjadi baris item, dan
 * `Pembayaran Piutang` mencatat pembayaran beserta `voided_at` agar baris
 * yang dibatalkan tetap terlihat sebagai jejak audit.
 *
 * Transaction: no (read-only).
 * Side effects: none.
 * Caller: ReportType::Sales via ExportDownloadController (streaming sinkron).
 */
class SalesExport extends AbstractXlsxExport
{
    private const SHEET_ORDERS = 'Penjualan';

    private const SHEET_ITEMS = 'Item Pesanan';

    private const SHEET_PAYMENTS = 'Pembayaran Piutang';

    public function headers(): array
    {
        return $this->orderHeaders();
    }

    /**
     * @return list<string>
     */
    protected function headersForSheet(string $sheetTitle): array
    {
        return match ($sheetTitle) {
            self::SHEET_ORDERS => $this->orderHeaders(),
            self::SHEET_ITEMS => ['Kode Pesanan', 'Tanggal & Waktu', 'Pelanggan', 'Menu', 'Jumlah', 'Harga Satuan', 'Subtotal'],
            self::SHEET_PAYMENTS => ['Kode Pesanan', 'Tanggal Pembayaran', 'Pelanggan', 'Metode Pembayaran', 'Jumlah', 'Kasir', 'Catatan', 'Dibatalkan Pada'],
            default => throw new InvalidArgumentException("Unknown sales export sheet [{$sheetTitle}]."),
        };
    }

    protected function includeEmptySheet(string $sheetTitle): bool
    {
        return true;
    }

    public function countRows(string $startDate, string $endDate): int
    {
        [$start, $end] = $this->range($startDate, $endDate);

        $orders = DB::table('orders')
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->whereNotIn('orders.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->count();

        $items = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.created_at', '>=', $start)
            ->where('o.created_at', '<', $end)
            ->whereNotIn('o.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->count();

        $payments = DB::table('order_payments as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->where('op.payment_date', '>=', $start)
            ->where('op.payment_date', '<', $end)
            ->whereNotIn('o.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->count();

        return $orders + $items + $payments;
    }

    /**
     * @return iterable<string, iterable<int, array<int, mixed>>>
     */
    protected function sheetSources(string $startDate, string $endDate): iterable
    {
        yield self::SHEET_ORDERS => $this->rowsForPeriod($startDate, $endDate);
        yield self::SHEET_ITEMS => $this->itemRows($startDate, $endDate);
        yield self::SHEET_PAYMENTS => $this->paymentRows($startDate, $endDate);
    }

    /**
     * Satu baris per pesanan pada rentang tanggal pesanan.
     *
     * @return iterable<int, array<int, mixed>>
     */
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
            ->whereNotIn('orders.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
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
            $createdAt = BusinessTime::toDisplay($row->created_at);

            yield [
                $createdAt->format('Y-m'),
                (string) $row->order_code,
                $createdAt->format('Y-m-d H:i:s'),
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

    /**
     * Satu baris per item pesanan pada rentang tanggal pesanan.
     *
     * @return iterable<int, array<int, mixed>>
     */
    private function itemRows(string $periodStart, string $periodEnd): iterable
    {
        [$start, $end] = $this->range($periodStart, $periodEnd);

        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->leftJoin('menus as m', 'm.id', '=', 'oi.menu_id')
            ->where('o.created_at', '>=', $start)
            ->where('o.created_at', '<', $end)
            ->whereNotIn('o.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->select([
                'oi.id as id',
                'o.order_code',
                'o.created_at',
                'o.customer_name',
                'm.name as menu_name',
                'oi.quantity',
                'oi.unit_price',
                'oi.subtotal',
            ]);

        foreach ($query->lazyById($this->chunkSize(), 'oi.id', 'id') as $row) {
            yield [
                (string) $row->order_code,
                BusinessTime::toDisplay($row->created_at)->format('Y-m-d H:i:s'),
                $row->customer_name ?: '-',
                $row->menu_name ?: '-',
                (int) $row->quantity,
                (int) $row->unit_price,
                (int) $row->subtotal,
            ];
        }
    }

    /**
     * Satu baris per pembayaran piutang pada rentang tanggal pembayaran,
     * termasuk baris yang sudah di-void agar audit tetap lengkap.
     *
     * @return iterable<int, array<int, mixed>>
     */
    private function paymentRows(string $periodStart, string $periodEnd): iterable
    {
        [$start, $end] = $this->range($periodStart, $periodEnd);

        $query = DB::table('order_payments as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->leftJoin('users as u', 'u.id', '=', 'op.cashier_id')
            ->where('op.payment_date', '>=', $start)
            ->where('op.payment_date', '<', $end)
            ->whereNotIn('o.status', [OrderStatus::Draft->value, OrderStatus::Submitted->value])
            ->select([
                'op.id as id',
                'op.payment_date',
                'op.amount',
                'op.payment_method',
                'op.note',
                'op.voided_at',
                'o.order_code',
                'o.customer_name',
                'u.name as cashier_name',
            ]);

        foreach ($query->lazyById($this->chunkSize(), 'op.id', 'id') as $row) {
            yield [
                (string) $row->order_code,
                BusinessTime::toDisplay($row->payment_date)->format('Y-m-d H:i:s'),
                $row->customer_name ?: '-',
                PaymentMethod::tryFrom((string) $row->payment_method)?->label() ?? (string) $row->payment_method,
                (int) $row->amount,
                $row->cashier_name ?: '-',
                $row->note ?: '',
                $row->voided_at ? BusinessTime::toDisplay($row->voided_at)->format('Y-m-d H:i:s') : '-',
            ];
        }
    }

    /**
     * @return list<string>
     */
    private function orderHeaders(): array
    {
        return [
            'Bulan',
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
}
