<?php

namespace App\Support;

use App\Models\DataminingRun;
use InvalidArgumentException;
use JsonException;

/**
 * Kontrak payload data mining v2 (data-only, current only).
 *
 * Payload kanonis:
 * - payload_schema_version: integer 2, satu-satunya versi yang didukung;
 * - summary: enam key skalar kanonis + horizon_days (integer untuk prediction,
 *   null untuk tipe lain);
 * - tables: row-set bernama yang dibatasi;
 * - charts: chart spec JSON-safe (type/labels/datasets/options);
 * - warnings: daftar string.
 *
 * Tidak ada fallback ke bentuk v1. Payload yang tidak sesuai kontrak dianggap
 * tidak dapat dibaca. Tidak ada path/gambar/base64 di payload; grafik adalah
 * data yang dirender widget, bukan file.
 */
final class DataminingPayload
{
    public const SCHEMA_VERSION = 2;

    /** summary + tables + charts harus < 256 KB. */
    public const MAX_CANONICAL_BYTES = 256 * 1024;

    /** Satu baris payload (JSON tersimpan) harus < 1 MiB. */
    public const MAX_PAYLOAD_BYTES = 1024 * 1024;

    public const MAX_POINTS_PER_SERIES = 365;

    public const MAX_SERIES_PER_CHART = 20;

    public const MAX_ROWS_PER_TABLE = 500;

    public const MAX_RULES = 100;

    /** @var list<string> */
    public const SUMMARY_KEYS = [
        'total_menu',
        'total_ingredients',
        'best_k',
        'silhouette_score',
        'total_rules',
        'total_transactions',
    ];

    public const HORIZON_KEY = 'horizon_days';

    /** @var list<string> */
    private const TOP_LEVEL_KEYS = [
        'payload_schema_version',
        'summary',
        'tables',
        'charts',
        'warnings',
    ];

    /** @var array<string, string> */
    private const TYPE_ALIASES = [
        'prediction-menu' => 'prediction',
        'clustering-menu' => 'clustering',
    ];

    /**
     * Key yang wajib non-null untuk tiap tipe run.
     *
     * @var array<string, list<string>>
     */
    private const SUMMARY_MATRIX = [
        'association' => ['total_menu', 'total_ingredients', 'total_rules', 'total_transactions'],
        'clustering' => ['total_menu', 'best_k', 'silhouette_score', 'total_transactions'],
        'clustering-bahan-baku' => ['total_ingredients', 'best_k', 'silhouette_score', 'total_transactions'],
        'prediction' => ['total_menu', 'total_transactions'],
        'prediction-bahan-baku' => ['total_ingredients', 'total_transactions'],
    ];

    /** @var list<string> */
    private const CHART_TYPES = [
        'line',
        'bar',
        'area',
        'pie',
        'doughnut',
        'radar',
        'polarArea',
        'scatter',
        'bubble',
    ];

    /** @var list<string> */
    private const CHART_KEYS = ['type', 'labels', 'datasets', 'options'];

    /** @var list<string> */
    private const DATASET_KEYS = ['label', 'data', 'unit', 'series_key'];

    /** @var list<string> */
    private const FORBIDDEN_KEY_SEGMENTS = [
        'path',
        'paths',
        'file',
        'files',
        'filename',
        'filenames',
        'filepath',
        'image',
        'images',
        'img',
        'base64',
        'png',
        'svg',
        'bytes',
        'width',
        'height',
        'mime',
        'blob',
        'disk',
        'storage',
        'callback',
        'callbacks',
        'formatter',
        'rawjs',
        'javascript',
    ];

    private const MAX_DEPTH = 32;

    private const MAX_WARNINGS = 100;

    private const MAX_RAW_SERIES = 500;

    private const MAX_LABEL_LENGTH = 255;

    private const MAX_DATASET_META_LENGTH = 64;

    /** @var array<int, DataminingRun|null> */
    private static array $runs = [];

