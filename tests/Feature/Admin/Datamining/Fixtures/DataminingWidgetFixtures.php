<?php

namespace Tests\Feature\Admin\Datamining\Fixtures;

/**
 * Fixture payload v2 kanonis untuk render 22 widget mining.
 *
 * Semua data berasal dari `summary`/`tables`/`charts`; tidak ada key v1 dan
 * tidak ada file/gambar chart.
 */
final class DataminingWidgetFixtures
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
                'total_menu' => 3,
                'total_ingredients' => 2,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => 2,
                'total_transactions' => 100,
                'horizon_days' => null,
            ],
            [
                'rules' => [
                    [
                        'menu_pertama' => 'Kopi',
                        'menu_kedua' => 'Roti',
                        'support' => 0.2,
                        'confidence' => 0.5,
                        'lift' => 2.4,
                    ],
                    [
                        'menu_pertama' => 'Teh',
                        'menu_kedua' => 'Gula',
                        'support' => 0.1,
                        'confidence' => 0.4,
                        'lift' => 1.6,
                    ],
                ],
                'freq_1_itemsets' => [
                    ['item' => 'Kopi', 'jumlah_kemunculan' => 10, 'support' => 0.5],
                    ['item' => 'Roti', 'jumlah_kemunculan' => 8, 'support' => 0.4],
                ],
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
                'total_menu' => 3,
                'total_ingredients' => null,
                'best_k' => 2,
                'silhouette_score' => 0.62,
                'total_rules' => null,
                'total_transactions' => 90,
                'horizon_days' => null,
            ],
            [
                'table_rows' => [
                    ['Nama Item' => 'Kopi', 'Klaster' => 1, 'Total_Jumlah' => 100.0, 'Total_Keuntungan' => 500000.0],
                    ['Nama Item' => 'Roti', 'Klaster' => 0, 'Total_Jumlah' => 20.0, 'Total_Keuntungan' => 150000.0],
                ],
                'cluster_summary' => [
                    ['Klaster' => 0, 'Rata-rata Jumlah Penjualan' => 10.0],
                    ['Klaster' => 1, 'Rata-rata Jumlah Penjualan' => 50.0],
                ],
                'kategorisasi_rows' => [
                    ['Nama Item' => 'Kopi', 'Kategori' => 'Paling Laris', 'Klaster' => 1, 'Total_Jumlah' => 100, 'Total_Keuntungan' => 500000],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Normalisasi', 'detail' => '3 menu disiapkan'],
                ],
            ],
            [
                'cluster_sizes' => self::chart('bar', ['Paling Laris', 'Laris'], [
                    ['label' => 'Jumlah menu', 'data' => [1, 2]],
                ]),
                'elbow' => self::chart('line', ['1', '2', '3'], [
                    ['label' => 'Inertia', 'data' => [12.5, 8.25, 5.5]],
                ]),
                'silhouette_curve' => self::chart('line', ['1', '2', '3'], [
                    ['label' => 'Silhouette Score', 'data' => [0.31, 0.62, 0.48]],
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
                'total_ingredients' => 3,
                'best_k' => 2,
                'silhouette_score' => 0.24,
                'total_rules' => null,
                'total_transactions' => 60,
                'horizon_days' => null,
            ],
            [
                'table_rows' => [
                    ['Nama Bahan Baku' => 'Susu', 'Satuan' => 'ml', 'Klaster' => 1, 'Total Penggunaan' => 300.0],
                    ['Nama Bahan Baku' => 'Gula', 'Satuan' => 'gram', 'Klaster' => 0, 'Total Penggunaan' => 100.0],
                ],
                'rata_rata_table' => [
                    ['Klaster' => 0, 'Rata-rata Jumlah Penggunaan' => 10.0],
                    ['Klaster' => 1, 'Rata-rata Jumlah Penggunaan' => 30.0],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Agregasi', 'detail' => '3 bahan baku dihitung'],
                ],
            ],
            [
                'cluster_sizes' => self::chart('bar', ['Pemakaian Tertinggi', 'Pemakaian Tinggi'], [
                    ['label' => 'Jumlah bahan', 'data' => [1, 2]],
                ]),
                'elbow' => self::chart('line', ['1', '2', '3'], [
                    ['label' => 'Inertia', 'data' => [9.5, 6.25, 4.5]],
                ]),
                'silhouette_curve' => self::chart('line', ['1', '2', '3'], [
                    ['label' => 'Silhouette Score', 'data' => [0.14, 0.24, 0.2]],
                ]),
            ],
            ['Kelompok bergantung pada rentang tanggal yang dipilih.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function menuPrediction(int $horizon = 7): array
    {
        return self::make(
            [
                'total_menu' => 2,
                'total_ingredients' => null,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => null,
                'total_transactions' => 120,
                'horizon_days' => $horizon,
            ],
            [
                'predictions' => [
                    ['nama_menu' => 'Kopi', 'total_forecast' => 10.0, 'forecast_7d' => 35.0, 'forecast_30d' => 150.0, 'mape' => 9.0, 'satuan' => 'unit'],
                    ['nama_menu' => 'Roti', 'total_forecast' => 5.0, 'forecast_7d' => 20.0, 'forecast_30d' => 90.0, 'mape' => 11.0, 'satuan' => 'unit'],
                ],
                'summary_table' => [
                    ['nama_menu' => 'Kopi', 'total_forecast' => 10.0, 'avg_per_day' => 1.43, 'mae' => 1.2, 'rmse' => 1.8, 'mape' => 9.0, 'smape' => 8.5, 'model' => 'Prophet'],
                    ['nama_menu' => 'Roti', 'total_forecast' => 5.0, 'avg_per_day' => 0.71, 'mae' => 0.8, 'rmse' => 1.1, 'mape' => 11.0, 'smape' => 10.0, 'model' => 'Prophet'],
                ],
                'feature_importance' => [
                    ['item' => 'Kopi', 'Weekday' => 2.0, 'Weekend' => 4.0],
                    ['item' => 'Roti', 'Weekday' => 1.0, 'Weekend' => 3.0],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Training', 'detail' => '2 menu dilatih'],
                ],
                'prediction_days' => [
                    ['nama' => 'Kopi', 'tanggal' => '2026-11-01', 'hari' => 'Sabtu', 'prediksi' => 10, 'batas_bawah' => 8, 'batas_atas' => 12],
                    ['nama' => 'Kopi', 'tanggal' => '2026-11-02', 'hari' => 'Minggu', 'prediksi' => 12, 'batas_bawah' => 9, 'batas_atas' => 15],
                ],
                'backtest' => [
                    ['items' => 2, 'evaluated' => 2, 'skipped' => 1, 'mae' => 1.2, 'rmse' => 1.8, 'mape' => 9.0, 'smape' => 8.5],
                ],
            ],
            [
                'forecast_all' => self::chart('line', ['2026-11-01', '2026-11-02'], [
                    ['label' => 'Kopi', 'data' => [10, 12], 'unit' => 'unit'],
                    ['label' => 'Roti', 'data' => [5, 6], 'unit' => 'unit'],
                ], ['responsive' => true, 'plugins' => ['legend' => ['display' => false]], 'animation' => false]),
                'forecast_test' => self::chart('line', ['2026-10-01', '2026-10-02'], [
                    ['label' => 'Kopi', 'data' => [9, 11]],
                    ['label' => 'Roti', 'data' => [4, 5]],
                ]),
                'feature_importance' => self::chart('bar', ['Kopi', 'Roti'], [
                    ['label' => 'Weekday', 'data' => [2.0, 1.0]],
                    ['label' => 'Weekend', 'data' => [4.0, 3.0]],
                ]),
            ],
            ['Angka adalah perkiraan dari pola historis.'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function ingredientPrediction(int $horizon = 14): array
    {
        return self::make(
            [
                'total_menu' => null,
                'total_ingredients' => 2,
                'best_k' => null,
                'silhouette_score' => null,
                'total_rules' => null,
                'total_transactions' => 90,
                'horizon_days' => $horizon,
            ],
            [
                'predictions' => [
                    ['nama_bahan_baku' => 'Susu', 'satuan' => 'ml', 'total_forecast' => 100.0, 'forecast_7d' => 400.0, 'forecast_30d' => 1600.0, 'mape' => 20.0],
                    ['nama_bahan_baku' => 'Gula', 'satuan' => 'gram', 'total_forecast' => 50.0, 'forecast_7d' => 200.0, 'forecast_30d' => 800.0, 'mape' => 30.0],
                ],
                'summary_table' => [
                    ['nama_bahan_baku' => 'Susu', 'satuan' => 'ml', 'total_forecast' => 100.0, 'avg_per_day' => 7.14, 'mae' => 3.0, 'rmse' => 4.2, 'mape' => 20.0, 'smape' => 18.0, 'model' => 'Prophet'],
                    ['nama_bahan_baku' => 'Gula', 'satuan' => 'gram', 'total_forecast' => 50.0, 'avg_per_day' => 3.57, 'mae' => 2.0, 'rmse' => 2.8, 'mape' => 10.0, 'smape' => 9.0, 'model' => 'Prophet'],
                ],
                'feature_importance' => [
                    ['item' => 'Susu', 'Weekday' => 3.0, 'Weekend' => 4.0],
                ],
                'preprocessing_logs' => [
                    ['tahap' => 'Training', 'detail' => '2 bahan dilatih'],
                ],
                'prediction_days' => [
                    ['nama' => 'Susu', 'tanggal' => '2026-11-01', 'hari' => 'Sabtu', 'prediksi' => 60, 'batas_bawah' => 55, 'batas_atas' => 65],
                ],
                'backtest' => [
                    ['items' => 2, 'evaluated' => 1, 'skipped' => 1, 'mae' => 2.5, 'rmse' => 3.1, 'mape' => 18.0, 'smape' => 17.0],
                ],
            ],
            [
                'forecast_ingredients' => self::chart('line', ['2026-11-01', '2026-11-02'], [
                    ['label' => 'Susu', 'data' => [60, 65], 'unit' => 'ml'],
                    ['label' => 'Gula', 'data' => [30, 32], 'unit' => 'gram'],
                ]),
                'feature_importance' => self::chart('bar', ['Susu'], [
                    ['label' => 'Weekday', 'data' => [3.0]],
                    ['label' => 'Weekend', 'data' => [4.0]],
                ]),
            ],
            ['Stok opname tetap perlu dilakukan sebelum belanja.'],
        );
    }

    /**
     * Chart all_items 44 series; DataminingPayload harus memecahnya menjadi
     * all_items_1..3 dengan maksimal 20 series per panel.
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
     * Payload v1 sengaja tidak valid untuk v2; renderer tidak boleh fallback.
     *
     * @return array<string, mixed>
     */
    public static function legacyV1(): array
    {
        return [
            'status' => 'success',
            'total_menu' => 2,
            'horizon_days' => 7,
            'predictions' => [
                ['nama_menu' => 'Kopi', 'total_forecast' => 10.0],
            ],
            'summary_table' => [
                ['nama_menu' => 'Kopi', 'total_forecast' => 10.0],
            ],
            'table_rows' => [
                ['Nama Item' => 'Kopi', 'Klaster' => 1],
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
