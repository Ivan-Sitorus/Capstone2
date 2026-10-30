<?php

namespace App\Exports;

use App\Enums\MovementType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class IngredientUsageExport extends AbstractXlsxExport
{
    public function headers(): array
    {
        return [
            'Date',
            'Ingredient',
            'Menu',
            'Quantity Used',
            'Movement Type',
            'Reference',
        ];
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
                'm.name as menu_name',
                'sm.quantity_change',
                'sm.movement_type',
                'sm.reference',
                'o.order_code',
            ]);

        foreach ($query->lazyById($this->chunkSize(), 'sm.id', 'id') as $row) {
            yield [
                Carbon::parse($row->created_at)->toDateString(),
                (string) $row->ingredient_name,
                $row->menu_name ?: '',
                round(abs((float) $row->quantity_change), 3),
                MovementType::tryFrom((string) $row->movement_type)?->value ?? (string) $row->movement_type,
                $row->reference ?: ($row->order_code ?: ''),
            ];
        }
    }
}
