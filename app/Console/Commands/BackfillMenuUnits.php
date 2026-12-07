<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isi/perbaiki `menu_ingredients.unit` agar selalu dapat dikonversi ke satuan
 * penyimpanan bahan.
 *
 * Pengganti data migration `2026_10_31_000002_backfill_menu_ingredient_units`
 * yang diarsipkan ke `database/migrations-archive/`. Hanya menyentuh baris yang
 * sudah ada; tidak membuat data seed. Idempoten dan mendukung `--dry-run`.
 */
class BackfillMenuUnits extends Command
{
    protected $signature = 'minepos:backfill-menu-units
        {--dry-run : Laporkan perubahan tanpa menulis ke database}';

    protected $description = 'Isi dan perbaiki satuan menu_ingredients dari satuan penyimpanan bahan';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! Schema::hasTable('menu_ingredients') || ! Schema::hasTable('ingredients')) {
            $this->warn('Tabel menu_ingredients/ingredients tidak ada; tidak ada yang dibackfill.');

            return self::SUCCESS;
        }

        $changed = 0;
        $skipped = 0;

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
                $skipped++;

                continue;
            }

            if ($recipe !== null && $this->sameUnitType($recipe, $storage)) {
                $skipped++;

                continue;
            }

            $changed++;

            if ($dryRun) {
                continue;
            }

            DB::table('menu_ingredients')
                ->where('id', $row->id)
                ->update(['unit' => $storage]);
        }

        $this->info(sprintf(
            'Menu ingredient units backfilled: %d, skipped: %d, dry-run: %s.',
            $changed,
            $skipped,
            $dryRun ? 'yes' : 'no',
        ));

        return self::SUCCESS;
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
}