    /** @var array<int, array<string, mixed>|null> */
    private static array $canonical = [];

    private static bool $flushRegistered = false;

    /**
     * Model run per request. Filament merender beberapa widget untuk satu run;
     * memo ini menjaga satu instance model (dan satu payload) per id.
     */
    public static function run(?int $runId): ?DataminingRun
    {
        if ($runId === null) {
            return null;
        }

        if (! array_key_exists($runId, self::$runs)) {
            self::$runs[$runId] = DataminingRun::find($runId);
            self::registerFlush();
        }

        return self::$runs[$runId];
    }

    /**
     * Payload kanonis v2 yang sudah divalidasi/dinormalisasi.
     *
     * Payload v1/legacy menghasilkan array kosong; tidak ada fallback.
     *
     * @return array<string, mixed>
     */
    public static function payload(?int $runId): array
    {
        return self::canonical(self::run($runId)) ?? [];
    }

    /**
     * Parse dan validasi payload v2 untuk tipe run tertentu.
     *
     * @return array<string, mixed>|null Null bila payload bukan v2 yang valid.
     */
    public static function parse(mixed $payload, ?string $type = null): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        try {
            return self::normalize($payload, $type);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function isValid(mixed $payload, ?string $type = null): bool
    {
        return self::parse($payload, $type) !== null;
    }

    /**
     * Validasi payload v2 lalu kembalikan bentuk kanonis (termasuk split
     * default chart all_items 44-subplot menjadi chart <=20 series).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(array $payload, ?string $type = null): array
    {
        self::assertJsonSafe($payload, 'payload');

        if ($payload === [] || array_is_list($payload)) {
            throw new InvalidArgumentException('Payload data mining harus berupa objek JSON.');
        }

        $missing = array_values(array_diff(self::TOP_LEVEL_KEYS, array_keys($payload)));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Payload data mining v2 wajib memiliki key: '.implode(', ', $missing).'.',
            );
        }

        $extra = array_values(array_diff(array_keys($payload), self::TOP_LEVEL_KEYS));

        if ($extra !== []) {
            throw new InvalidArgumentException(
                'Key top-level payload di luar kontrak v2: '.implode(', ', $extra).'.',
            );
        }

        if (($payload['payload_schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException(
                'payload_schema_version harus integer '.self::SCHEMA_VERSION.'.',
            );
        }

        $summary = $payload['summary'];
        $tables = $payload['tables'];
        $charts = $payload['charts'];
        $warnings = $payload['warnings'];

        if (! is_array($summary) || array_is_list($summary)) {
            throw new InvalidArgumentException('summary harus berupa objek.');
        }

        self::validateSummary($summary, $type);

        if (! is_array($tables) || ($tables !== [] && array_is_list($tables))) {
            throw new InvalidArgumentException('tables harus berupa objek row-set bernama.');
        }

        self::validateTables($tables);

        if (! is_array($charts) || ($charts !== [] && array_is_list($charts))) {
            throw new InvalidArgumentException('charts harus berupa objek chart spec bernama.');
        }

        $charts = self::validateCharts($charts);
        $charts = self::splitAllItemsCharts($charts);

        foreach ($charts as $name => $spec) {
            self::validateChartSpec($name, $spec, false);
        }

        if (! is_array($warnings) || ! array_is_list($warnings)) {
            throw new InvalidArgumentException('warnings harus berupa daftar string.');
        }

        if (count($warnings) > self::MAX_WARNINGS) {
            throw new InvalidArgumentException(
                'warnings maksimal '.self::MAX_WARNINGS.' item.',
            );
        }

        foreach ($warnings as $index => $warning) {
            if (! is_string($warning)) {
                throw new InvalidArgumentException("warnings[{$index}] harus string.");
            }
        }

        $orderedSummary = self::orderedSummary($summary);

        $canonicalSections = self::encode([
            'summary' => $orderedSummary,
            'tables' => $tables,
            'charts' => $charts,
        ]);

        if (strlen($canonicalSections) >= self::MAX_CANONICAL_BYTES) {
            throw new InvalidArgumentException(
                'summary + tables + charts harus < 256 KB ('.strlen($canonicalSections).' byte); '
                .'gunakan bounded summary/tabel atau split chart.',
            );
        }

        $normalized = [
            'payload_schema_version' => self::SCHEMA_VERSION,
            'summary' => $orderedSummary,
            'tables' => $tables,
            'charts' => $charts,
            'warnings' => array_values($warnings),
        ];

        if (strlen(self::encode($normalized)) >= self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Satu payload data mining harus < 1 MiB.');
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function canonical(?DataminingRun $run): ?array
    {
        if (! $run instanceof DataminingRun) {
            return null;
        }

        $key = $run->getKey();

        if ($key !== null && array_key_exists($key, self::$canonical)) {
            return self::$canonical[$key];
        }

        $payload = $run->payload;
        $canonical = is_array($payload) ? self::parse($payload, $run->type) : null;

        if ($key !== null) {
            self::$canonical[$key] = $canonical;
        }

        return $canonical;
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(?DataminingRun $run): array
    {
        return self::canonical($run)['summary'] ?? [];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function tables(?DataminingRun $run): array
    {
        return self::canonical($run)['tables'] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function charts(?DataminingRun $run): array
    {
        return self::canonical($run)['charts'] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function warnings(?DataminingRun $run): array
    {
        return self::canonical($run)['warnings'] ?? [];
    }

    public static function canonicalBytes(array $payload): int
    {
        return strlen(self::encode([
            'summary' => $payload['summary'] ?? [],
            'tables' => $payload['tables'] ?? [],
            'charts' => $payload['charts'] ?? [],
        ]));
    }

    public static function payloadBytes(array $payload): int
    {
        return strlen(self::encode($payload));
    }

    public static function flush(): void
    {
        self::$runs = [];
        self::$canonical = [];
        self::$flushRegistered = false;
        DataminingSummary::flush();
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private static function validateSummary(array $summary, ?string $type): void
    {
        $missing = array_values(array_diff(self::SUMMARY_KEYS, array_keys($summary)));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'summary v2 wajib memiliki key: '.implode(', ', $missing).'.',
            );
        }

        $allowed = [...self::SUMMARY_KEYS, self::HORIZON_KEY];
        $extra = array_values(array_diff(array_keys($summary), $allowed));

        if ($extra !== []) {
            throw new InvalidArgumentException(
                'summary memiliki key di luar kontrak v2: '.implode(', ', $extra).'.',
            );
        }

        foreach (['total_menu', 'total_ingredients', 'best_k', 'total_rules', 'total_transactions'] as $key) {
            $value = $summary[$key];

            if ($value === null) {
                continue;
            }

            if (! is_int($value) || $value < 0) {
                throw new InvalidArgumentException("summary.{$key} harus integer >= 0 atau null.");
            }
        }

        if ($summary['best_k'] !== null && $summary['best_k'] < 1) {
            throw new InvalidArgumentException('summary.best_k harus integer >= 1 atau null.');
        }

        if ($summary['total_rules'] !== null && $summary['total_rules'] > self::MAX_RULES) {
            throw new InvalidArgumentException(
                'summary.total_rules maksimal '.self::MAX_RULES.'.',
            );
        }

        $silhouette = $summary['silhouette_score'];

        if ($silhouette !== null) {
            if ((! is_int($silhouette) && ! is_float($silhouette)) || ! is_finite((float) $silhouette)) {
                throw new InvalidArgumentException('summary.silhouette_score harus angka atau null.');
            }

            if ($silhouette < -1 || $silhouette > 1) {
                throw new InvalidArgumentException('summary.silhouette_score harus di antara -1 dan 1.');
            }
        }

        $horizon = $summary[self::HORIZON_KEY] ?? null;

        if ($horizon !== null && (! is_int($horizon) || $horizon < 1)) {
            throw new InvalidArgumentException('summary.horizon_days harus integer >= 1 atau null.');
        }

        $normalizedType = self::normalizeType($type);

        if ($normalizedType === null) {
            return;
        }

        $applicable = self::SUMMARY_MATRIX[$normalizedType];

        foreach ($applicable as $key) {
            if ($summary[$key] === null) {
                throw new InvalidArgumentException(
                    "summary.{$key} wajib diisi untuk run tipe {$normalizedType}.",
                );
            }
        }

        foreach (self::SUMMARY_KEYS as $key) {
            if (! in_array($key, $applicable, true) && $summary[$key] !== null) {
                throw new InvalidArgumentException(
                    "summary.{$key} harus null untuk run tipe {$normalizedType}.",
                );
            }
        }

        $isPrediction = in_array($normalizedType, ['prediction', 'prediction-bahan-baku'], true);

        if ($isPrediction && $horizon === null) {
            throw new InvalidArgumentException(
                "summary.horizon_days wajib integer untuk run tipe {$normalizedType}.",
            );
        }

        if (! $isPrediction && $horizon !== null) {
            throw new InvalidArgumentException(
                "summary.horizon_days harus null untuk run tipe {$normalizedType}.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $tables
     */
    private static function validateTables(array $tables): void
    {
        foreach ($tables as $name => $rows) {
            self::assertMapName($name, 'tables');

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new InvalidArgumentException("tables.{$name} harus berupa daftar baris.");
            }

            $limit = $name === 'rules' ? self::MAX_RULES : self::MAX_ROWS_PER_TABLE;

            if (count($rows) > $limit) {
                throw new InvalidArgumentException(
                    "tables.{$name} maksimal {$limit} baris.",
                );
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row) || $row === [] || array_is_list($row)) {
                    throw new InvalidArgumentException(
                        "tables.{$name}[{$index}] harus objek baris dengan kolom bernama.",
                    );
                }

                foreach ($row as $column => $value) {
                    if (! is_string($column) || $column === '') {
                        throw new InvalidArgumentException(
                            "tables.{$name}[{$index}] memiliki kolom tanpa nama.",
                        );
                    }

                    if (! is_scalar($value) && $value !== null) {
                        throw new InvalidArgumentException(
                            "tables.{$name}[{$index}].{$column} harus skalar atau null.",
                        );
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $charts
     * @return array<string, array<string, mixed>>
     */
    private static function validateCharts(array $charts): array
    {
        foreach ($charts as $name => $spec) {
            self::assertMapName($name, 'charts');

            if (! is_array($spec) || $spec === [] || array_is_list($spec)) {
                throw new InvalidArgumentException("charts.{$name} harus berupa objek chart spec.");
            }

            $missing = array_values(array_diff(self::CHART_KEYS, array_keys($spec)));

            if ($missing !== []) {
                throw new InvalidArgumentException(
                    "charts.{$name} wajib memiliki key: ".implode(', ', $missing).'.',
                );
            }

            $extra = array_values(array_diff(array_keys($spec), self::CHART_KEYS));

            if ($extra !== []) {
                throw new InvalidArgumentException(
                    "charts.{$name} memiliki key di luar kontrak: ".implode(', ', $extra).'.',
                );
            }

            self::validateChartSpec($name, $spec, $name === 'all_items');
        }

        /** @var array<string, array<string, mixed>> $charts */
        return $charts;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private static function validateChartSpec(string $name, array $spec, bool $allowOverflow): void
    {
        $type = $spec['type'] ?? null;

        if (! is_string($type) || ! in_array($type, self::CHART_TYPES, true)) {
            throw new InvalidArgumentException(
                "charts.{$name}.type tidak didukung; gunakan: ".implode(', ', self::CHART_TYPES).'.',
            );
        }

        $labels = $spec['labels'] ?? null;

        if (! is_array($labels) || ! array_is_list($labels)) {
            throw new InvalidArgumentException("charts.{$name}.labels harus berupa daftar.");
        }

        if (count($labels) > self::MAX_POINTS_PER_SERIES) {
            throw new InvalidArgumentException(
                "charts.{$name}.labels maksimal ".self::MAX_POINTS_PER_SERIES.' titik.',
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

            if (is_string($label) && mb_strlen($label) > self::MAX_LABEL_LENGTH) {
                throw new InvalidArgumentException(
                    "charts.{$name}.labels[{$index}] terlalu panjang.",
                );
            }
        }

        $datasets = $spec['datasets'] ?? null;

        if (! is_array($datasets) || ! array_is_list($datasets)) {
            throw new InvalidArgumentException("charts.{$name}.datasets harus berupa daftar.");
        }

        $seriesLimit = $allowOverflow ? self::MAX_RAW_SERIES : self::MAX_SERIES_PER_CHART;

        if (count($datasets) > $seriesLimit) {
            throw new InvalidArgumentException(
                "charts.{$name} maksimal ".self::MAX_SERIES_PER_CHART.' series per chart.',
            );
        }

        foreach ($datasets as $index => $dataset) {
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

            $extra = array_values(array_diff(array_keys($dataset), self::DATASET_KEYS));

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

            if (mb_strlen($dataset['label']) > self::MAX_LABEL_LENGTH) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].label terlalu panjang.",
                );
            }

            foreach (['unit', 'series_key'] as $metaKey) {
                if (! array_key_exists($metaKey, $dataset) || $dataset[$metaKey] === null) {
                    continue;
                }

                if (! is_string($dataset[$metaKey]) || mb_strlen($dataset[$metaKey]) > self::MAX_DATASET_META_LENGTH) {
                    throw new InvalidArgumentException(
                        "charts.{$name}.datasets[{$index}].{$metaKey} harus string maksimal "
                        .self::MAX_DATASET_META_LENGTH.' karakter.',
                    );
                }
            }

            $data = $dataset['data'];

            if (! is_array($data) || ! array_is_list($data)) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].data harus berupa daftar angka.",
                );
            }

            if (count($data) > self::MAX_POINTS_PER_SERIES) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].data maksimal "
                    .self::MAX_POINTS_PER_SERIES.' titik.',
                );
            }

            if (count($data) !== count($labels)) {
                throw new InvalidArgumentException(
                    "charts.{$name}.datasets[{$index}].data harus sepanjang labels.",
                );
            }

            foreach ($data as $pointIndex => $point) {
                if ($point === null) {
                    continue;
                }

                if ((! is_int($point) && ! is_float($point)) || (is_float($point) && ! is_finite($point))) {
                    throw new InvalidArgumentException(
                        "charts.{$name}.datasets[{$index}].data[{$pointIndex}] harus angka atau null.",
                    );
                }
            }
        }

        $options = $spec['options'] ?? null;

        if (! is_array($options) || ($options !== [] && array_is_list($options))) {
            throw new InvalidArgumentException("charts.{$name}.options harus berupa objek JSON.");
        }
    }

    /**
     * Default split chart all_items 44-subplot menjadi chart <=20 series.
     * Bila setelah split masih melebihi cap 256 KB/20 series, producer wajib
     * mengirim bounded summary/tabel; validator menolak payload berlebih.
     *
     * @param  array<string, array<string, mixed>>  $charts
     * @return array<string, array<string, mixed>>
     */
    private static function splitAllItemsCharts(array $charts): array
    {
        if (! array_key_exists('all_items', $charts)) {
            return $charts;
        }

        $spec = $charts['all_items'];
        $datasets = $spec['datasets'] ?? [];

        if (! is_array($datasets) || count($datasets) <= self::MAX_SERIES_PER_CHART) {
            return $charts;
        }

        unset($charts['all_items']);

        $split = [];

        foreach (array_chunk($datasets, self::MAX_SERIES_PER_CHART) as $index => $chunk) {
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
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private static function orderedSummary(array $summary): array
    {
        $ordered = [];

        foreach (self::SUMMARY_KEYS as $key) {
            $ordered[$key] = $summary[$key];
        }

        $ordered[self::HORIZON_KEY] = $summary[self::HORIZON_KEY] ?? null;

        return $ordered;
    }

    private static function normalizeType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $type = self::TYPE_ALIASES[$type] ?? $type;

        if (! array_key_exists($type, self::SUMMARY_MATRIX)) {
            throw new InvalidArgumentException("Tipe run data mining tidak dikenal: {$type}.");
        }

        return $type;
    }

    private static function assertMapName(mixed $name, string $group): void
    {
        if (! is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
            throw new InvalidArgumentException(
                "Nama {$group} harus snake_case diawali huruf kecil.",
            );
        }
    }

    private static function assertJsonSafe(mixed $value, string $path, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException("Payload terlalu dalam pada {$path}.");
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException("Nilai {$path} bukan angka finite.");
            }

            return;
        }

        if (is_string($value)) {
            self::assertStringSafe($value, $path);

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    self::assertKeySafe($key, $path);
                }

                self::assertJsonSafe($item, $path.'.'.$key, $depth + 1);
            }

            return;
        }

        throw new InvalidArgumentException(
            "Nilai {$path} bukan JSON-safe (".get_debug_type($value).'). '
            .'Payload tidak boleh memuat object, closure, atau RawJs.',
        );
    }

    private static function assertKeySafe(string $key, string $path): void
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));
        $segments = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($segments as $segment) {
            if (in_array($segment, self::FORBIDDEN_KEY_SEGMENTS, true)) {
                throw new InvalidArgumentException(
                    "Key {$path}.{$key} tidak diizinkan; payload data mining v2 data-only.",
                );
            }
        }

        foreach (['image', 'base64', 'png', 'svg'] as $needle) {
            if (str_starts_with($normalized, $needle) || str_ends_with($normalized, $needle)) {
                throw new InvalidArgumentException(
                    "Key {$path}.{$key} tidak diizinkan; payload data mining v2 data-only.",
                );
            }
        }
    }

    private static function assertStringSafe(string $value, string $path): void
    {
        $lower = strtolower($value);

        if (str_starts_with($lower, 'data:image/') || stripos($value, '<svg') !== false) {
            throw new InvalidArgumentException(
                "Nilai {$path} memuat gambar/base64; payload data mining v2 data-only.",
            );
        }

        if (str_starts_with($value, 'iVBORw0KGgo') || str_starts_with($value, 'PHN2Zy')) {
            throw new InvalidArgumentException(
                "Nilai {$path} memuat base64 gambar; payload data mining v2 data-only.",
            );
        }

        if (preg_match('/\.(png|svg)(\?.*)?$/i', $value) === 1) {
            throw new InvalidArgumentException(
                "Nilai {$path} terlihat seperti path gambar; payload data mining v2 data-only.",
            );
        }

        $length = strlen($value);

        if ($length >= 512 && $length <= 100_000
            && preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $value) === 1) {
            $classes = 0;

            foreach (['/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[+\/]/'] as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    $classes++;
                }
            }

            if ($classes >= 3) {
                throw new InvalidArgumentException(
                    "Nilai {$path} terlihat seperti base64; payload data mining v2 data-only.",
                );
            }
        }
    }

    private static function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Payload data mining harus JSON-safe: '.$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private static function registerFlush(): void
    {
        if (self::$flushRegistered) {
            return;
        }

        self::$flushRegistered = true;

        app()->terminating(function (): void {
            self::flush();
        });
    }
}
