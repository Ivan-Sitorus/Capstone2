<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Validator chart spec v2 dan pemecah default chart `all_items`.
 *
 * Chart `all_items` boleh membawa series mentah hingga 500 agar producer dapat
 * mengirim 44-subplot; normalizer memecahnya menjadi panel <=20 series sebelum
 * validasi akhir. Chart lain wajib <=20 series.
 */
final class ChartSpecValidator
{
    /**
     * @param  array<string, mixed>  $charts
     * @return array<string, array<string, mixed>>
     */
    public static function validate(array $charts): array
    {
        foreach ($charts as $name => $spec) {
            MapName::assert($name, 'charts');

            if (! is_array($spec) || $spec === [] || array_is_list($spec)) {
                throw new InvalidArgumentException("charts.{$name} harus berupa objek chart spec.");
            }

            $missing = array_values(array_diff(PayloadContract::CHART_KEYS, array_keys($spec)));

            if ($missing !== []) {
                throw new InvalidArgumentException(
                    "charts.{$name} wajib memiliki key: ".implode(', ', $missing).'.',
                );
            }

            $extra = array_values(array_diff(array_keys($spec), PayloadContract::CHART_KEYS));

            if ($extra !== []) {
                throw new InvalidArgumentException(
                    "charts.{$name} memiliki key di luar kontrak: ".implode(', ', $extra).'.',
                );
            }

            self::validateSpec($name, $spec, $name === 'all_items');
        }

        /** @var array<string, array<string, mixed>> $charts */
        return $charts;
    }

    /**
     * Default split chart all_items 44-subplot menjadi chart <=20 series.
     * Bila setelah split masih melebihi cap 256 KB/20 series, producer wajib
     * mengirim bounded summary/tabel; validator menolak payload berlebih.
     *
     * @param  array<string, array<string, mixed>>  $charts
     * @return array<string, array<string, mixed>>
     */
    public static function splitAllItems(array $charts): array
    {
        if (! array_key_exists('all_items', $charts)) {
            return $charts;
        }

        $spec = $charts['all_items'];
        $datasets = $spec['datasets'] ?? [];

        if (! is_array($datasets) || count($datasets) <= PayloadContract::MAX_SERIES_PER_CHART) {
            return $charts;
        }

        unset($charts['all_items']);

        $split = [];

        foreach (array_chunk($datasets, PayloadContract::MAX_SERIES_PER_CHART) as $index => $chunk) {
            $name = 'all_items_'.($index + 1);

            if (array_key_exists($name, $charts) || array_key_exists($name, $split)) {
                throw new InvalidArgumentException(
                    "Chart split {$name} bertabrakan dengan chart lain.",
                );
            }

            $split[$name] = [
                'type' => $spec['type'],
                'labels' => $spec['labels'],
                'datasets' => array_values($chunk),
                'options' => $spec['options'],
            ];
        }

        return array_merge($charts, $split);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public static function validateSpec(string $name, array $spec, bool $allowOverflow): void
    {
        $type = $spec['type'] ?? null;

        if (! is_string($type) || ! in_array($type, PayloadContract::CHART_TYPES, true)) {
            throw new InvalidArgumentException(
                "charts.{$name}.type tidak didukung; gunakan: ".implode(', ', PayloadContract::CHART_TYPES).'.',
            );
        }

        $labels = $spec['labels'] ?? null;

        if (! is_array($labels) || ! array_is_list($labels)) {
            throw new InvalidArgumentException("charts.{$name}.labels harus berupa daftar.");
        }

        if (count($labels) > PayloadContract::MAX_POINTS_PER_SERIES) {
            throw new InvalidArgumentException(
                "charts.{$name}.labels maksimal ".PayloadContract::MAX_POINTS_PER_SERIES.' titik.',
            );
        }

        foreach ($labels as $index => $label) {
            if (! is_string($label) && ! is_int($label) && ! is_float($label)) {
                throw new InvalidArgumentException(
                    "charts.{$name}.labels[{$index}] harus string atau angka.",
                );
            }

            if (is_float($label) && ! is_finite($label)) {
                throw new InvalidArgumentException(
                    "charts.{$name}.labels[{$index}] bukan angka finite.",
                );
            }

            if (is_string($label) && mb_strlen($label) > PayloadContract::MAX_LABEL_LENGTH) {
                throw new InvalidArgumentException(
                    "charts.{$name}.labels[{$index}] terlalu panjang.",
                );
            }
        }

        $datasets = $spec['datasets'] ?? null;

        if (! is_array($datasets) || ! array_is_list($datasets)) {
            throw new InvalidArgumentException("charts.{$name}.datasets harus berupa daftar.");
        }

        $seriesLimit = $allowOverflow
            ? PayloadContract::MAX_RAW_SERIES
            : PayloadContract::MAX_SERIES_PER_CHART;

        if (count($datasets) > $seriesLimit) {
            throw new InvalidArgumentException(
                "charts.{$name} maksimal ".PayloadContract::MAX_SERIES_PER_CHART.' series per chart.',
            );
        }

        foreach ($datasets as $index => $dataset) {
            self::validateDataset($name, $index, $dataset, count($labels));
        }

        $options = $spec['options'] ?? null;

        if (! is_array($options) || ($options !== [] && array_is_list($options))) {
            throw new InvalidArgumentException("charts.{$name}.options harus berupa objek JSON.");
        }
    }

    private static function validateDataset(string $name, int $index, mixed $dataset, int $labelCount): void
    {
        if (! is_array($dataset) || $dataset === [] || array_is_list($dataset)) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}] harus berupa objek dataset.",
            );
        }

        $missing = array_values(array_diff(['label', 'data'], array_keys($dataset)));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}] wajib memiliki key: ".implode(', ', $missing).'.',
            );
        }

        $extra = array_values(array_diff(array_keys($dataset), PayloadContract::DATASET_KEYS));

        if ($extra !== []) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}] memiliki key di luar kontrak: ".implode(', ', $extra).'.',
            );
        }

        if (! is_string($dataset['label']) || $dataset['label'] === '') {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}].label harus string tidak kosong.",
            );
        }

        if (mb_strlen($dataset['label']) > PayloadContract::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}].label terlalu panjang.",
            );
        }

        foreach (['unit', 'series_key'] as $metaKey) {
            if (! array_key_exists($metaKey, $dataset) || $dataset[$metaKey] === null) {
                continue;
            }

            if (! is_string($dataset[$metaKey])
                || mb_strlen($dataset[$metaKey]) > PayloadContract::MAX_DATASET_META_LENGTH) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].{$metaKey} harus string maksimal "
                    .PayloadContract::MAX_DATASET_META_LENGTH.' karakter.',
                );
            }
        }

        $data = $dataset['data'];

        if (! is_array($data) || ! array_is_list($data)) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}].data harus berupa daftar angka.",
            );
        }

        if (count($data) > PayloadContract::MAX_POINTS_PER_SERIES) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}].data maksimal "
                .PayloadContract::MAX_POINTS_PER_SERIES.' titik.',
            );
        }

        if (count($data) !== $labelCount) {
            throw new InvalidArgumentException(
                "charts.{$name}.datasets[{$index}].data harus sepanjang labels.",
            );
        }

        foreach ($data as $pointIndex => $point) {
            if ($point === null) {
                continue;
            }

            if ((! is_int($point) && ! is_float($point))
                || (is_float($point) && ! is_finite($point))) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].data[{$pointIndex}] harus angka atau null.",
                );
            }
        }
    }
}
