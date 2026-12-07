<?php

namespace App\Support\Datamining\Summary;

/**
 * Akses baris tabel payload yang defensif: hanya array baris yang dibaca dan
 * nilai non-numerik tidak dipaksa menjadi angka.
 */
final class TableValues
{
    /**
     * @param  array<string, mixed>  $tables
     * @return array<int, array<string, mixed>>
     */
    public static function rows(array $tables, string $key): array
    {
        $rows = $tables[$key] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    public static function intOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    public static function floatOrNull(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return is_finite((float) $value) ? (float) $value : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function hasField(array $rows, string $field): bool
    {
        foreach ($rows as $row) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function sumField(array $rows, string $field): ?float
    {
        if (! self::hasField($rows, $field)) {
            return null;
        }

        return array_reduce(
            $rows,
            fn (float $carry, array $row): float => $carry + (float) ($row[$field] ?? 0),
            0.0,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function averageField(array $rows, string $field): ?float
    {
        $values = [];

        foreach ($rows as $row) {
            if (array_key_exists($field, $row) && is_numeric($row[$field])) {
                $values[] = (float) $row[$field];
            }
        }

        return $values === [] ? null : array_sum($values) / count($values);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function topBy(array $rows, string $field): ?array
    {
        if (! self::hasField($rows, $field)) {
            return null;
        }

        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return $rows[0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function topByMany(array $rows, string $field, int $limit): array
    {
        if (! self::hasField($rows, $field)) {
            return [];
        }

        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return array_slice($rows, 0, $limit);
    }
}
