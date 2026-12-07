<?php

namespace App\Support\Datamining\Summary;

/**
 * Proyektor ringkasan bisnis untuk run clustering menu.
 */
final class MenuClusteringSummary
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function build(array $summary, array $tables): array
    {
        $rows = TableValues::rows($tables, 'table_rows');
        $clusterSummary = TableValues::rows($tables, 'cluster_summary');
        $labels = ClusterSummarySupport::menuLabels($clusterSummary);
        $topCluster = ClusterSummarySupport::topCluster($clusterSummary);
        $topClusterId = TableValues::intOrNull($topCluster['Klaster'] ?? null);
        $topLabel = $topClusterId === null ? null : ($labels[$topClusterId] ?? 'Klaster Teratas');
        $members = $topClusterId === null
            ? []
            : ClusterSummarySupport::members($rows, $topClusterId, 'Nama Item');
        $topRow = TableValues::topBy($rows, 'Total_Jumlah');
        $bestK = TableValues::intOrNull($summary['best_k'] ?? null);
        $totalMenu = TableValues::intOrNull($summary['total_menu'] ?? null);
        $silhouette = TableValues::floatOrNull($summary['silhouette_score'] ?? null);

        $metrics = [];

        if ($totalMenu !== null) {
            $metrics[] = SummaryShape::metric('Jumlah Menu', SummaryShape::num($totalMenu), 'Menu yang dianalisis.');
        }

        if ($bestK !== null) {
            $metrics[] = SummaryShape::metric('Jumlah Klaster', SummaryShape::num($bestK), 'Kelompok menu yang terbentuk.');
        }

        if ($topLabel !== null) {
            $metrics[] = SummaryShape::metric('Klaster Teratas', $topLabel, 'Rata-rata penjualan tertinggi.');
        }

        if ($members !== []) {
            $metrics[] = SummaryShape::metric('Isi Klaster Teratas', SummaryShape::num(count($members)).' menu', 'Menu di kelompok paling laris.');
        }

        $meaning = array_values(array_filter([
            'Menu dikelompokkan berdasarkan total penjualan dan keuntungan pada rentang tanggal yang dipilih.',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            $topRow !== null
                ? 'Menu dengan penjualan tertinggi: "'.($topRow['Nama Item'] ?? '-').'" ('
                    .SummaryShape::num($topRow['Total_Jumlah'] ?? 0).' unit).'
                : null,
        ]));

        return SummaryShape::make(
            'Pengelompokan Menu',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" adalah menu andalan; pastikan stoknya aman."
                : 'Belum ada kelompok menu yang terbentuk.',
            $metrics,
            $meaning,
            ClusterSummarySupport::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bisa berubah jika rentang tanggal atau data penjualan berubah.'],
            ClusterSummarySupport::details($labels, $rows, 'Nama Item'),
        );
    }
}
