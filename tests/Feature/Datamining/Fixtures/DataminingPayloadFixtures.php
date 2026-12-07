<?php

namespace Tests\Feature\Datamining\Fixtures;

/**
 * Fixture payload v2 kanonis, satu per tipe run.
 *
 * Fixture ini adalah kontrak bersama untuk test payload, summary, size, dan
 * chart spec. Nilai summary mengikuti matriks §6.11: key yang tidak berlaku
 * tetap ada dengan nilai null.
 */
final class DataminingPayloadFixtures
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     * @param  array<string, mixed>  $charts
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    public static function make(array $summary, array $tables, array $charts, array $warnings = []): array
    {
        return [
            'payload_schema_version' => 2,
            'summary' => $summary,
            'tables' => $tables,
            'charts' => $charts,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function association(): array
    {
        return self::make(
            [
                'total_menu' => 2,
                'total_ingredients' => 2,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => 1,
                'total_transactions' => 100,
                'horizon_days' => null,
            ],
            [
                'rules' => [[
                    'menu_pertama' => 'Kopi',
                    'menu_kedua' => 'Roti',
                    'support' => 0.1,
                    'confidence' => 0.4,
                    'lift' => 1.8,
                ]],
                'freq_1_itemsets' => [
                    ['item' => 'Kopi', 'frequency' => 10],
                    ['item' => 'Roti', 'frequency' => 8],
                ],
                'freq_2_itemsets' => [],
                'preprocessing_logs' => [
                    ['tahap' => 'Transaksi', 'detail' => '100 transaksi dibaca'],
                ],
            ],
            [
                'frequent_items' => self::chart('bar', ['Kopi', 'Roti'], [
                    ['label' => 'Frekuensi', 'data' => [10, 8]],
                ]),
            ],
            ['Ambang minimum: support 0,01; confidence 0,2.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function menuClustering(): array
    {
        return self::make(
            [
                'total_menu' => 2,
                'total_ingredients' => null,
                'best_k' => 2,
                'silhouette_score' => 0.61,
                'total_rules' => null,
                'total_transactions' => 80,
                'horizon_days' => null,
            ],
            [
                'table_rows' => [
                    ['Nama Item' => 'Kopi', 'Klaster' => 1, 'Total_Jumlah' => 100.0],
                    ['Nama Item' => 'Roti', 'Klaster' => 0, 'Total_Jumlah' => 20.0],
                ],
                'cluster_summary' => [
                    ['Klaster' => 0, 'Rata-rata Jumlah Penjualan' => 10.0],
                    ['Klaster' => 1, 'Rata-rata Jumlah Penjualan' => 50.0],
                ],
                'kategorisasi_rows' => [
                    ['Kategori' => 'Paling Laris', 'Jumlah Item' => 1],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Normalisasi', 'detail' => '2 menu disiapkan'],
                ],
            ],
            [
                'cluster_sizes' => self::chart('bar', ['Paling Laris', 'Laris'], [
                    ['label' => 'Jumlah menu', 'data' => [1, 1]],
                ]),
            ],
            ['K Optimal dipilih dari silhouette score tertinggi.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function ingredientClustering(): array
    {
        return self::make(
            [
                'total_menu' => null,
                'total_ingredients' => 2,
                'best_k' => 2,
                'silhouette_score' => 0.2,
                'total_rules' => null,
                'total_transactions' => 60,
                'horizon_days' => null,
            ],
            [
                'table_rows' => [
                    ['Nama Bahan Baku' => 'Susu', 'Klaster' => 1, 'Total Penggunaan' => 300.0],
                    ['Nama Bahan Baku' => 'Gula', 'Klaster' => 0, 'Total Penggunaan' => 100.0],
                ],
                'rata_rata_table' => [
                    ['Klaster' => 0, 'Rata-rata Jumlah Penggunaan' => 10.0],
                    ['Klaster' => 1, 'Rata-rata Jumlah Penggunaan' => 30.0],
                ],
                'clusters' => [
                    ['Klaster' => 1, 'Label' => 'Pemakaian Tertinggi'],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Agregasi', 'detail' => '2 bahan baku dihitung'],
                ],
            ],
            [
                'cluster_sizes' => self::chart('bar', ['Pemakaian Tertinggi', 'Pemakaian Tinggi'], [
                    ['label' => 'Jumlah bahan', 'data' => [1, 1]],
                ]),
            ],
            ['Kelompok bergantung pada rentang tanggal yang dipilih.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function menuPrediction(): array
    {
        return self::make(
            [
                'total_menu' => 2,
                'total_ingredients' => null,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => null,
                'total_transactions' => 120,
                'horizon_days' => 7,
            ],
            [
                'predictions' => [
                    [
                        'nama_menu' => 'Kopi',
                        'total_forecast' => 10.0,
                        'forecast_7d' => 35.0,
                        'forecast_30d' => 150.0,
                        'mape' => 9.0,
                        'satuan' => 'unit',
                    ],
                    [
                        'nama_menu' => 'Roti',
                        'total_forecast' => 5.0,
                        'forecast_7d' => 20.0,
                        'forecast_30d' => 90.0,
                        'mape' => 11.0,
                        'satuan' => 'unit',
                    ],
                ],
                'summary_table' => [
                    ['nama_menu' => 'Kopi', 'total_forecast' => 10.0, 'mape' => 9.0, 'model' => 'Prophet'],
                    ['nama_menu' => 'Roti', 'total_forecast' => 5.0, 'mape' => 11.0, 'model' => 'Prophet'],
                ],
                'feature_importance' => [
                    ['item' => 'Kopi', 'Weekday' => 2.0, 'Weekend' => 4.0],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Training', 'detail' => '2 menu dilatih'],
                ],
            ],
            [
                'forecast_all' => self::chart('line', ['2026-11-01', '2026-11-02'], [
                    ['label' => 'Kopi', 'data' => [10, 12], 'unit' => 'unit'],
                    ['label' => 'Roti', 'data' => [5, 6], 'unit' => 'unit'],
                ]),
                'feature_importance' => self::chart('bar', ['Kopi', 'Roti'], [
                    ['label' => 'Skor', 'data' => [4.0, 2.0]],
                ]),
            ],
            ['Angka adalah perkiraan dari pola historis.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function ingredientPrediction(): array
    {
        return self::make(
            [
                'total_menu' => null,
                'total_ingredients' => 2,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => null,
                'total_transactions' => 90,
                'horizon_days' => 7,
            ],
            [
                'predictions' => [
                    [
                        'nama_bahan_baku' => 'Susu',
                        'satuan' => 'ml',
                        'total_forecast' => 100.0,
                        'forecast_7d' => 400.0,
                        'forecast_30d' => 1600.0,
                        'mape' => 20.0,
                    ],
                    [
                        'nama_bahan_baku' => 'Gula',
                        'satuan' => 'gram',
                        'total_forecast' => 50.0,
                        'forecast_7d' => 200.0,
                        'forecast_30d' => 800.0,
                        'mape' => 30.0,
                    ],
                ],
                'summary_table' => [
                    ['nama_bahan_baku' => 'Susu', 'total_forecast' => 100.0, 'mape' => 20.0],
                    ['nama_bahan_baku' => 'Gula', 'total_forecast' => 50.0, 'mape' => 10.0],
                ],
                'feature_importance' => [
                    ['item' => 'Susu', 'Weekday' => 3.0, 'Weekend' => 4.0],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Training', 'detail' => '2 bahan dilatih'],
                ],
            ],
            [
                'forecast_ingredients' => self::chart('line', ['2026-11-01', '2026-11-02'], [
                    ['label' => 'Susu', 'data' => [60, 65], 'unit' => 'ml'],
                    ['label' => 'Gula', 'data' => [30, 32], 'unit' => 'gram'],
                ]),
            ],
            ['Stok opname tetap perlu dilakukan sebelum belanja.'],
        );
    }

    /**
     * Chart all_items dengan 44 series. Default kontrak harus dipecah menjadi
     * chart <=20 series sebelum disimpan/dirender.
     *
     * @return array<string, mixed>
     */
    public static function allItems44(): array
    {
        $labels = ['2026-11-01', '2026-11-02', '2026-11-03'];
        $datasets = [];

        for ($i = 1; $i <= 44; $i++) {
            $datasets[] = [
                'label' => 'Bahan '.$i,
                'data' => [$i, $i + 1, $i + 2],
                'unit' => 'gram',
            ];
        }

        $payload = self::ingredientPrediction();
        $payload['charts'] = [
            'all_items' => self::chart('line', $labels, $datasets, ['responsive' => true]),
        ];
        $payload['warnings'] = ['all_items default dipecah per panel <=20 series.'];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public static function legacyV1(): array
    {
        return [
            'status' => 'success',
            'total_menu' => 2,
            'horizon_days' => 7,
            'predictions' => [
                [
                    'nama_menu' => 'Kopi',
                    'total_forecast' => 10.0,
                    'forecast_7d' => 35.0,
                    'forecast_30d' => 150.0,
                    'mape' => 9.0,
                ],
            ],
            'summary_table' => [
                ['nama_menu' => 'Kopi', 'total_forecast' => 10.0],
            ],
            'preprocessing_logs' => [
                ['tahap' => 'Training', 'detail' => '1 menu dilatih'],
            ],
        ];
    }

    /**
     * @param  array<int, string|int|float>  $labels
     * @param  array<int, array<string, mixed>>  $datasets
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function chart(string $type, array $labels, array $datasets, array $options = ['responsive' => true]): array
    {
        return [
            'type' => $type,
            'labels' => array_values($labels),
            'datasets' => array_values($datasets),
            'options' => $options,
        ];
    }
}
