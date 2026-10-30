<?php

namespace App\Support;

/**
 * Format `datamining_runs.parameters` untuk ditampilkan di panel admin.
 *
 * Pilihan dan horizon disimpan saat run dibuat (T17) supaya riwayat run bisa
 * menjelaskan data apa yang dianalisis tanpa menebak dari payload.
 *
 * Side effects: none.
 */
final class DataminingParameters
{
    /**
     * Ringkasan pilihan item: "3 menu", "2 bahan baku", atau "Semua".
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function selectionLabel(array $parameters): string
    {
        $menus = count((array) ($parameters['menu_ids'] ?? []));
        $ingredients = count((array) ($parameters['ingredient_ids'] ?? []));

        if ($menus > 0) {
            return Formatter::number($menus).' menu';
        }

        if ($ingredients > 0) {
            return Formatter::number($ingredients).' bahan baku';
        }

        return 'Semua';
    }

    /**
     * Horizon forecast dalam hari. Run lama tanpa horizon memakai default
     * kontrak T16 (2 hari); nilai di luar 1-7 juga jatuh ke default.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function horizonLabel(array $parameters): string
    {
        $horizon = $parameters['horizon_days'] ?? null;
        $days = is_numeric($horizon)
            ? (int) $horizon
            : DataminingSelection::DEFAULT_HORIZON_DAYS;

        if ($days < DataminingSelection::MIN_HORIZON_DAYS || $days > DataminingSelection::MAX_HORIZON_DAYS) {
            $days = DataminingSelection::DEFAULT_HORIZON_DAYS;
        }

        return $days.' hari';
    }
}
