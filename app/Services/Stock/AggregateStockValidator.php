<?php

namespace App\Services\Stock;

use App\Enums\ReservationStatus;
use App\Enums\Unit;
use App\Exceptions\InsufficientStockException;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Services\UnitConversionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Validasi stok tingkat pesanan: menjumlahkan kebutuhan seluruh baris pesanan
 * per bahan baku, bukan per menu.
 *
 * Pemeriksaan per-menu (MenuStockService) membandingkan jumlah porsi satu menu
 * dengan stok bahan yang sama berulang kali. Dua menu yang berbagi satu bahan
 * karena itu bisa sama-sama lolos walau total kebutuhannya melebihi stok.
 * Validator ini menutup celah tersebut: semua baris pesanan diubah ke satuan
 * penyimpanan bahan, dijumlahkan per bahan, lalu dibandingkan dengan stok
 * fisik dikurangi reservation aktif yang belum kedaluwarsa.
 *
 * Transaction: no (caller owns it). Saat dipanggil dari pembuatan pesanan,
 * `assertSufficient()` mengunci baris bahan yang dibutuhkan dengan
 * `lockForUpdate()` sehingga dua pesanan bersamaan tidak dapat sama-sama lolos.
 * Side effects: none (read-only).
 * Caller: PlaceCustomerOrderAction, PlaceCashierOrderAction.
 */
final class AggregateStockValidator
{
    /** Toleransi pembulatan konversi (6 desimal) agar 1 + 1 tidak dianggap 2,000001. */
    private const EPSILON = 0.000001;

    public function __construct(
        private readonly UnitConversionService $unitConversion = new UnitConversionService,
    ) {}

    /**
     * Kunci bahan yang dibutuhkan lalu lempar exception bila total kebutuhan
     * pesanan melebihi stok yang tersedia.
     *
     * Harus dipanggil di dalam transaksi pemanggil. Pesan exception dibuat
     * dalam bahasa Indonesia dan tidak memuat path field request.
     *
     * @param  array<int|string, int|string>  $quantities  menu id => jumlah porsi
     *
     * @throws InsufficientStockException
     */
    public function assertSufficient(array $quantities): void
    {
        $shortages = $this->shortages($quantities, lock: true);

        if ($shortages === []) {
            return;
        }

        $details = array_map(
            static fn (array $shortage): string => sprintf(
                "'%s' (butuh %s %s, tersedia %s %s)",
                $shortage['ingredient_name'],
                self::formatQuantity($shortage['needed']),
                $shortage['unit'],
                self::formatQuantity($shortage['available']),
                $shortage['unit'],
            ),
            $shortages,
        );

        throw new InsufficientStockException(
            'Stok bahan tidak mencukupi: '.implode(', ', $details).'. Silakan sesuaikan jumlah pesanan.'
        );
    }

    /**
     * Kembalikan bahan yang kebutuhannya melebihi stok tersedia.
     *
     * `available` sudah dikurangi reservation aktif (QR yang belum dibayar).
     * Bahan yang sudah di-soft-delete dianggap tidak punya stok.
     *
     * @param  array<int|string, int|string>  $quantities  menu id => jumlah porsi
     * @param  bool  $lock  kunci baris bahan sebelum menghitung (butuh transaksi)
     * @return list<array{ingredient_id: int, ingredient_name: string, needed: float, available: float, unit: string}>
     */
    public function shortages(array $quantities, bool $lock = false): array
    {
        $quantities = $this->normalize($quantities);

        if ($quantities === []) {
            return [];
        }

        $recipeRows = $this->recipeRows(array_keys($quantities));
        $demand = $this->accumulate($recipeRows, $quantities);

        if ($demand === []) {
            return [];
        }

        $ingredientIds = array_keys($demand);
        $deletedIngredients = $this->deletedIngredientIds($ingredientIds);

        if ($lock) {
            $this->lockIngredients($ingredientIds);
        }

        $physical = $this->physicalStock($ingredientIds);
        $reserved = $this->reservedDemand($ingredientIds);

        $shortages = [];

        foreach ($demand as $ingredientId => $entry) {
            $needed = round($entry['needed'], 6);

            if ($needed <= 0) {
                continue;
            }

            // Bahan yang sudah dihapus tidak boleh dijual lagi walau batch
            // lamanya belum ikut terhapus.
            $available = in_array($ingredientId, $deletedIngredients, true)
                ? 0.0
                : round(max(0.0, ($physical[$ingredientId] ?? 0.0) - ($reserved[$ingredientId] ?? 0.0)), 6);

            if ($needed > $available + self::EPSILON) {
                $shortages[] = [
                    'ingredient_id' => $ingredientId,
                    'ingredient_name' => $entry['name'],
                    'needed' => $needed,
                    'available' => $available,
                    'unit' => $entry['unit'],
                ];
            }
        }

        return $shortages;
    }

    /**
     * Baris resep untuk menu yang diminta. Bahan yang sudah dihapus tetap
     * dibaca (left join) supaya kebutuhan atasnya tidak dianggap nol.
     *
     * @param  array<int, int>  $menuIds
     * @return Collection<int, object>
     */
    private function recipeRows(array $menuIds, ?array $ingredientIds = null): Collection
    {
        return DB::table('menu_ingredients as mi')
            ->leftJoin('ingredients as i', 'i.id', '=', 'mi.ingredient_id')
            ->whereIn('mi.menu_id', $menuIds)
            ->whereNotNull('mi.ingredient_id')
            ->when($ingredientIds !== null, fn ($query) => $query->whereIn('mi.ingredient_id', $ingredientIds))
            ->get([
                'mi.menu_id',
                'mi.ingredient_id',
                'mi.quantity_used as quantity_used',
                'mi.unit as recipe_unit',
                'i.name as ingredient_name',
                'i.unit as ingredient_unit',
                'i.deleted_at as ingredient_deleted_at',
            ]);
    }

