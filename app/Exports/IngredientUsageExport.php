<?php

namespace App\Exports;

use App\Enums\MovementType;
use App\Enums\Unit;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

class IngredientUsageExport extends AbstractXlsxExport
{
    public function headers(): array
    {
        return [
            'Tanggal & Waktu',
            'Bahan Baku',
            'Menu',
            'Jumlah Digunakan',
            'Satuan',
            'Tipe Pergerakan',
            'Referensi',
        ];
    }

    public function countRows(string $startDate, string $endDate): int
    {
        [$start, $end] = $this->range($startDate, $endDate);

        return DB::table('stock_movements as sm')
            ->join('ingredients as i', 'i.id', '=', 'sm.ingredient_id')
            ->where('sm.created_at', '>=', $start)
            ->where('sm.created_at', '<', $end)
            ->where('sm.quantity_change', '<', 0)
            ->count();
    }

    protected function rowsForPeriod(string $periodStart, string $periodEnd): iterable
    {
        [$start, $end] = $this->range($periodStart, $periodEnd);

        $query = DB::table('stock_movements as sm')
            ->join('ingredients as i', 'i.id', '=', 'sm.ingredient_id')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'sm.order_item_id')
            ->leftJoin('menus as m', 'm.id', '=', 'oi.menu_id')
            ->leftJoin('orders as o', 'o.id', '=', 'sm.order_id')
            ->where('sm.created_at', '>=', $start)
            ->where('sm.created_at', '<', $end)
            ->where('sm.quantity_change', '<', 0)
            ->select([
                'sm.id as id',
                'sm.created_at',
                'i.name as ingredient_name',
                'i.unit as ingredient_unit',
                'm.name as menu_name',
                'sm.quantity_change',
                'sm.movement_type',
                'sm.reference',
                'o.order_code',
            ]);

        foreach ($query->lazyById($this->chunkSize(), 'sm.id', 'id') as $row) {
            yield [
                BusinessTime::toDisplay($row->created_at)->toDateString(),
                (string) $row->ingredient_name,
                $row->menu_name ?: '',
                round(abs((float) $row->quantity_change), 3),
                Unit::tryFrom((string) $row->ingredient_unit)?->label() ?? (string) $row->ingredient_unit,
                MovementType::tryFrom((string) $row->movement_type)?->label() ?? (string) $row->movement_type,
                $row->reference ?: ($row->order_code ?: ''),
            ];
        }
    }
}
