<?php

namespace Tests\Unit\Support;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use App\Support\DataminingSummary;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingSummaryTest extends TestCase
{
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

    private function makeRun(string $type, array $payload): DataminingRun
    {
        return new DataminingRun([
            'type' => $type,
            'status' => 'completed',
            'payload' => $payload,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $metrics
     * @return array<int, string>
     */
    private function metricLabels(array $metrics): array
    {
        return array_values(array_column($metrics, 'label'));
    }

    public function test_menu_prediction_summary_reads_canonical_summary_and_tables(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'prediction',
            DataminingPayloadFixtures::menuPrediction(),
        ));

        $labels = $this->metricLabels($summary['metrics']);

        $this->assertSame('Prakiraan Penjualan Menu', $summary['title']);
        $this->assertContains('Perkiraan 7 Hari', $labels);
        $this->assertContains('Perkiraan 30 Hari', $labels);
        $this->assertContains('Menu Diprediksi', $labels);
        $this->assertContains('Menu Teratas', $labels);
        $this->assertStringContainsString('Kopi', $summary['headline']);
        $this->assertNotEmpty($summary['meaning']);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
        $this->assertSame('Prakiraan menu teratas (7 hari)', $summary['details'][0]['title']);
    }

    public function test_ingredient_prediction_summary_reads_canonical_tables(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'prediction-bahan-baku',
            DataminingPayloadFixtures::ingredientPrediction(),
        ));

        $labels = $this->metricLabels($summary['metrics']);

        $this->assertSame('Prakiraan Pemakaian Bahan Baku', $summary['title']);
        $this->assertContains('Perkiraan Pemakaian 7 Hari', $labels);
        $this->assertContains('Perkiraan Pemakaian 30 Hari', $labels);
        $this->assertContains('Bahan Diprediksi', $labels);
        $this->assertContains('Paling Dibutuhkan', $labels);
        $this->assertStringContainsString('Siapkan bahan', implode(' ', $summary['meaning']));
        $this->assertSame('Sedang', $summary['confidence']['level']);
    }

    public function test_menu_clustering_summary_names_the_top_cluster(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'clustering',
            DataminingPayloadFixtures::menuClustering(),
        ));

        $this->assertSame('Pengelompokan Menu', $summary['title']);
        $this->assertStringContainsString('Paling Laris', $summary['headline']);
        $this->assertContains('Jumlah Menu', $this->metricLabels($summary['metrics']));
        $this->assertContains('Jumlah Klaster', $this->metricLabels($summary['metrics']));
        $this->assertSame('Tinggi', $summary['confidence']['level']);
        $this->assertNotEmpty($summary['details']);
    }

    public function test_ingredient_clustering_summary_is_supported(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'clustering-bahan-baku',
            DataminingPayloadFixtures::ingredientClustering(),
        ));

        $this->assertSame('Pengelompokan Bahan Baku', $summary['title']);
        $this->assertStringContainsString('Pemakaian Tertinggi', $summary['headline']);
        $this->assertContains('Jumlah Bahan', $this->metricLabels($summary['metrics']));
        $this->assertContains('Bahan Intensif', $this->metricLabels($summary['metrics']));
        $this->assertSame('Rendah', $summary['confidence']['level']);
    }

    public function test_association_summary_uses_plain_language(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'association',
            DataminingPayloadFixtures::association(),
        ));

        $this->assertStringContainsString('Jika pelanggan membeli', $summary['meaning'][0]);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
        $this->assertContains('Jumlah Transaksi', $this->metricLabels($summary['metrics']));
        $this->assertContains('Pasangan Ditemukan', $this->metricLabels($summary['metrics']));
        $this->assertNotEmpty($summary['details']);
    }

    public function test_null_summary_keys_are_skipped_not_rendered_as_zero(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'prediction',
            DataminingPayloadFixtures::menuPrediction(),
        ));

        $labels = $this->metricLabels($summary['metrics']);

        $this->assertNotContains('Jumlah Bahan Baku', $labels);
        $this->assertNotContains('K Optimal', $labels);
        $this->assertNotContains('Silhouette Score', $labels);
        $this->assertNotContains('Jumlah Rules', $labels);
        $this->assertNotContains('0', array_column($summary['metrics'], 'value'));
    }

    public function test_prediction_without_mape_does_not_claim_high_confidence(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();

        foreach ($payload['tables']['predictions'] as $index => $row) {
            unset($payload['tables']['predictions'][$index]['mape']);
        }

        $summary = DataminingSummary::for($this->makeRun('prediction', $payload));

        $this->assertSame('-', $summary['confidence']['level']);
        $this->assertStringContainsString('tidak tersedia', $summary['confidence']['note']);
    }

    public function test_legacy_v1_payload_is_not_read_or_used_as_fallback(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'prediction',
            DataminingPayloadFixtures::legacyV1(),
        ));

        $this->assertSame([], $summary['metrics']);
        $this->assertSame([], $summary['details']);
        $this->assertStringContainsString('tidak didukung', $summary['headline']);
        $this->assertStringContainsString('Hanya payload v2', implode(' ', $summary['meaning']));
        $this->assertStringNotContainsString('Kopi', implode(' ', $summary['meaning']));
    }
}
