<?php

namespace App\Support;

use App\Models\DataminingRun;

/**
 * Mengubah payload data-mining teknis menjadi ringkasan berbasis bisnis.
 *
 * Payload mentah tetap utuh (tab lanjutan); kelas ini hanya menurunkan
 * label, makna bahasa awam, dan blok keyakinan/catatan.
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
        $payload = $run->payload ?? [];

        return match ($run->type) {
            'prediction' => self::menuPrediction($payload),
            'clustering' => self::menuClustering($payload),
            'association' => self::association($payload),
            'prediction-bahan-baku' => self::ingredientPrediction($payload),
            'clustering-bahan-baku' => self::ingredientClustering($payload),
            default => self::empty(),
        };
    }

    private static function menuPrediction(array $payload): array
    {
        $predictions = $payload['predictions'] ?? [];
        $hasHorizon = self::hasHorizon($predictions);

        $total2 = self::sumField($predictions, 'total_forecast');
        $total7 = $hasHorizon ? self::sumField($predictions, 'forecast_7d') : $total2;
        $total30 = $hasHorizon ? self::sumField($predictions, 'forecast_30d') : $total2;

        $top = self::topBy($predictions, $hasHorizon ? 'forecast_7d' : 'total_forecast');
        $avgMape = self::averageField($predictions, 'mape');
        [$weekday, $weekend] = self::weekdayWeekend($payload['feature_importance'] ?? []);

        $metrics = [
            self::metric(
                $hasHorizon ? 'Perkiraan 7 Hari' : 'Perkiraan 2 Hari',
                self::num($total7).' unit',
                'Total porsi/unit yang diperkirakan terjual.',
            ),
            self::metric(
                'Perkiraan 30 Hari',
                self::num($total30).' unit',
                'Perkiraan jika pola penjualan saat ini berlanjut.',
            ),
            self::metric('Menu Diprediksi', self::num(count($predictions)), 'Menu yang punya cukup data historis.'),
            self::metric('Menu Teratas', $top['nama_menu'] ?? '-', 'Perkiraan penjualan tertinggi.'),
        ];

        $meaning = array_values(array_filter([
            $hasHorizon
                ? "Dalam 7 hari ke depan, total penjualan diperkirakan sekitar {$total7} unit; untuk 30 hari sekitar {$total30} unit."
                : "Run ini hanya menyimpan prakiraan 2 hari: sekitar {$total2} unit.",
            $top
                ? "Menu \"{$top['nama_menu']}\" diperkirakan paling banyak terjual, sekitar "
                    .self::num($top['forecast_7d'] ?? $top['total_forecast'] ?? 0)
                    .' unit dalam 7 hari.'
                : null,
            self::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return self::summary(
            'Prakiraan Penjualan Menu',
            $top
                ? "Fokus ke menu \"{$top['nama_menu']}\" dan siapkan stok bahannya."
                : 'Belum ada menu yang bisa diprakirakan.',
            $metrics,
            $meaning,
            self::confidenceFromError($avgMape),
            array_values(array_filter([
                'Angka adalah perkiraan dari pola historis, bukan jaminan penjualan.',
                'Hari libur, promo, atau cuaca dapat mengubah hasil.',
                $hasHorizon ? null : 'Jalankan ulang analisis untuk mendapatkan prakiraan 7 dan 30 hari.',
            ])),
            self::forecastDetails($predictions, 'nama_menu', 'unit', $hasHorizon),
        );
    }

    private static function ingredientPrediction(array $payload): array
    {
        $predictions = $payload['predictions'] ?? [];
        $hasHorizon = self::hasHorizon($predictions);

        $total2 = self::sumField($predictions, 'total_forecast');
        $total7 = $hasHorizon ? self::sumField($predictions, 'forecast_7d') : $total2;
        $total30 = $hasHorizon ? self::sumField($predictions, 'forecast_30d') : $total2;

        $top = self::topBy($predictions, $hasHorizon ? 'forecast_7d' : 'total_forecast');
        $avgMape = self::averageField($predictions, 'mape');
        [$weekday, $weekend] = self::weekdayWeekend($payload['feature_importance'] ?? []);

        $restock = self::topByMany($predictions, $hasHorizon ? 'forecast_7d' : 'total_forecast', 5);
        $restockText = collect($restock)
            ->map(fn (array $row): string => ($row['nama_bahan_baku'] ?? '-').' ('
                .self::num($row['forecast_7d'] ?? $row['total_forecast'] ?? 0).' '
                .($row['satuan'] ?? 'unit').')')
            ->implode(', ');

        $metrics = [
            self::metric(
                $hasHorizon ? 'Perkiraan Pemakaian 7 Hari' : 'Perkiraan Pemakaian 2 Hari',
                self::num($total7).' unit',
                'Total kebutuhan bahan baku.',
            ),
            self::metric('Perkiraan Pemakaian 30 Hari', self::num($total30).' unit', 'Untuk perencanaan belanja bulanan.'),
            self::metric('Bahan Diprediksi', self::num(count($predictions)), 'Bahan dengan cukup data pemakaian.'),
            self::metric('Paling Dibutuhkan', $top['nama_bahan_baku'] ?? '-', 'Pemakaian tertinggi pada periode prakiraan.'),
        ];

        $meaning = array_values(array_filter([
            $hasHorizon
                ? "Dalam 7 hari ke depan, kebutuhan bahan diperkirakan sekitar {$total7} unit; untuk 30 hari sekitar {$total30} unit."
                : "Run ini hanya menyimpan prakiraan 2 hari: sekitar {$total2} unit.",
            $restockText !== ''
                ? "Siapkan bahan berikut lebih awal: {$restockText}."
                : null,
            self::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return self::summary(
            'Prakiraan Pemakaian Bahan Baku',
            'Gunakan angka ini untuk menyusun daftar belanja bahan mingguan.',
            $metrics,
            $meaning,
            self::confidenceFromError($avgMape),
            array_values(array_filter([
                'Perkiraan memakai pola pemakaian historis; lonjakan pesanan mendadak tidak terhitung.',
                $hasHorizon ? null : 'Jalankan ulang analisis untuk mendapatkan prakiraan 7 dan 30 hari.',
            ])),
            self::forecastDetails($predictions, 'nama_bahan_baku', 'unit', $hasHorizon),
        );
    }

    private static function menuClustering(array $payload): array
    {
        $rows = $payload['table_rows'] ?? [];
        $summary = $payload['cluster_summary'] ?? [];
        $labels = self::menuClusterLabels($summary);
        $topCluster = self::topCluster($summary);
        $topLabel = $labels[$topCluster['Klaster'] ?? -1] ?? 'Klaster Teratas';
        $members = self::clusterMembers($rows, $topCluster['Klaster'] ?? -1, 'Nama Item');
        $topRow = self::topBy($rows, 'Total_Jumlah');
        $silhouette = (float) ($payload['silhouette_score'] ?? 0.0);

        $metrics = [
            self::metric('Jumlah Menu', self::num(count($rows)), 'Menu yang dianalisis.'),
            self::metric('Jumlah Klaster', self::num((int) ($payload['best_k'] ?? 0)), 'Kelompok menu yang terbentuk.'),
            self::metric('Klaster Teratas', $topLabel, 'Rata-rata penjualan tertinggi.'),
            self::metric('Isi Klaster Teratas', self::num(count($members)).' menu', 'Menu di kelompok paling laris.'),
        ];

        $meaning = array_values(array_filter([
            'Menu dikelompokkan berdasarkan total penjualan dan keuntungan pada rentang tanggal yang dipilih.',
            $members !== []
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            $topRow
                ? "Menu dengan penjualan tertinggi: \"{$topRow['Nama Item']}\" (".self::num($topRow['Total_Jumlah']).' unit).'
                : null,
        ]));

        return self::summary(
            'Pengelompokan Menu',
            $members !== []
                ? "Kelompok \"{$topLabel}\" adalah menu andalan; pastikan stoknya aman."
                : 'Belum ada kelompok menu yang terbentuk.',
            $metrics,
            $meaning,
            self::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bisa berubah jika rentang tanggal atau data penjualan berubah.'],
            self::clusterDetails($labels, $rows, 'Nama Item', 'Total_Jumlah', 'unit'),
        );
    }

    private static function ingredientClustering(array $payload): array
    {
        $rows = $payload['table_rows'] ?? [];
        $summary = $payload['rata_rata_table'] ?? [];
        $labels = self::ingredientClusterLabels($summary);
        $topCluster = self::topCluster($summary);
        $topLabel = $labels[$topCluster['Klaster'] ?? -1] ?? 'Pemakaian Tertinggi';
        $members = self::clusterMembers($rows, $topCluster['Klaster'] ?? -1, 'Nama Bahan Baku');
        $silhouette = (float) ($payload['silhouette_score'] ?? 0.0);

        $metrics = [
            self::metric('Jumlah Bahan', self::num(count($rows)), 'Bahan baku yang dianalisis.'),
            self::metric('Jumlah Klaster', self::num((int) ($payload['best_k'] ?? 0)), 'Kelompok pemakaian yang terbentuk.'),
            self::metric('Pemakaian Tertinggi', $topLabel, 'Kelompok dengan rata-rata pemakaian terbesar.'),
            self::metric('Bahan Intensif', self::num(count($members)).' bahan', 'Bahan yang paling sering terpakai.'),
        ];

        $meaning = array_values(array_filter([
            'Bahan baku dikelompokkan berdasarkan total pemakaian pada rentang tanggal yang dipilih.',
            $members !== []
                ? "Kelompok \"{$topLabel}\" berisi: ".implode(', ', array_slice($members, 0, 6)).'.'
                : null,
            'Bahan di kelompok ini perlu dipantau stoknya agar tidak habis saat ramai.',
        ]));

        return self::summary(
            'Pengelompokan Bahan Baku',
            $members !== []
                ? "Prioritaskan pengawasan stok untuk kelompok \"{$topLabel}\"."
                : 'Belum ada kelompok bahan baku yang terbentuk.',
            $metrics,
            $meaning,
            self::confidenceFromSilhouette($silhouette),
            ['Pengelompokan bergantung pada rentang tanggal dan pola pemakaian.'],
            self::clusterDetails($labels, $rows, 'Nama Bahan Baku', 'Total Penggunaan', 'unit'),
        );
    }

    private static function association(array $payload): array
    {
        $rules = $payload['rules'] ?? [];
        $top = self::topBy($rules, 'lift');
        $totalTransactions = (int) ($payload['total_transactions'] ?? 0);
        $lift = (float) ($top['lift'] ?? 0.0);

        $metrics = [
            self::metric('Jumlah Transaksi', self::num($totalTransactions), 'Transaksi yang dianalisis.'),
            self::metric('Pasangan Ditemukan', self::num(count($rules)), 'Kombinasi menu yang sering dibeli bersama.'),
            self::metric(
                'Pasangan Terkuat',
                $top ? ($top['menu_pertama'] ?? '-').' + '.($top['menu_kedua'] ?? '-') : '-',
                'Kombinasi dengan keterkaitan tertinggi.',
            ),
            self::metric(
                'Peluang Gabungan',
                $top ? self::pct($top['confidence'] ?? 0) : '-',
                'Peluang menu kedua ikut dibeli.',
            ),
        ];

        $meaning = array_values(array_filter([
            $top
                ? sprintf(
                    'Jika pelanggan membeli "%s", sekitar %s juga membeli "%s".',
                    $top['menu_pertama'] ?? '-',
                    self::pct($top['confidence'] ?? 0),
                    $top['menu_kedua'] ?? '-',
                )
                : 'Belum ada pasangan menu yang memenuhi ambang minimum.',
            $top
                ? 'Kombinasi ini muncul di sekitar '.self::pct($top['support'] ?? 0).' dari seluruh transaksi.'
                : null,
            'Gunakan pola ini untuk menawarkan paket atau menempatkan menu berdekatan.',
        ]));

        return self::summary(
            'Kombinasi Menu yang Sering Dibeli',
            $top
                ? "Tawarkan \"{$top['menu_pertama']}\" dan \"{$top['menu_kedua']}\" sebagai paket."
                : 'Belum ada kombinasi menu yang cukup kuat.',
            $metrics,
            $meaning,
            self::confidenceFromLift($lift),
            ['Asosiasi menunjukkan kebersamaan, bukan sebab-akibat.', 'Pasangan di bawah ambang minimum tidak ditampilkan.'],
            self::associationDetails($rules),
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

    private static function hasHorizon(array $predictions): bool
    {
        foreach ($predictions as $row) {
            if (array_key_exists('forecast_7d', $row) && array_key_exists('forecast_30d', $row)) {
                return true;
            }
        }

        return false;
    }

    private static function sumField(array $rows, string $field): float
    {
        return array_reduce(
            $rows,
            fn (float $carry, array $row): float => $carry + (float) ($row[$field] ?? 0),
            0.0,
        );
    }

    private static function averageField(array $rows, string $field): float
    {
        $values = array_values(array_filter(
            array_map(fn (array $row) => $row[$field] ?? null, $rows),
            fn ($value) => $value !== null,
        ));

        return $values === [] ? 0.0 : array_sum($values) / count($values);
    }

    private static function topBy(array $rows, string $field): ?array
    {
        if ($rows === []) {
            return null;
        }

        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return $rows[0];
    }

    private static function topByMany(array $rows, string $field, int $limit): array
    {
        usort($rows, fn (array $a, array $b): int => (float) ($b[$field] ?? 0) <=> (float) ($a[$field] ?? 0));

        return array_slice($rows, 0, $limit);
    }

    private static function weekdayWeekend(array $rows): array
    {
        if ($rows === []) {
            return [0.0, 0.0];
        }

        $weekday = array_sum(array_map(fn (array $row): float => (float) ($row['Weekday'] ?? 0), $rows)) / count($rows);
        $weekend = array_sum(array_map(fn (array $row): float => (float) ($row['Weekend'] ?? 0), $rows)) / count($rows);

        return [$weekday, $weekend];
    }

    private static function weekdayWeekendSentence(float $weekday, float $weekend): ?string
    {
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

    private static function confidenceFromError(float $mape): array
    {
        if ($mape <= 15) {
            return ['level' => 'Tinggi', 'note' => 'Pola historis cukup stabil; perkiraan layak dijadikan acuan utama.'];
        }

        if ($mape <= 30) {
            return ['level' => 'Sedang', 'note' => 'Perkiraan cukup membantu, tetapi tetap bandingkan dengan kondisi lapangan.'];
        }

        return ['level' => 'Rendah', 'note' => 'Pola penjualan berfluktuasi; gunakan angka sebagai gambaran kasar.'];
    }

    private static function confidenceFromSilhouette(float $score): array
    {
        if ($score >= 0.5) {
            return ['level' => 'Tinggi', 'note' => 'Kelompok terpisah dengan jelas.'];
        }

        if ($score >= 0.25) {
            return ['level' => 'Sedang', 'note' => 'Kelompok cukup terpisah, tetapi ada menu di batas antar kelompok.'];
        }

        return ['level' => 'Rendah', 'note' => 'Kelompok saling berdekatan; anggap sebagai petunjuk awal.'];
    }

    private static function confidenceFromLift(float $lift): array
    {
        if ($lift >= 1.5) {
            return ['level' => 'Tinggi', 'note' => 'Keterkaitan antar menu kuat.'];
        }

        if ($lift >= 1.0) {
            return ['level' => 'Sedang', 'note' => 'Ada keterkaitan, tetapi tidak terlalu kuat.'];
        }

        return ['level' => 'Rendah', 'note' => 'Keterkaitan lemah; hati-hati menyimpulkan pola.'];
    }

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

    private static function topCluster(array $summary): array
    {
        $sorted = $summary;
        usort($sorted, fn (array $a, array $b): int => (float) ($b['Rata-rata Jumlah Penjualan'] ?? $b['Rata-rata Jumlah Penggunaan'] ?? 0)
            <=> (float) ($a['Rata-rata Jumlah Penjualan'] ?? $a['Rata-rata Jumlah Penggunaan'] ?? 0));

        return $sorted[0] ?? [];
    }

    private static function clusterMembers(array $rows, int $clusterId, string $nameKey): array
    {
        return collect($rows)
            ->filter(fn (array $row): bool => (int) ($row['Klaster'] ?? -1) === $clusterId)
            ->map(fn (array $row): string => (string) ($row[$nameKey] ?? '-'))
            ->values()
            ->all();
    }

    private static function forecastDetails(array $predictions, string $nameKey, string $unit, bool $hasHorizon): array
    {
        $field = $hasHorizon ? 'forecast_7d' : 'total_forecast';
        $rows = self::topByMany($predictions, $field, 5);

        return [[
            'title' => $hasHorizon ? 'Prakiraan menu teratas (7 hari)' : 'Prakiraan menu teratas',
            'rows' => array_map(fn (array $row): array => [
                'label' => (string) ($row[$nameKey] ?? '-'),
                'value' => self::num($row[$field] ?? 0).' '.($row['satuan'] ?? $unit),
            ], $rows),
        ]];
    }

    private static function clusterDetails(array $labels, array $rows, string $nameKey, string $valueKey, string $unit): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $clusterId = (int) ($row['Klaster'] ?? -1);
            $grouped[$clusterId][] = (string) ($row[$nameKey] ?? '-');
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

    private static function associationDetails(array $rules): array
    {
        return [[
            'title' => 'Pasangan menu teratas',
            'rows' => array_map(fn (array $rule): array => [
                'label' => ($rule['menu_pertama'] ?? '-').' → '.($rule['menu_kedua'] ?? '-'),
                'value' => 'peluang '.self::pct($rule['confidence'] ?? 0)
                    .', lift '.number_format((float) ($rule['lift'] ?? 0), 2, ',', '.'),
            ], array_slice($rules, 0, 5)),
        ]];
    }

    private static function num(float|int|string $value): string
    {
        return Formatter::number((float) $value, 0);
    }

    private static function pct(float|int|string $ratio): string
    {
        return Formatter::percent((float) $ratio);
    }
}
