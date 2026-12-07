<?php

namespace Tests\Feature;

use App\Models\DataminingRun;
use App\Support\DataminingSummary;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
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
        $summary = DataminingSummary::for($this->makeRun(
            'prediction',
            DataminingPayloadFixtures::menuPrediction(),
        ));

        $labels = array_column($summary['metrics'], 'label');
        $this->assertContains('Perkiraan 7 Hari', $labels);
        $this->assertNotEmpty($summary['meaning']);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
        $this->assertNotEmpty($summary['details']);
    }

    public function test_menu_clustering_summary_names_the_top_cluster(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'clustering',
            DataminingPayloadFixtures::menuClustering(),
        ));

        $this->assertSame('Pengelompokan Menu', $summary['title']);
        $this->assertStringContainsString('Paling Laris', $summary['headline']);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
    }

    public function test_association_summary_uses_plain_language(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'association',
            DataminingPayloadFixtures::association(),
        ));

        $this->assertStringContainsString('Jika pelanggan membeli', $summary['meaning'][0]);
        $this->assertSame('Tinggi', $summary['confidence']['level']);
    }

    public function test_ingredient_prediction_summary_recommends_restock(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'prediction-bahan-baku',
            DataminingPayloadFixtures::ingredientPrediction(),
        ));

        $this->assertStringContainsString('Siapkan bahan', implode(' ', $summary['meaning']));
        $this->assertSame('Sedang', $summary['confidence']['level']);
    }

    public function test_ingredient_clustering_summary_is_supported(): void
    {
        $summary = DataminingSummary::for($this->makeRun(
            'clustering-bahan-baku',
            DataminingPayloadFixtures::ingredientClustering(),
        ));

        $this->assertSame('Pengelompokan Bahan Baku', $summary['title']);
        $this->assertStringContainsString('Pemakaian Tertinggi', $summary['headline']);
        $this->assertSame('Rendah', $summary['confidence']['level']);
    }
}
