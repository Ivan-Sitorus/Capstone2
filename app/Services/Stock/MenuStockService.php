<?php

namespace App\Services\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Menu availability derived from ingredient stock.
 *
 * Transaction: no (read-only).
 * Side effects: none (read-only).
 * Caller: menu listings, order validation, and stock reservation flows.
 */
final class MenuStockService
{
    /**
     * Available servings for many menus in one aggregate query.
     *
     * Returned map: menu id => servings. A menu without a usable recipe is
     * `null` (stock not tracked / effectively unlimited). Menus that are
     * missing or soft-deleted are absent from the map. Recipe rows whose
     * `ingredient_id` is null are ignored; a recipe row pointing at a
     * soft-deleted ingredient contributes zero stock.
     *
     * @param  array<int, int|string>  $menuIds
     * @return array<int, int|null>
     */
    public function availableServingsForMenus(array $menuIds): array
    {
        $menuIds = array_values(array_unique(array_map('intval', $menuIds)));

        if ($menuIds === []) {
            return [];
        }

        $today = now()->toDateString();

        $stockByIngredient = DB::table('ingredient_batches')
            ->select('ingredient_id')
            ->selectRaw('SUM(quantity) as total_quantity')
            ->whereNull('deleted_at')
            ->where('quantity', '>', 0)
            ->where(function ($query) use ($today): void {
                $query->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>', $today)
                    ->orWhere('allow_expired_usage', true);
            })
            ->groupBy('ingredient_id');

        $rows = DB::table('menus as m')
            ->leftJoin('menu_ingredients as mi', function ($join): void {
                $join->on('mi.menu_id', '=', 'm.id')
                    ->whereNotNull('mi.ingredient_id');
            })
            ->leftJoin('ingredients as i', function ($join): void {
                $join->on('i.id', '=', 'mi.ingredient_id')
                    ->whereNull('i.deleted_at');
            })
            ->leftJoinSub($stockByIngredient, 'stock', 'stock.ingredient_id', '=', 'i.id')
            ->whereNull('m.deleted_at')
            ->whereIn('m.id', $menuIds)
            ->groupBy('m.id')
            ->select('m.id as menu_id')
            ->selectRaw(
                'MIN(CASE WHEN mi.id IS NULL THEN NULL '
                .'WHEN mi.quantity_used > 0 '
                .'THEN COALESCE(stock.total_quantity, 0) / mi.quantity_used '
                .'ELSE 0 END) as available_servings'
            )
            ->get();

        $availability = [];

        foreach ($rows as $row) {
            $raw = $row->available_servings;

            // Ratios come back as numeric/float per driver; round before
            // flooring so decimal float noise never hides a whole serving.
            $availability[(int) $row->menu_id] = $raw === null
                ? null
                : (int) floor(round((float) $raw, 6));
        }

        return $availability;
    }
}
