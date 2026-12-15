<?php

namespace App\Services\Stock;

use App\Enums\ReservationStatus;
use App\Enums\Unit;
use App\Models\Menu;
use App\Services\Orders\DraftOrderReaper;
use App\Services\Orders\SubmittedOrderReaper;
use App\Services\UnitConversionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Menu availability derived from ingredient stock minus active reservations.
 *
 * Transaction: no (read-only; callers that act on the result must lock the
 * referenced ingredient rows inside their own transaction).
 * Side effects: decorating a catalog may opportunistically release expired
 * reservations; the availability query itself is read-only.
 * Caller: menu listings, order validation, and stock reservation flows.
 */
final class MenuStockService
{
    public const AVAILABILITY_SOLD_OUT = 'sold_out';

    public const AVAILABILITY_REMAINING = 'remaining';

    public const AVAILABILITY_UNLIMITED = 'unlimited';

    public function __construct(
        private readonly UnitConversionService $unitConversion = new UnitConversionService,
        private readonly ExpiredReservationReleaser $expiredReservations = new ExpiredReservationReleaser,
        private readonly DraftOrderReaper $draftReaper = new DraftOrderReaper,
        private readonly SubmittedOrderReaper $submittedReaper = new SubmittedOrderReaper,
    ) {}

    /**
     * Available servings for many menus in one aggregate query.
     *
     * Returned map: menu id => servings. A menu without a usable recipe is
     * `null` (stock not tracked / effectively unlimited). Menus that are
     * missing or soft-deleted are absent from the map. Recipe rows whose
     * `ingredient_id` is null are ignored; a recipe row pointing at a
     * soft-deleted ingredient contributes zero stock.
     *
     * Active, unexpired stock reservations are subtracted from the physical
     * servings so a pending QR order holds its stock. Released, consumed and
     * expired reservations are ignored. The result never goes below zero.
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

        $reservedByMenu = DB::table('stock_reservations')
            ->select('menu_id')
            ->selectRaw('SUM(quantity) as reserved_quantity')
            ->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '>', now())
            ->groupBy('menu_id');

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
            ->leftJoinSub($reservedByMenu, 'reserved', 'reserved.menu_id', '=', 'm.id')
            ->whereNull('m.deleted_at')
            ->whereIn('m.id', $menuIds)
            ->select([
                'm.id as menu_id',
                'mi.id as menu_ingredient_id',
                'mi.quantity_used as quantity_used',
                'mi.unit as recipe_unit',
                'i.unit as ingredient_unit',
            ])
            ->selectRaw('COALESCE(stock.total_quantity, 0) as total_quantity')
            ->selectRaw('COALESCE(reserved.reserved_quantity, 0) as reserved_servings')
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $menuId = (int) $row->menu_id;
            $grouped[$menuId] ??= [
                'has_recipe' => false,
                'servings' => null,
                'reserved' => (int) $row->reserved_servings,
            ];
            $grouped[$menuId]['reserved'] = (int) $row->reserved_servings;

            if ($row->menu_ingredient_id === null) {
                continue;
            }

            $grouped[$menuId]['has_recipe'] = true;
            $servings = $this->servingsForRecipeRow($row);

            $grouped[$menuId]['servings'] = $grouped[$menuId]['servings'] === null
                ? $servings
                : min($grouped[$menuId]['servings'], $servings);
        }

        $availability = [];

        foreach ($grouped as $menuId => $entry) {
            $availability[$menuId] = $entry['has_recipe']
                ? max(0, ($entry['servings'] ?? 0) - $entry['reserved'])
                : null;
        }

        return $availability;
    }

    /**
     * Servings contributed by one recipe row.
     *
     * `quantity_used` is recorded in the recipe unit (`menu_ingredients.unit`),
     * so it is converted to the ingredient storage unit before dividing the
     * batch stock. Without this, 9 gram on a kg ingredient would look like
     * 9 kg of stock demand.
     */
    private function servingsForRecipeRow(object $row): int
    {
        $quantityUsed = (float) $row->quantity_used;

        if ($quantityUsed <= 0) {
            return 0;
        }

        $required = $this->unitConversion->recipeQuantityToStorage(
            $quantityUsed,
            $this->unitOrNull($row->recipe_unit),
            $this->unitOrNull($row->ingredient_unit),
        );

        if ($required <= 0) {
            return 0;
        }

        // Ratios come back as numeric/float per driver; round before flooring
        // so decimal float noise never hides a whole serving.
        return (int) floor(round((float) $row->total_quantity / $required, 6));
    }

