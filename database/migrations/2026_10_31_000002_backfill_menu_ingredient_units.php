<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rapikan satuan resep agar selalu dapat dikonversi ke satuan penyimpanan bahan.
 *
 * Sebelum perbaikan ini, `menu_ingredients.unit` diabaikan saat pemotongan stok
 * dan sebagian baris lama kosong. Migrasi ini:
 *  - mengisi unit yang NULL dari `ingredients.unit` (perilaku lama menganggap
 *    quantity_used sudah dalam satuan penyimpanan),
 *  - memperbaiki HANYA unit lintas tipe yang tidak valid (mis. ml pada bahan
 *    sachet) menjadi satuan penyimpanan bahan,
 *  - membiarkan override yang masih satu tipe (mis. gram pada bahan kg) apa
 *    adanya karena quantity_used memang dalam satuan resep tersebut,
 *  - tidak mengubah quantity_used sehingga perilaku efektif baris lama tetap
 *    sama sampai konversi baru dipakai.
 *
 * Idempoten: baris yang sudah benar tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('menu_ingredients')
            ->join('ingredients', 'ingredients.id', '=', 'menu_ingredients.ingredient_id')
            ->orderBy('menu_ingredients.id')
            ->select([
                'menu_ingredients.id as id',
                'menu_ingredients.unit as recipe_unit',
                'ingredients.unit as ingredient_unit',
            ])
            ->cursor();

        foreach ($rows as $row) {
            $storage = $this->normalizeUnit($row->ingredient_unit);
            $recipe = $this->normalizeUnit($row->recipe_unit);

            if ($storage === null) {
                continue;
            }

            if ($recipe !== null && $this->sameUnitType($recipe, $storage)) {
                continue;
            }

            DB::table('menu_ingredients')
                ->where('id', $row->id)
                ->update(['unit' => $storage]);
        }
    }

    public function down(): void
    {
        // Perbaikan data (mengisi unit kosong & membetulkan unit lintas tipe)
        // tidak dapat dikembalikan tanpa kehilangan informasi asli.
    }

    private function normalizeUnit(mixed $unit): ?string
    {
        if (! is_string($unit)) {
            return null;
        }

        $unit = trim($unit);

        return $unit === '' ? null : $unit;
    }

    private function sameUnitType(string $left, string $right): bool
    {
        $leftType = $this->unitType($left);
        $rightType = $this->unitType($right);

        return $leftType !== null && $leftType === $rightType;
    }

    private function unitType(string $unit): ?string
    {
        return match ($unit) {
            'gram', 'kg' => 'weight',
            'ml', 'liter' => 'volume',
            'pcs', 'buah', 'sachet' => 'count',
            default => null,
        };
    }
};
