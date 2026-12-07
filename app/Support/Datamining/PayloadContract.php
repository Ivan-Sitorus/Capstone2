<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Konstanta kontrak payload data mining v2 (data-only, current only).
 *
 * Semua batas, key kanonis, matriks tipe run, dan larangan data biner berada
 * di satu tempat supaya validator, normalizer, dan accessor memakai kontrak
 * yang sama tanpa fallback v1.
 */
final class PayloadContract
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
    public const TOP_LEVEL_KEYS = [
        'payload_schema_version',
        'summary',
        'tables',
        'charts',
        'warnings',
    ];

    /** @var array<string, string> */
    public const TYPE_ALIASES = [
        'prediction-menu' => 'prediction',
        'clustering-menu' => 'clustering',
    ];

    /**
     * Key yang wajib non-null untuk tiap tipe run.
     *
     * @var array<string, list<string>>
     */
    public const SUMMARY_MATRIX = [
        'association' => ['total_menu', 'total_ingredients', 'total_rules', 'total_transactions'],
        'clustering' => ['total_menu', 'best_k', 'silhouette_score', 'total_transactions'],
        'clustering-bahan-baku' => ['total_ingredients', 'best_k', 'silhouette_score', 'total_transactions'],
        'prediction' => ['total_menu', 'total_transactions'],
        'prediction-bahan-baku' => ['total_ingredients', 'total_transactions'],
    ];

    /** @var list<string> */
    public const CHART_TYPES = [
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
    public const CHART_KEYS = ['type', 'labels', 'datasets', 'options'];

    /** @var list<string> */
    public const DATASET_KEYS = ['label', 'data', 'unit', 'series_key'];

    /** @var list<string> */
    public const FORBIDDEN_KEY_SEGMENTS = [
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

    public const MAX_DEPTH = 32;

    public const MAX_WARNINGS = 100;

    public const MAX_RAW_SERIES = 500;

    public const MAX_LABEL_LENGTH = 255;

    public const MAX_DATASET_META_LENGTH = 64;

    public static function normalizeType(?string $type): ?string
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
}