    /**
     * Jumlahkan kebutuhan per bahan dalam satuan penyimpanan bahan.
     *
     * @param  Collection<int, object>  $recipeRows
     * @param  array<int, int>  $quantities
     * @return array<int, array{needed: float, name: string, unit: string}>
     */
    private function accumulate(Collection $recipeRows, array $quantities): array
    {
        $demand = [];

        foreach ($recipeRows as $row) {
            $menuId = (int) $row->menu_id;
            $servings = $quantities[$menuId] ?? 0;

            if ($servings <= 0) {
                continue;
            }

            $required = $this->unitConversion->recipeQuantityToStorage(
                (float) $row->quantity_used * $servings,
                $this->unitOrNull($row->recipe_unit),
                $this->unitOrNull($row->ingredient_unit),
            );

            if ($required <= 0) {
                continue;
            }

            $ingredientId = (int) $row->ingredient_id;
            $demand[$ingredientId] ??= [
                'needed' => 0.0,
                'name' => (string) ($row->ingredient_name ?? "#{$ingredientId}"),
                'unit' => $this->unitLabel($row->ingredient_unit),
            ];
            $demand[$ingredientId]['needed'] += $required;
        }

        ksort($demand);

        return $demand;
    }

    /**
     * Kebutuhan bahan yang masih ditahan reservation QR aktif dan belum
     * kedaluwarsa. Reservation disimpan per menu, jadi resepnya ikut dibaca.
     *
     * @param  array<int, int>  $ingredientIds
     * @return array<int, float>
     */
    private function reservedDemand(array $ingredientIds): array
    {
        $reservedMenus = DB::table('stock_reservations')
            ->select('menu_id')
            ->selectRaw('SUM(quantity) as reserved_quantity')
            ->where('status', ReservationStatus::Active->value)
            ->where('expires_at', '>', now())
            ->groupBy('menu_id')
            ->pluck('reserved_quantity', 'menu_id');

        if ($reservedMenus->isEmpty()) {
            return [];
        }

        $quantities = [];

        foreach ($reservedMenus as $menuId => $quantity) {
            $quantities[(int) $menuId] = (int) $quantity;
        }

        $rows = $this->recipeRows(array_keys($quantities), $ingredientIds);
        $demand = [];

        foreach ($rows as $row) {
            $menuId = (int) $row->menu_id;
            $servings = $quantities[$menuId] ?? 0;

            if ($servings <= 0) {
                continue;
            }

            $required = $this->unitConversion->recipeQuantityToStorage(
                (float) $row->quantity_used * $servings,
                $this->unitOrNull($row->recipe_unit),
                $this->unitOrNull($row->ingredient_unit),
            );

            if ($required <= 0) {
                continue;
            }

            $ingredientId = (int) $row->ingredient_id;
            $demand[$ingredientId] = ($demand[$ingredientId] ?? 0.0) + $required;
        }

        return $demand;
    }

    /**
     * @param  array<int, int>  $ingredientIds
     * @return array<int, float>
     */
    private function physicalStock(array $ingredientIds): array
    {
        return IngredientBatch::query()
            ->available()
            ->whereIn('ingredient_id', $ingredientIds)
            ->selectRaw('ingredient_id, SUM(quantity) as total_quantity')
            ->groupBy('ingredient_id')
            ->pluck('total_quantity', 'ingredient_id')
            ->map(static fn ($quantity): float => (float) $quantity)
            ->all();
    }

    /**
     * @param  array<int, int>  $ingredientIds
     * @return list<int>
     */
    private function deletedIngredientIds(array $ingredientIds): array
    {
        return Ingredient::withTrashed()
            ->whereIn('id', $ingredientIds)
            ->whereNotNull('deleted_at')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Kunci baris bahan dengan urutan id yang tetap agar dua transaksi tidak
     * saling mengunci dalam urutan berbeda (deadlock).
     *
     * @param  array<int, int>  $ingredientIds
     */
    private function lockIngredients(array $ingredientIds): void
    {
        sort($ingredientIds);

        Ingredient::query()
            ->whereIn('id', $ingredientIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * @param  array<int|string, int|string>  $quantities
     * @return array<int, int>
     */
    private function normalize(array $quantities): array
    {
        $normalized = [];

        foreach ($quantities as $menuId => $quantity) {
            $menuId = (int) $menuId;
            $quantity = (int) $quantity;

            if ($menuId <= 0 || $quantity <= 0) {
                continue;
            }

            $normalized[$menuId] = ($normalized[$menuId] ?? 0) + $quantity;
        }

        ksort($normalized);

        return $normalized;
    }

    private function unitOrNull(mixed $value): ?Unit
    {
        return $value instanceof Unit ? $value : Unit::tryFrom((string) $value);
    }

    private function unitLabel(mixed $value): string
    {
        $unit = $this->unitOrNull($value);

        return $unit?->value ?? '';
    }

    private static function formatQuantity(float $quantity): string
    {
        $formatted = number_format($quantity, 3, ',', '.');
        $formatted = rtrim(rtrim($formatted, '0'), ',');

        return $formatted === '' ? '0' : $formatted;
    }
}
