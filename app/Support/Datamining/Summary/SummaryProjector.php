<?php

namespace App\Support\Datamining\Summary;

/**
 * Memilih proyektor ringkasan bisnis berdasarkan tipe run kanonis.
 *
 * Alias tipe plan (`prediction-menu`, `clustering-menu`) dipetakan ke proyektor
 * yang sama. Tipe di luar kontrak menghasilkan ringkasan "tidak didukung",
 * bukan fallback ke payload v1.
 */
final class SummaryProjector
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function project(string $type, array $summary, array $tables): array
    {
        return match ($type) {
            'prediction', 'prediction-menu' => MenuPredictionSummary::build($summary, $tables),
            'clustering', 'clustering-menu' => MenuClusteringSummary::build($summary, $tables),
            'association' => AssociationSummary::build($summary, $tables),
            'prediction-bahan-baku' => IngredientPredictionSummary::build($summary, $tables),
            'clustering-bahan-baku' => IngredientClusteringSummary::build($summary, $tables),
            default => SummaryShape::unsupported(),
        };
    }
}
