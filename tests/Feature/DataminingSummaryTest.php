<?php

namespace Tests\Feature;

use App\Models\DataminingRun;
use App\Support\DataminingSummary;
use Tests\TestCase;

class DataminingSummaryTest extends TestCase
{
    private function makeRun(string $type, array $payload): DataminingRun
    {
        return new DataminingRun([
            'type' => $type,
            'status' => 'completed',
            'payload' => $payload,
        ]);
    }

    public function test_menu_prediction_summary_is_business_first(): void
    {
        $summary = DataminingSummary::for($this->makeRun('prediction', [
            'total_menu' => 2,
            'predictions' => [
                ['nama_menu' => 'Kopi', 'total_forecast' => 10.0, 'forecast_7d' => 35.0, 'forecast_30d' => 150.0, 'mape' => 9.0],
                ['nama_menu' => 'Roti', 'total_forecast' => 5.0, 'forecast_7d' => 20.0, 'forecast_30d' => 90.0, 'mape' => 11.0],
            ],
            'feature_importance' => [['item' => 'Kopi', 'Weekday' => 2.0, 'Weekend' => 4.0]],
        ]));

        $labels = array_column($summary['metrics'], 'label');
        $this->assertContains('Perkiraan 7 Hari', $labels);
        $this->assertNotEmpty($summary['meaning']);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
        $this->assertNotEmpty($summary['details']);
    }

    public function test_menu_clustering_summary_names_the_top_cluster(): void
    {
        $summary = DataminingSummary::for($this->makeRun('clustering', [
            'best_k' => 2,
            'silhouette_score' => 0.61,
            'cluster_summary' => [
                ['Klaster' => 0, 'Rata-rata Jumlah Penjualan' => 10.0],
                ['Klaster' => 1, 'Rata-rata Jumlah Penjualan' => 50.0],
            ],
            'table_rows' => [
                ['Nama Item' => 'Kopi', 'Klaster' => 1, 'Total_Jumlah' => 100.0],
                ['Nama Item' => 'Roti', 'Klaster' => 0, 'Total_Jumlah' => 20.0],
            ],
        ]));

        $this->assertSame('Pengelompokan Menu', $summary['title']);
        $this->assertStringContainsString('Paling Laris', $summary['headline']);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
    }

    public function test_association_summary_uses_plain_language(): void
    {
        $summary = DataminingSummary::for($this->makeRun('association', [
            'total_transactions' => 100,
            'rules' => [[
                'menu_pertama' => 'Kopi',
                'menu_kedua' => 'Roti',
                'support' => 0.1,
                'confidence' => 0.4,
                'lift' => 1.8,
            ]],
        ]));

        $this->assertStringContainsString('Jika pelanggan membeli', $summary['meaning'][0]);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
    }

    public function test_ingredient_prediction_summary_recommends_restock(): void
    {
        $summary = DataminingSummary::for($this->makeRun('prediction-bahan-baku', [
            'predictions' => [[
                'nama_bahan_baku' => 'Susu',
                'satuan' => 'ml',
                'total_forecast' => 100.0,
                'forecast_7d' => 400.0,
                'forecast_30d' => 1600.0,
                'mape' => 20.0,
            ]],
        ]));

        $this->assertStringContainsString('Siapkan bahan', implode(' ', $summary['meaning']));
        $this->assertSame('Sedang', $summary['confidence']['level']);
    }

    public function test_ingredient_clustering_summary_is_supported(): void
    {
        $summary = DataminingSummary::for($this->makeRun('clustering-bahan-baku', [
            'best_k' => 2,
            'silhouette_score' => 0.2,
            'rata_rata_table' => [
                ['Klaster' => 0, 'Rata-rata Jumlah Penggunaan' => 10.0],
                ['Klaster' => 1, 'Rata-rata Jumlah Penggunaan' => 30.0],
            ],
            'table_rows' => [
                ['Nama Bahan Baku' => 'Susu', 'Klaster' => 1, 'Total Penggunaan' => 300.0],
                ['Nama Bahan Baku' => 'Gula', 'Klaster' => 0, 'Total Penggunaan' => 100.0],
            ],
        ]));

        $this->assertSame('Pengelompokan Bahan Baku', $summary['title']);
        $this->assertStringContainsString('Pemakaian Tertinggi', $summary['headline']);
        $this->assertSame('Rendah', $summary['confidence']['level']);
    }
}
