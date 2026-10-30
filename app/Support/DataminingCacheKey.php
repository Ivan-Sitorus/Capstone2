<?php

namespace App\Support;

/**
 * Cache key data mining dengan format yang sama dengan `datamining/cache_key.py`
 * (T16).
 *
 * Laravel memakai key ini untuk lookup sebelum memanggil Python, dan Python
 * mengembalikan key yang sama lewat `X-Datamining-Cache-Key`. Kedua sisi harus
 * menghasilkan string identik supaya payload lama tidak pernah dipakai untuk
 * pilihan/horizon yang berbeda.
 *
 * Side effects: none.
 */
final readonly class DataminingCacheKey
{
    public function __construct(
        public string $type,
        public ?string $dateFrom,
        public ?string $dateTo,
        public DataminingSelection $selection,
        public string $fingerprint,
        public string $codeVersion,
    ) {}

    public function toString(): string
    {
        $parts = [
            'datamining',
            self::segment($this->type),
            self::segment($this->dateFrom),
            self::segment($this->dateTo),
        ];

        foreach ($this->selection->cacheSegments() as $segment) {
            $parts[] = $segment;
        }

        $codeVersion = self::segment($this->codeVersion);

        $parts[] = self::segment($this->fingerprint);
        $parts[] = $codeVersion === '-' ? '3a' : $codeVersion;

        return implode(':', $parts);
    }

    private static function segment(?string $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? '-' : $trimmed;
    }
}
