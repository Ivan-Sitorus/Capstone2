<?php

namespace App\Support;

/**
 * Generator kode pendek base62 untuk URL meja.
 *
 * Panjang 8 karakter memberi ruang 62^8 (~218 triliun) kombinasi, cukup
 * untuk menghindari tabrakan tanpa perlu menyimpan id numerik di URL.
 */
final class ShortCode
{
    public const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public const LENGTH = 8;

    public static function generate(int $length = self::LENGTH): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
}
