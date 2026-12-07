<?php

namespace App\Support\Datamining;

use App\Models\DataminingRun;

/**
 * Pembaca chart spec kanonis payload v2.
 *
 * Accessor ini hanya membaca `charts` dari payload kanonis; tidak ada fallback
 * ke key top-level v1. Panel hasil split `all_items_1..N` dapat dicari dengan
 * prefix yang sama.
 */
final class ChartSpecAccessor
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function charts(?DataminingRun $run): array
    {
        return PayloadCache::canonical($run)['charts'] ?? [];
    }

    /**
     * Ambil chart spec pertama yang ada dari daftar nama kanonis.
     *
     * @param  array<string, mixed>  $charts
     * @return array<string, mixed>|null
     */
    public static function find(array $charts, string ...$names): ?array
    {
        foreach ($names as $name) {
            $spec = $charts[$name] ?? null;

            if (is_array($spec) && $spec !== []) {
                return $spec;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function forRun(?DataminingRun $run, string ...$names): ?array
    {
        return self::find(self::charts($run), ...$names);
    }

    /**
     * Panel hasil split default `all_items_1..N` (atau chart `all_items` tunggal).
     *
     * @param  array<string, mixed>  $charts
     * @return array<string, array<string, mixed>>
     */
    public static function panels(array $charts, string $prefix): array
    {
        $panels = [];

        foreach ($charts as $name => $spec) {
            if (! is_string($name) || ! is_array($spec) || $spec === []) {
                continue;
            }

            if ($name !== $prefix && ! str_starts_with($name, $prefix.'_')) {
                continue;
            }

            $panels[$name] = $spec;
        }

        return $panels;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function runPanels(?DataminingRun $run, string $prefix): array
    {
        return self::panels(self::charts($run), $prefix);
    }
}
