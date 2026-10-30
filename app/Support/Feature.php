<?php

namespace App\Support;

/**
 * Pembaca feature flag dari config/features.php.
 *
 * Pemakaian:
 *   if (Feature::enabled('customer_web')) {
 *       // daftarkan route web pelanggan
 *   }
 *
 *   abort_unless(Feature::enabled('qris_proof'), 404);
 *
 * Flag yang tidak dikenal mengembalikan false (fail closed) supaya typo nama
 * tidak membuka fitur yang seharusnya dimatikan. Jangan membaca env()
 * langsung di call site agar nilai konsisten setelah `php artisan config:cache`.
 */
final class Feature
{
    public static function enabled(string $flag, bool $default = false): bool
    {
        return self::toBool(config("features.{$flag}", $default), $default);
    }

    /**
     * Seluruh flag sebagai map nama => bool, berguna untuk halaman status.
     *
     * @return array<string, bool>
     */
    public static function all(): array
    {
        $flags = config('features', []);

        if (! is_array($flags)) {
            return [];
        }

        $result = [];

        foreach ($flags as $name => $value) {
            $result[(string) $name] = self::toBool($value, false);
        }

        return $result;
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $parsed ?? $default;
        }

        if (is_int($value) || is_float($value)) {
            return $value !== 0 && $value !== 0.0;
        }

        return $default;
    }
}
