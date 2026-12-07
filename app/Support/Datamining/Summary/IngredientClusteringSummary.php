<?php

namespace App\Support\Datamining\Summary;

/**
 * Proyektor ringkasan bisnis untuk run clustering bahan baku.
 */
final class IngredientClusteringSummary
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function build(array $summary, array $tables): array
    {
        $rows = TableValues::rows($tables, 'table_rows');
        $clusterSummary = TableValues::rows($tables, 'rata_rata_table');
        $labels = ClusterSummarySupport::ingredientLabels($clusterSummary);
        $topCluster = ClusterSummarySupport::topCluster($clusterSummary);
        $topClusterId = TableValues::intOrNull($topCluster['Klaster'] ?? null);
        $topLabel = $topClusterId === null ? null : ($labels[$topClusterId] ?? 'Pemakaian Tertinggi');
        $members = $topClusterId === null
            ? []
            : ClusterSummarySupport::members($rows, $topClusterId, 'Nama Bahan Baku');
        $bestK = TableValues::intOrNull($summary['best_k'] ?? null);
        $totalIngredients = TableValues::intOrNull($summary['total_ingredients'] ?? null);
        $silhouette = TableValues::floatOrNull($summary['silhouette_score'] ?? null);

        $metrics = [];

        if ($totalIngredients !== null) {
            $metrics[] = SummaryShape::metric('Jumlah Bahan', SummaryShape::num($totalIngredients), 'Bahan baku yang dianalisis.');
        }

        if ($bestK !== null) {
            $metrics[] = SummaryShape::metric('Jumlah Klaster', SummaryShape::num($bestK), 'Kelompok pemakaian yang terbentuk.');
        }

        if ($topLabel !== null) {
            $metrics[] = SummaryShape::metric('Pemakaian Tertinggi', $topLabel, 'Kelompok dengan rata-rata pemakaian terbesar.');
        }

        if ($members !== []) {
            $metrics[] = SummaryShape::metric('Bahan Intensif', SummaryShape::num(count($members)).' bahan', 'Bahan yang paling sering terpakai.');
        }

        $meaning = array_values(array_filter([
            'Bahan baku dikelompokkan berdasarkan total pemakaian pada rentang tanggal yang dipilih.',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            'Bahan di kelompok ini perlu dipantau stoknya agar tidak habis saat ramai.',
        ]));

        return SummaryShape::make(
            'Pengelompokan Bahan Baku',
            $members !== [] && $topLabel !== null
                ? "Prioritaskan pengawasan stok untuk kelompok \"{$topLabel}\"."
                : 'Belum ada kelompok bahan baku yang terbentuk.',
            $metrics,
            $meaning,
            ClusterSummarySupport::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bergantung pada rentang tanggal dan pola pemakaian.'],
            ClusterSummarySupport::details($labels, $rows, 'Nama Bahan Baku'),
        );
    }
}
