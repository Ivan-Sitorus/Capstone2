<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Validasi nama row-set/chart: snake_case, diawali huruf kecil, maksimal 64
 * karakter.
 */
final class MapName
{
    public static function assert(mixed $name, string $group): void
    {
        if (! is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
            throw new InvalidArgumentException(
                "Nama {$group} harus snake_case diawali huruf kecil.",
            );
        }
    }
}
