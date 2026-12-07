<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use App\Support\DataminingSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingSummaryWidgetContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: array<int, string>, 4: array<int, string>}>
     */
    public static function fixtures(): array
    {
        return [
            'association' => [
                'association',
                DataminingPayloadFixtures::association(),
                'Kombinasi Menu yang Sering Dibeli',
                ['Jumlah Transaksi', 'Pasangan Ditemukan', 'Pasangan Terkuat', 'Peluang Gabungan'],
                ['K Optimal', 'Silhouette Score', 'Jumlah Bahan Baku'],
            ],
            'clustering-menu' => [
                'clustering',
                DataminingPayloadFixtures::menuClustering(),
                'Pengelompokan Menu',
                ['Jumlah Menu', 'Jumlah Klaster', 'Klaster Teratas', 'Isi Klaster Teratas'],
                ['Jumlah Bahan Baku', 'Jumlah Rules'],
            ],
            'clustering-bahan-baku' => [
                'clustering-bahan-baku',
                DataminingPayloadFixtures::ingredientClustering(),
                'Pengelompokan Bahan Baku',
                ['Jumlah Bahan', 'Jumlah Klaster', 'Pemakaian Tertinggi', 'Bahan Intensif'],
                ['Jumlah Menu', 'Jumlah Rules'],
            ],
            'prediction-menu' => [
                'prediction',
                DataminingPayloadFixtures::menuPrediction(),
                'Prakiraan Penjualan Menu',
                ['Perkiraan 7 Hari', 'Perkiraan 30 Hari', 'Menu Diprediksi', 'Menu Teratas'],
                ['K Optimal', 'Silhouette Score', 'Jumlah Rules', 'Jumlah Bahan Baku'],
            ],
            'prediction-bahan-baku' => [
                'prediction-bahan-baku',
                DataminingPayloadFixtures::ingredientPrediction(),
                'Prakiraan Pemakaian Bahan Baku',
                ['Perkiraan Pemakaian 7 Hari', 'Perkiraan Pemakaian 30 Hari', 'Bahan Diprediksi', 'Paling Dibutuhkan'],
                ['K Optimal', 'Silhouette Score', 'Jumlah Rules', 'Jumlah Menu'],
            ],
        ];
    }

    public function test_each_run_type_exposes_summary_and_tables_for_widgets(): void
    {
        foreach (self::fixtures() as $name => [$type, $fixture, $title, $expectedMetrics]) {
            $run = DataminingRun::create([
                'type' => $type,
                'status' => 'completed',
                'parameters' => ['date_from' => '2026-11-01', 'date_to' => '2026-11-07'],
                'payload' => $fixture,
            ]);

            $payload = DataminingPayload::payload($run->id);
            $summary = DataminingSummary::for($run);

            $this->assertSame(2, $payload['payload_schema_version'], $name);
            $this->assertSame(
                ['payload_schema_version', 'summary', 'tables', 'charts', 'warnings'],
                array_keys($payload),
                $name,
            );
            $this->assertSame(
                ['total_menu', 'total_ingredients', 'best_k', 'silhouette_score', 'total_rules', 'total_transactions', 'horizon_days'],
                array_keys($payload['summary']),
                $name,
            );

            foreach ($payload['tables'] as $tableName => $rows) {
                $this->assertIsString($tableName);
                $this->assertIsArray($rows);
            }

            foreach ($payload['charts'] as $chartName => $chart) {
                $this->assertIsString($chartName);
                $this->assertSame(['type', 'labels', 'datasets', 'options'], array_keys($chart), $name.' '.$chartName);
            }

            $this->assertSame($title, $summary['title'], $name);
            $this->assertNotEmpty($summary['headline'], $name);
            $this->assertNotEmpty($summary['metrics'], $name);

            $labels = array_column($summary['metrics'], 'label');

            foreach ($expectedMetrics as $metric) {
                $this->assertContains($metric, $labels, $name.' harus punya metrik '.$metric);
            }

            foreach ($summary['metrics'] as $metric) {
                $this->assertArrayHasKey('label', $metric);
                $this->assertArrayHasKey('value', $metric);
                $this->assertArrayHasKey('description', $metric);
                $this->assertNotSame('', $metric['label']);
            }
        }
    }

    public function test_non_applicable_summary_keys_are_null_and_not_rendered_as_zero(): void
    {
        $nullKeys = [
            'association' => ['best_k', 'silhouette_score', 'horizon_days'],
            'clustering' => ['total_ingredients', 'total_rules', 'horizon_days'],
            'clustering-bahan-baku' => ['total_menu', 'total_rules', 'horizon_days'],
            'prediction' => ['total_ingredients', 'best_k', 'silhouette_score', 'total_rules'],
            'prediction-bahan-baku' => ['total_menu', 'best_k', 'silhouette_score', 'total_rules'],
        ];

        foreach (self::fixtures() as $name => [$type, $fixture, $_title, $_metrics, $absentLabels]) {
            $run = DataminingRun::create([
                'type' => $type,
                'status' => 'completed',
                'payload' => $fixture,
            ]);

            $canonicalSummary = DataminingPayload::summary($run);

            foreach ($nullKeys[$type] as $key) {
                $this->assertArrayHasKey($key, $canonicalSummary, $name);
                $this->assertNull($canonicalSummary[$key], $name.'.'.$key);
            }

            $labels = array_column(DataminingSummary::for($run)['metrics'], 'label');

            foreach ($absentLabels as $label) {
                $this->assertNotContains($label, $labels, $name.' tidak boleh merender metrik null '.$label);
            }
        }
    }

    public function test_prediction_horizon_comes_from_canonical_summary(): void
    {
        foreach (['prediction', 'prediction-bahan-baku'] as $type) {
            $fixture = $type === 'prediction'
                ? DataminingPayloadFixtures::menuPrediction()
                : DataminingPayloadFixtures::ingredientPrediction();

            $run = DataminingRun::create([
                'type' => $type,
                'status' => 'completed',
                'payload' => $fixture,
            ]);

            $this->assertSame(7, DataminingPayload::summary($run)['horizon_days']);
            $this->assertArrayNotHasKey('horizon_days', $run->payload);
        }
    }
}
