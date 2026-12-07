<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Validator kontrak `summary` payload v2.
 *
 * Key yang tidak berlaku untuk tipe run wajib null; horizon_days wajib
 * integer untuk prediction dan wajib null untuk tipe lain.
 */
final class SummaryValidator
{
    /**
     * @param  array<string, mixed>  $summary
     */
    public static function validate(array $summary, ?string $type): void
    {
        $missing = array_values(array_diff(PayloadContract::SUMMARY_KEYS, array_keys($summary)));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'summary v2 wajib memiliki key: '.implode(', ', $missing).'.',
            );
        }

        $allowed = [...PayloadContract::SUMMARY_KEYS, PayloadContract::HORIZON_KEY];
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

        if ($summary['total_rules'] !== null && $summary['total_rules'] > PayloadContract::MAX_RULES) {
            throw new InvalidArgumentException(
                'summary.total_rules maksimal '.PayloadContract::MAX_RULES.'.',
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

        $horizon = $summary[PayloadContract::HORIZON_KEY] ?? null;

        if ($horizon !== null && (! is_int($horizon) || $horizon < 1)) {
            throw new InvalidArgumentException('summary.horizon_days harus integer >= 1 atau null.');
        }

        $normalizedType = PayloadContract::normalizeType($type);

        if ($normalizedType === null) {
            return;
        }

        $applicable = PayloadContract::SUMMARY_MATRIX[$normalizedType];

        foreach ($applicable as $key) {
            if ($summary[$key] === null) {
                throw new InvalidArgumentException(
                    "summary.{$key} wajib diisi untuk run tipe {$normalizedType}.",
                );
            }
        }

        foreach (PayloadContract::SUMMARY_KEYS as $key) {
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
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public static function ordered(array $summary): array
    {
        $ordered = [];

        foreach (PayloadContract::SUMMARY_KEYS as $key) {
            $ordered[$key] = $summary[$key];
        }

        $ordered[PayloadContract::HORIZON_KEY] = $summary[PayloadContract::HORIZON_KEY] ?? null;

        return $ordered;
    }
}
