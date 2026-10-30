<?php

namespace App\Support;

/**
 * Pemformatan angka dan mata uang id-ID yang terpusat.
 *
 * Output rupiah kanonis adalah "Rp45.000": prefiks "Rp" tanpa spasi,
 * nol desimal, dan pemisah ribuan titik, cocok dengan resources/js formatRupiah().
 * Nominal negatif ditulis "-Rp45.000".
 */
final class Formatter
{
    /**
     * Format jumlah sebagai rupiah Indonesia, mis. 45000 => "Rp45.000".
     */
    public static function rupiah(int|float $amount): string
    {
        $absolute = number_format(abs($amount), 0, ',', '.');

        return ($amount < 0 ? '-' : '').'Rp'.$absolute;
    }

    /**
     * Format angka biasa memakai pengelompokan id-ID, mis. 45000 => "45.000".
     */
    public static function number(int|float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, ',', '.');
    }

    /**
     * Format rasio sebagai persentase id-ID, mis. 0.1234 => "12,34%".
     *
     * Berikan rasio mentah (0..1); nilainya dikalikan 100 di sini.
     */
    public static function percent(float $ratio, int $decimals = 2): string
    {
        return number_format($ratio * 100, $decimals, ',', '.').'%';
    }
}
