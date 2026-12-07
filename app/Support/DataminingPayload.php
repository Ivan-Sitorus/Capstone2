<?php

namespace App\Support;

use App\Models\DataminingRun;
use App\Support\Datamining\ChartSpecAccessor;
use App\Support\Datamining\PayloadCache;
use App\Support\Datamining\PayloadContract;
use App\Support\Datamining\PayloadParser;

/**
 * Kontrak payload data mining v2 (data-only, current only).
 *
 * Facade tipis di atas parser, validator, cache, dan chart spec accessor.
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
    public const SCHEMA_VERSION = PayloadContract::SCHEMA_VERSION;

    /** summary + tables + charts harus < 256 KB. */
    public const MAX_CANONICAL_BYTES = PayloadContract::MAX_CANONICAL_BYTES;

    /** Satu baris payload (JSON tersimpan) harus < 1 MiB. */
    public const MAX_PAYLOAD_BYTES = PayloadContract::MAX_PAYLOAD_BYTES;

    public const MAX_POINTS_PER_SERIES = PayloadContract::MAX_POINTS_PER_SERIES;

    public const MAX_SERIES_PER_CHART = PayloadContract::MAX_SERIES_PER_CHART;

    public const MAX_ROWS_PER_TABLE = PayloadContract::MAX_ROWS_PER_TABLE;

    public const MAX_RULES = PayloadContract::MAX_RULES;

    /** @var list<string> */
    public const SUMMARY_KEYS = PayloadContract::SUMMARY_KEYS;

    public const HORIZON_KEY = PayloadContract::HORIZON_KEY;

    /**
     * Model run per request. Filament merender beberapa widget untuk satu run;
     * memo ini menjaga satu instance model (dan satu payload) per id.
     */
    public static function run(?int $runId): ?DataminingRun
    {
        return PayloadCache::run($runId);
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
        return PayloadCache::payload($runId);
    }

    /**
     * Parse dan validasi payload v2 untuk tipe run tertentu.
     *
     * @return array<string, mixed>|null Null bila payload bukan v2 yang valid.
     */
    public static function parse(mixed $payload, ?string $type = null): ?array
    {
        return PayloadParser::parse($payload, $type);
    }

    public static function isValid(mixed $payload, ?string $type = null): bool
    {
        return PayloadParser::isValid($payload, $type);
    }

    /**
     * Validasi payload v2 lalu kembalikan bentuk kanonis (termasuk split
     * default chart all_items 44-subplot menjadi chart <=20 series).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    public static function normalize(array $payload, ?string $type = null): array
    {
        return PayloadParser::normalize($payload, $type);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function canonical(?DataminingRun $run): ?array
    {
        return PayloadCache::canonical($run);
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(?DataminingRun $run): array
    {
        return PayloadCache::canonical($run)['summary'] ?? [];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function tables(?DataminingRun $run): array
    {
        return PayloadCache::canonical($run)['tables'] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function charts(?DataminingRun $run): array
    {
        return ChartSpecAccessor::charts($run);
    }

    /**
     * @return list<string>
     */
    public static function warnings(?DataminingRun $run): array
    {
        return PayloadCache::canonical($run)['warnings'] ?? [];
    }

    public static function canonicalBytes(array $payload): int
    {
        return PayloadParser::canonicalBytes($payload);
    }

    public static function payloadBytes(array $payload): int
    {
        return PayloadParser::payloadBytes($payload);
    }

    public static function flush(): void
    {
        PayloadCache::flush();
        DataminingSummary::flush();
    }
}
