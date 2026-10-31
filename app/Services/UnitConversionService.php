<?php

namespace App\Services;

use App\Enums\Unit;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Konversi antar satuan yang bertipe sama (mis. gram ke kilogram).
 *
 * Transaction: no.
 * Side effects: none (pure calculation).
 * Caller: unit-aware form/display code, tests.
 */
class UnitConversionService
{
    public function convert(float $amount, Unit $from, Unit $to): float
    {
        if ($from === $to) {
            return $amount;
        }

        if ($from->unitType() !== $to->unitType()) {
            throw new InvalidArgumentException("Cannot convert {$from->unitType()} to {$to->unitType()}");
        }

        return round($amount * $from->conversionFactor() / $to->conversionFactor(), 6);
    }

    public function getCompatibleUnits(Unit $unit): Collection
    {
        return collect(Unit::cases())
            ->filter(fn (Unit $u) => $u->unitType() === $unit->unitType())
            ->values();
    }

    /**
     * Konversi kuantitas resep ke satuan penyimpanan bahan.
     *
     * `menu_ingredients.quantity_used` dicatat dalam `menu_ingredients.unit`,
     * sedangkan stok batch disimpan dalam `ingredients.unit`. Nilai ini dipakai
     * bersama oleh ketersediaan menu, validasi pesanan, reservasi, dan
     * pemotongan stok agar tidak terjadi konversi ganda.
     *
     * Baris lama yang unitnya null (atau lintas tipe karena data rusak)
     * dikembalikan apa adanya: unit tersebut dianggap sudah sama dengan satuan
     * penyimpanan. Migrasi data memperbaiki baris seperti itu, sedangkan
     * fallback ini menjaga katalog tetap dapat dihitung saat data belum lengkap.
     */
    public function recipeQuantityToStorage(float $amount, ?Unit $recipeUnit, ?Unit $storageUnit): float
    {
        if ($recipeUnit === null || $storageUnit === null) {
            return $amount;
        }

        if ($recipeUnit->unitType() !== $storageUnit->unitType()) {
            return $amount;
        }

        return $this->convert($amount, $recipeUnit, $storageUnit);
    }
}
