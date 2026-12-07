<?php

namespace App\Support;

use App\Models\DataminingRun;

/**
 * Ringkasan bisnis dari payload data mining v2.
 *
 * Kelas ini hanya membaca kontrak kanonis `summary` dan `tables`. Payload v1
 * (top-level `predictions`, `table_rows`, `cluster_summary`, dan seterusnya)
 * tidak dibaca dan tidak dijadikan fallback. Key summary yang null berarti
 * "tidak berlaku" dan harus dilewati, bukan dirender sebagai 0.
 */
final class DataminingSummary
{
    /** @var array<int, array> */
    private static array $cache = [];

    public static function for(?DataminingRun $run): array
    {
        if (! $run) {
            return self::empty();
        }

        $key = $run->getKey();

        if ($key === null) {
            return self::build($run);
        }

        if (! array_key_exists($key, self::$cache)) {
            self::$cache[$key] = self::build($run);
        }

        return self::$cache[$key];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    private static function build(DataminingRun $run): array
    {
        $payload = DataminingPayload::canonical($run);

        if ($payload === null) {
            return self::unsupported();
        }

        ['summary' => $summary, 'tables' => $tables] = $payload;

        return match ($run->type) {
            'prediction', 'prediction-menu' => self::menuPrediction($summary, $tables),
            'clustering', 'clustering-menu' => self::menuClustering($summary, $tables),
            'association' => self::association($summary, $tables),
            'prediction-bahan-baku' => self::ingredientPrediction($summary, $tables),
            'clustering-bahan-baku' => self::ingredientClustering($summary, $tables),
            default => self::unsupported(),
        };
    }

    private static function menuPrediction(array $summary, array $tables): array
    {
        $predictions = self::rows($tables, 'predictions');
        $horizon = self::intOrNull($summary['horizon_days'] ?? null);
        $totalMenu = self::intOrNull($summary['total_menu'] ?? null);
        $primaryField = self::primaryForecastField($predictions, $horizon);
        $totalPrimary = $primaryField === null ? null : self::sumField($predictions, $primaryField);
        $top = $primaryField === null ? null : self::topBy($predictions, $primaryField);
        $avgMape = self::averageField($predictions, 'mape');
        [$weekday, $weekend] = self::weekdayWeekend(self::rows($tables, 'feature_importance'));

        $metrics = [];

        if (self::hasField($predictions, 'forecast_7d')) {
            $metrics[] = self::metric(
                'Perkiraan 7 Hari',
                self::num(self::sumField($predictions, 'forecast_7d') ?? 0).' unit',
                'Total porsi/unit yang diperkirakan terjual.',
            );
        }

        if (self::hasField($predictions, 'forecast_30d')) {
            $metrics[] = self::metric(
                'Perkiraan 30 Hari',
                self::num(self::sumField($predictions, 'forecast_30d') ?? 0).' unit',
                'Perkiraan jika pola penjualan saat ini berlanjut.',
            );
        }

        if (! self::hasField($predictions, 'forecast_7d') && $primaryField !== null) {
            $metrics[] = self::metric(
                self::forecastMetricLabel($horizon, $primaryField),
                self::num($totalPrimary ?? 0).' unit',
                'Total porsi/unit yang diperkirakan terjual.',
            );
        }

        if ($totalMenu !== null) {
            $metrics[] = self::metric('Menu Diprediksi', self::num($totalMenu), 'Menu yang punya cukup data historis.');
        }

        if ($top !== null) {
            $metrics[] = self::metric(
                'Menu Teratas',
                (string) ($top['nama_menu'] ?? '-'),
                'Perkiraan penjualan tertinggi.',
            );
        }

        $meaning = array_values(array_filter([
            $totalMenu !== null && $primaryField !== null
                ? self::forecastSentence('penjualan', $totalPrimary, $horizon)
                : null,
            $top !== null && $primaryField !== null
                ? 'Menu "'.($top['nama_menu'] ?? '-').'" diperkirakan paling banyak terjual, sekitar '
                    .self::num($top[$primaryField] ?? 0).' unit.'
                : null,
            self::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return self::summary(
            'Prakiraan Penjualan Menu',
            $top !== null
                ? 'Fokus ke menu "'.($top['nama_menu'] ?? '-').'" dan siapkan stok bahannya.'
                : 'Belum ada menu yang bisa diprakirakan.',
            $metrics,
            $meaning,
            self::confidenceFromError($avgMape),
            array_values(array_filter([
                'Angka adalah perkiraan dari pola historis, bukan jaminan penjualan.',
                'Hari libur, promo, atau cuaca dapat mengubah hasil.',
            ])),
            self::forecastDetails(
                $predictions,
                $primaryField,
                'nama_menu',
                'unit',
                'Prakiraan menu teratas',
            ),
        );
    }

    private static function ingredientPrediction(array $summary, array $tables): array
    {
        $predictions = self::rows($tables, 'predictions');
        $horizon = self::intOrNull($summary['horizon_days'] ?? null);
        $totalIngredients = self::intOrNull($summary['total_ingredients'] ?? null);
        $primaryField = self::primaryForecastField($predictions, $horizon);
        $totalPrimary = $primaryField === null ? null : self::sumField($predictions, $primaryField);
        $top = $primaryField === null ? null : self::topBy($predictions, $primaryField);
        $avgMape = self::averageField($predictions, 'mape');
        [$weekday, $weekend] = self::weekdayWeekend(self::rows($tables, 'feature_importance'));

        $metrics = [];

        if (self::hasField($predictions, 'forecast_7d')) {
            $metrics[] = self::metric(
                'Perkiraan Pemakaian 7 Hari',
                self::num(self::sumField($predictions, 'forecast_7d') ?? 0).' unit',
                'Total kebutuhan bahan baku.',
            );
        }

        if (self::hasField($predictions, 'forecast_30d')) {
            $metrics[] = self::metric(
                'Perkiraan Pemakaian 30 Hari',
                self::num(self::sumField($predictions, 'forecast_30d') ?? 0).' unit',
                'Untuk perencanaan belanja bulanan.',
            );
        }

        if (! self::hasField($predictions, 'forecast_7d') && $primaryField !== null) {
            $metrics[] = self::metric(
                self::forecastMetricLabel($horizon, $primaryField),
                self::num($totalPrimary ?? 0).' unit',
                'Total kebutuhan bahan baku.',
            );
        }

        if ($totalIngredients !== null) {
            $metrics[] = self::metric('Bahan Diprediksi', self::num($totalIngredients), 'Bahan dengan cukup data pemakaian.');
        }

        if ($top !== null) {
            $metrics[] = self::metric(
                'Paling Dibutuhkan',
                (string) ($top['nama_bahan_baku'] ?? '-'),
                'Pemakaian tertinggi pada periode prakiraan.',
            );
        }

        $restock = $primaryField === null ? [] : self::topByMany($predictions, $primaryField, 5);
        $restockText = collect($restock)
            ->map(fn (array $row): string => ($row['nama_bahan_baku'] ?? '-').' ('
                .self::num($row[$primaryField] ?? 0).' '
                .($row['satuan'] ?? 'unit').')')
            ->implode(', ');

        $meaning = array_values(array_filter([
            $totalIngredients !== null && $primaryField !== null
                ? self::forecastSentence('kebutuhan bahan', $totalPrimary, $horizon)
                : null,
            $restockText !== '' ? "Siapkan bahan berikut lebih awal: {$restockText}." : null,
            self::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return self::summary(
            'Prakiraan Pemakaian Bahan Baku',
            'Gunakan angka ini untuk menyusun daftar belanja bahan mingguan.',
            $metrics,
            $meaning,
            self::confidenceFromError($avgMape),
            ['Perkiraan memakai pola pemakaian historis; lonjakan pesanan mendadak tidak terhitung.'],
            self::forecastDetails(
                $predictions,
                $primaryField,
                'nama_bahan_baku',
                'unit',
                'Prakiraan bahan teratas',
            ),
        );
    }

    private static function menuClustering(array $summary, array $tables): array
    {
        $rows = self::rows($tables, 'table_rows');
        $clusterSummary = self::rows($tables, 'cluster_summary');
        $labels = self::menuClusterLabels($clusterSummary);
        $topCluster = self::topCluster($clusterSummary);
        $topClusterId = self::intOrNull($topCluster['Klaster'] ?? null);
        $topLabel = $topClusterId === null ? null : ($labels[$topClusterId] ?? 'Klaster Teratas');
        $members = $topClusterId === null ? [] : self::clusterMembers($rows, $topClusterId, 'Nama Item');
        $topRow = self::topBy($rows, 'Total_Jumlah');
        $bestK = self::intOrNull($summary['best_k'] ?? null);
        $totalMenu = self::intOrNull($summary['total_menu'] ?? null);
        $silhouette = self::floatOrNull($summary['silhouette_score'] ?? null);

        $metrics = [];

        if ($totalMenu !== null) {
            $metrics[] = self::metric('Jumlah Menu', self::num($totalMenu), 'Menu yang dianalisis.');
        }

        if ($bestK !== null) {
            $metrics[] = self::metric('Jumlah Klaster', self::num($bestK), 'Kelompok menu yang terbentuk.');
        }

        if ($topLabel !== null) {
            $metrics[] = self::metric('Klaster Teratas', $topLabel, 'Rata-rata penjualan tertinggi.');
        }

        if ($members !== []) {
            $metrics[] = self::metric('Isi Klaster Teratas', self::num(count($members)).' menu', 'Menu di kelompok paling laris.');
        }

        $meaning = array_values(array_filter([
            'Menu dikelompokkan berdasarkan total penjualan dan keuntungan pada rentang tanggal yang dipilih.',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            $topRow !== null
                ? 'Menu dengan penjualan tertinggi: "'.($topRow['Nama Item'] ?? '-').'" ('
                    .self::num($topRow['Total_Jumlah'] ?? 0).' unit).'
                : null,
        ]));

        return self::summary(
            'Pengelompokan Menu',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" adalah menu andalan; pastikan stoknya aman."
                : 'Belum ada kelompok menu yang terbentuk.',
            $metrics,
            $meaning,
            self::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bisa berubah jika rentang tanggal atau data penjualan berubah.'],
            self::clusterDetails($labels, $rows, 'Nama Item'),
        );
    }

    private static function ingredientClustering(array $summary, array $tables): array
    {
        $rows = self::rows($tables, 'table_rows');
        $clusterSummary = self::rows($tables, 'rata_rata_table');
        $labels = self::ingredientClusterLabels($clusterSummary);
        $topCluster = self::topCluster($clusterSummary);
        $topClusterId = self::intOrNull($topCluster['Klaster'] ?? null);
        $topLabel = $topClusterId === null ? null : ($labels[$topClusterId] ?? 'Pemakaian Tertinggi');
        $members = $topClusterId === null ? [] : self::clusterMembers($rows, $topClusterId, 'Nama Bahan Baku');
        $bestK = self::intOrNull($summary['best_k'] ?? null);
        $totalIngredients = self::intOrNull($summary['total_ingredients'] ?? null);
        $silhouette = self::floatOrNull($summary['silhouette_score'] ?? null);

        $metrics = [];

        if ($totalIngredients !== null) {
            $metrics[] = self::metric('Jumlah Bahan', self::num($totalIngredients), 'Bahan baku yang dianalisis.');
        }

        if ($bestK !== null) {
            $metrics[] = self::metric('Jumlah Klaster', self::num($bestK), 'Kelompok pemakaian yang terbentuk.');
        }

        if ($topLabel !== null) {
            $metrics[] = self::metric('Pemakaian Tertinggi', $topLabel, 'Kelompok dengan rata-rata pemakaian terbesar.');
        }

        if ($members !== []) {
            $metrics[] = self::metric('Bahan Intensif', self::num(count($members)).' bahan', 'Bahan yang paling sering terpakai.');
        }

        $meaning = array_values(array_filter([
            'Bahan baku dikelompokkan berdasarkan total pemakaian pada rentang tanggal yang dipilih.',
            $members !== [] && $topLabel !== null
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            'Bahan di kelompok ini perlu dipantau stoknya agar tidak habis saat ramai.',
        ]));

        return self::summary(
            'Pengelompokan Bahan Baku',
            $members !== [] && $topLabel !== null
                ? "Prioritaskan pengawasan stok untuk kelompok \"{$topLabel}\"."
                : 'Belum ada kelompok bahan baku yang terbentuk.',
            $metrics,
            $meaning,
            self::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bergantung pada rentang tanggal dan pola pemakaian.'],
            self::clusterDetails($labels, $rows, 'Nama Bahan Baku'),
        );
    }

    private static function association(array $summary, array $tables): array
    {
        $rules = self::rows($tables, 'rules');
        $top = self::topBy($rules, 'lift');
        $totalTransactions = self::intOrNull($summary['total_transactions'] ?? null);
        $totalRules = self::intOrNull($summary['total_rules'] ?? null);
        $lift = $top === null ? null : self::floatOrNull($top['lift'] ?? null);
        $confidence = $top === null ? null : self::floatOrNull($top['confidence'] ?? null);
        $support = $top === null ? null : self::floatOrNull($top['support'] ?? null);

        $metrics = [];

        if ($totalTransactions !== null) {
            $metrics[] = self::metric('Jumlah Transaksi', self::num($totalTransactions), 'Transaksi yang dianalisis.');
        }

        if ($totalRules !== null) {
            $metrics[] = self::metric('Pasangan Ditemukan', self::num($totalRules), 'Kombinasi menu yang sering dibeli bersama.');
        }

        if ($top !== null) {
            $metrics[] = self::metric(
                'Pasangan Terkuat',
                ($top['menu_pertama'] ?? '-').' + '.($top['menu_kedua'] ?? '-'),
                'Kombinasi dengan keterkaitan tertinggi.',
            );
        }

        if ($confidence !== null) {
            $metrics[] = self::metric(
                'Peluang Gabungan',
                self::pct($confidence),
                'Peluang menu kedua ikut dibeli.',
            );
        }

        $meaning = array_values(array_filter([
            $top !== null && $confidence !== null
                ? sprintf(
                    'Jika pelanggan membeli "%s", sekitar %s juga membeli "%s".',
                    $top['menu_pertama'] ?? '-',
                    self::pct($confidence),
                    $top['menu_kedua'] ?? '-',
                )
                : ($top !== null
                    ? 'Pasangan "'.($top['menu_pertama'] ?? '-').'" dan "'.($top['menu_kedua'] ?? '-')
                        .'" adalah kombinasi terkuat yang ditemukan.'
                    : 'Belum ada pasangan menu yang memenuhi ambang minimum.'),
            $support !== null
                ? 'Kombinasi ini muncul di sekitar '.self::pct($support).' dari seluruh transaksi.'
                : null,
            'Gunakan pola ini untuk menawarkan paket atau menempatkan menu berdekatan.',
        ]));

        return self::summary(
            'Kombinasi Menu yang Sering Dibeli',
            $top !== null
                ? 'Tawarkan "'.($top['menu_pertama'] ?? '-').'" dan "'.($top['menu_kedua'] ?? '-').'" sebagai paket.'
                : 'Belum ada kombinasi menu yang cukup kuat.',
            $metrics,
            $meaning,
            self::confidenceFromLift($lift),
            ['Asosiasi menunjukkan kebersamaan, bukan sebab-akibat.', 'Pasangan di bawah ambang minimum tidak ditampilkan.'],
            self::associationDetails($rules),
        );
    }

    private static function unsupported(): array
    {
        return self::summary(
            'Ringkasan Bisnis',
            'Payload data mining ini tidak didukung.',
            [],
            ['Hanya payload v2 (summary/tables kanonis) yang dibaca. Jalankan ulang analisis; data lama tidak dijadikan fallback.'],
            ['level' => '-', 'note' => 'Payload bukan kontrak v2.'],
            [],
            [],
        );
    }

    private static function empty(): array
    {
        return self::summary(
            'Ringkasan Bisnis',
            'Belum ada hasil analisis.',
            [],
            ['Jalankan analisis terlebih dahulu untuk melihat ringkasan bisnis.'],
            ['level' => '-', 'note' => 'Belum ada data.'],
            [],
            [],
        );
    }

    private static function summary(
        string $title,
        string $headline,
        array $metrics,
        array $meaning,
        array $confidence,
        array $caveats,
        array $details,
    ): array {
        return [
            'title' => $title,
            'headline' => $headline,
            'metrics' => $metrics,
            'meaning' => $meaning,
            'confidence' => $confidence,
            'caveats' => $caveats,
            'details' => $details,
        ];
    }

    private static function metric(string $label, string $value, string $description): array
    {
        return ['label' => $label, 'value' => $value, 'description' => $description];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function rows(array $tables, string $key): array
    {
        $rows = $tables[$key] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return is_finite((float) $value) ? (float) $value : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function hasField(array $rows, string $field): bool
    {
        foreach ($rows as $row) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function sumField(array $rows, string $field): ?float
    {
        if (! self::hasField($rows, $field)) {
            return null;
        }

        return array_reduce(
            $rows,
            fn (float $carry, array $row): float => $carry + (float) ($row[$field] ?? 0),
            0.0,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function averageField(array $rows, string $field): ?float
    {
        $values = [];

        foreach ($rows as $row) {
            if (array_key_exists($field, $row) && is_numeric($row[$field])) {
                $values[] = (float) $row[$field];
            }
        }

        return $values === [] ? null : array_sum($values) / count($values);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function topBy(array $rows, string $field): ?array
    {
        if (! self::hasField($rows, $field)) {
            return null;
        }

        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return $rows[0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function topByMany(array $rows, string $field, int $limit): array
    {
        if (! self::hasField($rows, $field)) {
            return [];
        }

        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return array_slice($rows, 0, $limit);
    }

    /**
     * @param  array<int, array<string, mixed>>  $predictions
     */
    private static function primaryForecastField(array $predictions, ?int $horizon): ?string
    {
        $candidates = match ($horizon) {
            7 => ['forecast_7d', 'total_forecast'],
            30 => ['forecast_30d', 'total_forecast'],
            default => ['total_forecast', 'forecast_7d', 'forecast_30d'],
        };

        foreach ($candidates as $field) {
            if (self::hasField($predictions, $field)) {
                return $field;
            }
        }

        return null;
    }

    private static function forecastMetricLabel(?int $horizon, string $field): string
    {
        return match ($field) {
            'forecast_7d' => 'Perkiraan 7 Hari',
            'forecast_30d' => 'Perkiraan 30 Hari',
            default => $horizon === null ? 'Perkiraan' : "Perkiraan {$horizon} Hari",
        };
    }

    private static function forecastSentence(string $subject, ?float $total, ?int $horizon): string
    {
        $period = $horizon === null ? 'periode prakiraan' : "{$horizon} hari ke depan";

        return "Dalam {$period}, {$subject} diperkirakan sekitar ".self::num($total ?? 0).' unit.';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{0: ?float, 1: ?float}
     */
    private static function weekdayWeekend(array $rows): array
    {
        if ($rows === [] || (! self::hasField($rows, 'Weekday') && ! self::hasField($rows, 'Weekend'))) {
            return [null, null];
        }

        $weekday = self::averageField($rows, 'Weekday');
        $weekend = self::averageField($rows, 'Weekend');

        return [$weekday, $weekend];
    }

    private static function weekdayWeekendSentence(?float $weekday, ?float $weekend): ?string
    {
        if ($weekday === null && $weekend === null) {
            return null;
        }

        $weekday ??= 0.0;
        $weekend ??= 0.0;

        if ($weekday <= 0 && $weekend <= 0) {
            return null;
        }

        if ($weekend > $weekday * 1.1) {
            return 'Penjualan cenderung lebih tinggi pada akhir pekan; tambah kesiapan stok Sabtu–Minggu.';
        }

        if ($weekday > $weekend * 1.1) {
            return 'Penjualan cenderung lebih tinggi pada hari kerja; fokuskan kesiapan Senin–Jumat.';
        }

        return 'Pola hari kerja dan akhir pekan relatif seimbang.';
    }

    private static function confidenceFromError(?float $mape): array
    {
        if ($mape === null) {
            return self::confidenceUnavailable();
        }

        if ($mape <= 15) {
            return ['level' => 'Tinggi', 'note' => 'Pola historis cukup stabil; perkiraan layak dijadikan acuan utama.'];
        }

        if ($mape <= 30) {
            return ['level' => 'Sedang', 'note' => 'Perkiraan cukup membantu, tetapi tetap bandingkan dengan kondisi lapangan.'];
        }

        return ['level' => 'Rendah', 'note' => 'Pola penjualan berfluktuasi; gunakan angka sebagai gambaran kasar.'];
    }

    private static function confidenceFromSilhouette(?float $score): array
    {
        if ($score === null) {
            return self::confidenceUnavailable();
        }

        if ($score >= 0.5) {
            return ['level' => 'Tinggi', 'note' => 'Kelompok terpisah dengan jelas.'];
        }

        if ($score >= 0.25) {
            return ['level' => 'Sedang', 'note' => 'Kelompok cukup terpisah, tetapi ada item di batas antar kelompok.'];
        }

        return ['level' => 'Rendah', 'note' => 'Kelompok saling berdekatan; anggap sebagai petunjuk awal.'];
    }

    private static function confidenceFromLift(?float $lift): array
    {
        if ($lift === null) {
            return self::confidenceUnavailable();
        }

        if ($lift >= 1.5) {
            return ['level' => 'Tinggi', 'note' => 'Keterkaitan antar menu kuat.'];
        }

        if ($lift >= 1.0) {
            return ['level' => 'Sedang', 'note' => 'Ada keterkaitan, tetapi tidak terlalu kuat.'];
        }

        return ['level' => 'Rendah', 'note' => 'Keterkaitan lemah; hati-hati menyimpulkan pola.'];
    }

    private static function confidenceUnavailable(): array
    {
        return ['level' => '-', 'note' => 'Tingkat keyakinan tidak tersedia pada payload ini.'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<int, string>
     */
    private static function menuClusterLabels(array $summary): array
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
    private static function ingredientClusterLabels(array $summary): array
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
    private static function topCluster(array $summary): array
    {
        if ($summary === []) {
            return [];
        }

        if (! self::hasField($summary, 'Rata-rata Jumlah Penjualan')
            && ! self::hasField($summary, 'Rata-rata Jumlah Penggunaan')) {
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
    private static function clusterMembers(array $rows, int $clusterId, string $nameKey): array
    {
        return collect($rows)
            ->filter(fn (array $row): bool => (int) ($row['Klaster'] ?? -1) === $clusterId)
            ->map(fn (array $row): string => (string) ($row[$nameKey] ?? '-'))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $predictions
     * @return array<int, array<string, mixed>>
     */
    private static function forecastDetails(
        array $predictions,
        ?string $field,
        string $nameKey,
        string $unit,
        string $title,
    ): array {
        if ($field === null) {
            return [];
        }

        $rows = self::topByMany($predictions, $field, 5);

        if ($rows === []) {
            return [];
        }

        $title = match ($field) {
            'forecast_7d' => $title.' (7 hari)',
            'forecast_30d' => $title.' (30 hari)',
            default => $title,
        };

        return [[
            'title' => $title,
            'rows' => array_map(fn (array $row): array => [
                'label' => (string) ($row[$nameKey] ?? '-'),
                'value' => self::num($row[$field] ?? 0).' '.($row['satuan'] ?? $unit),
            ], $rows),
        ]];
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function clusterDetails(array $labels, array $rows, string $nameKey): array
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
                'value' => self::num(count($members)).' item: '.implode(', ', array_slice($members, 0, 5)),
            ], array_keys($grouped), $grouped),
        ]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<int, array<string, mixed>>
     */
    private static function associationDetails(array $rules): array
    {
        if ($rules === []) {
            return [];
        }

        return [[
            'title' => 'Pasangan menu teratas',
            'rows' => array_map(function (array $rule): array {
                $confidence = self::floatOrNull($rule['confidence'] ?? null);
                $lift = self::floatOrNull($rule['lift'] ?? null);

                return [
                    'label' => ($rule['menu_pertama'] ?? '-').' → '.($rule['menu_kedua'] ?? '-'),
                    'value' => implode(', ', array_filter([
                        $confidence === null ? null : 'peluang '.self::pct($confidence),
                        $lift === null ? null : 'lift '.number_format($lift, 2, ',', '.'),
                    ])) ?: '-',
                ];
            }, array_slice($rules, 0, 5)),
        ]];
    }

    private static function num(float|int|string|null $value): string
    {
        return Formatter::number((float) ($value ?? 0), 0);
    }

    private static function pct(float|int|string|null $ratio): string
    {
        return Formatter::percent((float) ($ratio ?? 0));
    }
}
