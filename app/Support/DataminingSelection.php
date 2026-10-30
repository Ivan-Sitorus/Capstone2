<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Pilihan menu/bahan baku dan horizon untuk satu run data mining.
 *
 * Aturan ini adalah cermin dari `datamining/selection.py` pada service Python
 * (T16): maksimal 10 item, horizon 1-7 hari, dan menu/bahan baku tidak boleh
 * dicampur. Validasi dilakukan di boundary Laravel supaya run yang tersimpan
 * selalu berisi pilihan yang sama dengan yang nanti dikirim ke Python.
 *
 * Side effects: none.
 */
final readonly class DataminingSelection
{
    public const MAX_ITEMS = 10;

    public const DEFAULT_HORIZON_DAYS = 2;

    public const MIN_HORIZON_DAYS = 1;

    public const MAX_HORIZON_DAYS = 7;

    /**
     * @param  list<int>  $menuIds
     * @param  list<int>  $ingredientIds
     */
    private function __construct(
        public array $menuIds,
        public array $ingredientIds,
        public int $horizonDays,
    ) {}

    public static function none(): self
    {
        return new self([], [], self::DEFAULT_HORIZON_DAYS);
    }

    /**
     * Normalisasi input form/API menjadi pilihan yang tervalidasi.
     *
     * Id boleh datang sebagai string dari komponen Livewire; nilainya
     * dikonversi ke integer sebelum disimpan agar payload Python dan cache key
     * selalu memakai tipe yang sama.
     */
    public static function fromInput(
        mixed $menuIds = null,
        mixed $ingredientIds = null,
        mixed $horizonDays = null,
    ): self {
        $menus = self::normalizeIds($menuIds, 'menu');
        $ingredients = self::normalizeIds($ingredientIds, 'bahan baku');

        if ($menus !== [] && $ingredients !== []) {
            throw new InvalidArgumentException('Pilih menu atau bahan baku, tidak keduanya.');
        }

        return new self($menus, $ingredients, self::normalizeHorizon($horizonDays));
    }

    /**
     * Nilai yang disimpan di `datamining_runs.parameters` dan dikirim ke /run.
     *
     * @return array{menu_ids: list<int>, ingredient_ids: list<int>, horizon_days: int}
     */
    public function toArray(): array
    {
        return [
            'menu_ids' => $this->menuIds,
            'ingredient_ids' => $this->ingredientIds,
            'horizon_days' => $this->horizonDays,
        ];
    }

    /**
     * Potongan cache key tambahan; urutan id diurutkan agar [3,1] dan [1,3]
     * memakai entri cache yang sama.
     *
     * @return list<string>
     */
    public function cacheSegments(): array
    {
        $segments = [];

        if ($this->menuIds !== []) {
            $segments[] = 'menus='.implode(',', $this->sortedIds($this->menuIds));
        }

        if ($this->ingredientIds !== []) {
            $segments[] = 'ingredients='.implode(',', $this->sortedIds($this->ingredientIds));
        }

        if ($this->horizonDays !== self::DEFAULT_HORIZON_DAYS) {
            $segments[] = 'days='.$this->horizonDays;
        }

        return $segments;
    }

    /**
     * @return list<int>
     */
    private static function normalizeIds(mixed $values, string $label): array
    {
        if ($values === null) {
            return [];
        }

        if (! is_array($values)) {
            throw new InvalidArgumentException("Pilihan {$label} tidak valid.");
        }

        $unique = [];

        foreach ($values as $raw) {
            if (is_bool($raw)) {
                throw new InvalidArgumentException(
                    "Pilihan {$label} hanya boleh berisi id bilangan bulat positif.",
                );
            }

            if (is_int($raw)) {
                $id = $raw;
            } elseif (is_string($raw) && ctype_digit($raw)) {
                $id = (int) $raw;
            } else {
                throw new InvalidArgumentException(
                    "Pilihan {$label} hanya boleh berisi id bilangan bulat positif.",
                );
            }

            if ($id <= 0) {
                throw new InvalidArgumentException(
                    "Pilihan {$label} hanya boleh berisi id bilangan bulat positif.",
                );
            }

            if (! in_array($id, $unique, true)) {
                $unique[] = $id;
            }
        }

        if (count($unique) > self::MAX_ITEMS) {
            throw new InvalidArgumentException(
                'Maksimal '.self::MAX_ITEMS.' item dapat dipilih sekaligus; permintaan ini berisi '
                .count($unique).' item.',
            );
        }

        return $unique;
    }

    private static function normalizeHorizon(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_HORIZON_DAYS;
        }

        if (is_bool($value)) {
            throw new InvalidArgumentException('Horizon harus berupa bilangan bulat 1-7 hari.');
        }

        if (is_int($value)) {
            $days = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $days = (int) $value;
        } else {
            throw new InvalidArgumentException('Horizon harus berupa bilangan bulat 1-7 hari.');
        }

        if ($days < self::MIN_HORIZON_DAYS || $days > self::MAX_HORIZON_DAYS) {
            throw new InvalidArgumentException(
                'Horizon harus antara '.self::MIN_HORIZON_DAYS.' dan '.self::MAX_HORIZON_DAYS.' hari.',
            );
        }

        return $days;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sortedIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
