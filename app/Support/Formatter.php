<?php

namespace App\Support;

/**
 * Pemformatan angka dan mata uang id-ID yang terpusat.
 *
 * Output rupiah kanonis adalah "Rp 45.000": prefiks "Rp " (dengan spasi),
 * nol desimal, dan pemisah ribuan titik, cocok dengan output UI admin yang ada
 * dan resources/js formatRupiah().
 */
final class Formatter
{
    /**
     * Format jumlah sebagai rupiah Indonesia, mis. 45000 => "Rp 45.000".
     */
    public static function rupiah(int|float $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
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
