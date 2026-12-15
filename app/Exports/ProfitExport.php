<?php

namespace App\Exports;

use App\Enums\OrderStatus;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

class ProfitExport extends AbstractXlsxExport
{
    public function headers(): array
    {
        return [
            'Tanggal',
            'Jumlah Pesanan',
            'Pendapatan',
            'HPP',
            'Laba Kotor',
        ];
    }

    public function countRows(string $startDate, string $endDate): int
    {
        [$start, $end] = $this->range($startDate, $endDate);

        $reportDate = BusinessTime::localDate('orders.created_at');

        $itemTotals = DB::table('order_items')
            ->selectRaw('order_id, SUM(unit_price * quantity) AS revenue, SUM(cost_price * quantity) AS cogs, SUM(subtotal) AS subtotal_total')
            ->groupBy('order_id');

        $days = DB::table('orders')
            ->joinSub($itemTotals, 'item_totals', 'item_totals.order_id', '=', 'orders.id')
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->whereNotIn('orders.status', [
                OrderStatus::Cancelled->value,
                OrderStatus::Draft->value,
                OrderStatus::Submitted->value,
            ])
            ->selectRaw($reportDate.' AS report_date')
            ->groupByRaw($reportDate);

        return DB::query()->fromSub($days, 'profit_days')->count();
    }

    protected function rowsForPeriod(string $periodStart, string $periodEnd): iterable
    {
        [$start, $end] = $this->range($periodStart, $periodEnd);

        $reportDate = BusinessTime::localDate('orders.created_at');

        $itemTotals = DB::table('order_items')
            ->selectRaw('order_id, SUM(unit_price * quantity) AS revenue, SUM(cost_price * quantity) AS cogs, SUM(subtotal) AS subtotal_total')
            ->groupBy('order_id');

        $rows = DB::table('orders')
            ->joinSub($itemTotals, 'item_totals', 'item_totals.order_id', '=', 'orders.id')
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->whereNotIn('orders.status', [
                OrderStatus::Cancelled->value,
                OrderStatus::Draft->value,
                OrderStatus::Submitted->value,
            ])
            ->selectRaw($reportDate.' AS report_date')
            ->selectRaw('COUNT(*) AS orders_count')
            ->selectRaw('COALESCE(SUM(item_totals.revenue), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(item_totals.cogs), 0) AS cogs')
            ->selectRaw('COALESCE(SUM(item_totals.subtotal_total), 0) - COALESCE(SUM(orders.total_amount), 0) AS discount')
            ->groupByRaw($reportDate)
            ->orderBy('report_date')
            ->cursor();

        foreach ($rows as $row) {
            $revenue = (int) $row->revenue;
            $cogs = (int) $row->cogs;
            $discount = max(0, (int) $row->discount);

            yield [
                (string) $row->report_date,
                (int) $row->orders_count,
                $revenue,
                $cogs,
                $revenue - $cogs - $discount,
            ];
        }
    }
}
