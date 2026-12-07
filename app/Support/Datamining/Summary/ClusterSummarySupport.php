<?php

namespace App\Support\Datamining\Summary;

/**
 * Helper proyeksi ringkasan clustering: label klaster, anggota klaster,
 * keyakinan silhouette, dan detail isi klaster.
 */
final class ClusterSummarySupport
{
    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<int, string>
     */
    public static function menuLabels(array $summary): array
    {
        usort($summary, fn (array $a, array $b): int => (float) ($b['Rata-rata Jumlah Penjualan'] ?? 0)
            <=> (float) ($a['Rata-rata Jumlah Penjualan'] ?? 0));

        $names = ['Paling Laris', 'Laris', 'Cukup Laris', 'Kurang Laris'];
        $labels = [];

        foreach ($summary as $index => $row) {
            $labels[(int) ($row['Klaster'] ?? $index)] = $names[$index] ?? ('Klaster '.($index + 1));
        }

        return $labels;
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<int, string>
     */
    public static function ingredientLabels(array $summary): array
    {
        usort($summary, fn (array $a, array $b): int => (float) ($b['Rata-rata Jumlah Penggunaan'] ?? 0)
            <=> (float) ($a['Rata-rata Jumlah Penggunaan'] ?? 0));

        $names = ['Pemakaian Tertinggi', 'Pemakaian Tinggi', 'Pemakaian Sedang', 'Pemakaian Rendah'];
        $labels = [];

        foreach ($summary as $index => $row) {
            $labels[(int) ($row['Klaster'] ?? $index)] = $names[$index] ?? ('Klaster '.($index + 1));
        }

        return $labels;
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<string, mixed>
     */
    public static function topCluster(array $summary): array
    {
        if ($summary === []) {
            return [];
        }

        if (! TableValues::hasField($summary, 'Rata-rata Jumlah Penjualan')
            && ! TableValues::hasField($summary, 'Rata-rata Jumlah Penggunaan')) {
            return [];
        }

        usort($summary, fn (array $a, array $b): int => (float) ($b['Rata-rata Jumlah Penjualan'] ?? $b['Rata-rata Jumlah Penggunaan'] ?? 0)
            <=> (float) ($a['Rata-rata Jumlah Penjualan'] ?? $a['Rata-rata Jumlah Penggunaan'] ?? 0));

        return $summary[0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    public static function members(array $rows, int $clusterId, string $nameKey): array
    {
        return collect($rows)
            ->filter(fn (array $row): bool => (int) ($row['Klaster'] ?? -1) === $clusterId)
            ->map(fn (array $row): string => (string) ($row[$nameKey] ?? '-'))
            ->values()
            ->all();
    }

    public static function confidenceFromSilhouette(?float $score): array
    {
        if ($score === null) {
            return ForecastSummarySupport::confidenceUnavailable();
        }

        if ($score >= 0.5) {
            return ['level' => 'Tinggi', 'note' => 'Kelompok terpisah dengan jelas.'];
        }

        if ($score >= 0.25) {
            return ['level' => 'Sedang', 'note' => 'Kelompok cukup terpisah, tetapi ada item di batas antar kelompok.'];
        }

        return ['level' => 'Rendah', 'note' => 'Kelompok saling berdekatan; anggap sebagai petunjuk awal.'];
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function details(array $labels, array $rows, string $nameKey): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $clusterId = (int) ($row['Klaster'] ?? -1);
            $grouped[$clusterId][] = (string) ($row[$nameKey] ?? '-');
        }

        if ($grouped === []) {
            return [];
        }

        ksort($grouped);

        return [[
            'title' => 'Isi setiap kelompok',
            'rows' => array_map(fn (int $clusterId, array $members): array => [
                'label' => $labels[$clusterId] ?? ('Klaster '.$clusterId),
                'value' => SummaryShape::num(count($members)).' item: '.implode(', ', array_slice($members, 0, 5)),
            ], array_keys($grouped), $grouped),
        ]];
    }
}