    private function unitOrNull(mixed $value): ?Unit
    {
        return $value instanceof Unit ? $value : Unit::tryFrom((string) $value);
    }

    /**
     * Available servings for an already-loaded page of menu records.
     *
     * Table and listing callers already hold the records for the current page;
     * accepting them directly keeps availability to one aggregate query instead
     * of one stock lookup per row.
     *
     * @param  iterable<int|string|Menu>  $menus
     * @return array<int, int|null>
     */
    public function availableServingsForMenuRecords(iterable $menus): array
    {
        $menuIds = [];

        foreach ($menus as $menu) {
            $menuIds[] = $menu instanceof Menu ? (int) $menu->getKey() : (int) $menu;
        }

        return $this->availableServingsForMenus($menuIds);
    }

    /**
     * Tempel ketersediaan server segar ke daftar menu datar (satu halaman
     * katalog atau snapshot ID).
     *
     * Model di-clone sebelum diberi atribut agar model pemanggil tidak
     * termutasi. Reaper oportunistik dan query agregat ketersediaan berjalan
     * satu kali untuk seluruh daftar, sama seperti jalur kategori.
     *
     * @param  Collection<int, Menu>  $menus
     * @return Collection<int, Menu>
     */
    public function decorateMenusWithAvailability(Collection $menus): Collection
    {
        $this->runOpportunisticMaintenance();

        $decorated = $menus->map(fn ($menu) => clone $menu)->values();

        $availability = $this->availableServingsForMenus($decorated->pluck('id')->all());

        $this->applyAvailability($decorated, $availability);

        return $decorated;
    }

    /**
     * Tempel ketersediaan server segar ke katalog yang mungkin berasal dari cache.
     *
     * Model di-clone sebelum diberi atribut agar cache katalog tidak ikut
     * menyimpan angka stok lama. Menu tanpa resep mendapat `null` (tidak
     * dibatasi) dan tetap dianggap tersedia.
     *
     * Each menu gets three payload fields: `available_servings` (remaining
     * count, or null when unlimited), `is_available` (orderable now), and
     * `availability_status` (`sold_out`, `remaining`, `unlimited`) so clients
     * distinguish an empty dish from one with servings left without guessing.
     *
     * @param  Collection<int, mixed>  $categories
     * @return Collection<int, mixed>
     */
    public function decorateCategoriesWithAvailability(Collection $categories): Collection
    {
        $this->runOpportunisticMaintenance();

        $decorated = $categories->map(function ($category) {
            $copy = clone $category;
            $copy->setRelation('menus', $category->menus->map(fn ($menu) => clone $menu));

            return $copy;
        });

        $availability = $this->availableServingsForMenus(
            $decorated->flatMap(fn ($category) => $category->menus->pluck('id'))->all()
        );

        $decorated->each(function ($category) use ($availability): void {
            $this->applyAvailability($category->menus, $availability);
        });

        return $decorated;
    }

    /**
     * Cashier grid and customer catalog are the request-path reads that must
     * keep the reservation ledger current when no scheduler runs.
     */
    private function runOpportunisticMaintenance(): void
    {
        $this->expiredReservations->releaseOpportunistically();
        $this->draftReaper->reapOpportunistically();
        $this->submittedReaper->reapOpportunistically();
    }

    /**
     * @param  Collection<int, mixed>  $menus
     * @param  array<int, int|null>  $availability
     */
    private function applyAvailability(Collection $menus, array $availability): void
    {
        foreach ($menus as $menu) {
            $servings = array_key_exists($menu->id, $availability)
                ? $availability[$menu->id]
                : 0;

            $menu->setAttribute('available_servings', $servings);
            $menu->setAttribute('is_available', $servings === null || $servings > 0);
            $menu->setAttribute('availability_status', match (true) {
                $servings === null => self::AVAILABILITY_UNLIMITED,
                $servings > 0 => self::AVAILABILITY_REMAINING,
                default => self::AVAILABILITY_SOLD_OUT,
            });
        }
    }
}
