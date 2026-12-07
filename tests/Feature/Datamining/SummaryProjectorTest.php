<?php

namespace Tests\Feature\Datamining;

use App\Support\Datamining\Summary\AssociationSummary;
use App\Support\Datamining\Summary\IngredientClusteringSummary;
use App\Support\Datamining\Summary\IngredientPredictionSummary;
use App\Support\Datamining\Summary\MenuClusteringSummary;
use App\Support\Datamining\Summary\MenuPredictionSummary;
use App\Support\Datamining\Summary\SummaryProjector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class SummaryProjectorTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function typeFixtures(): array
    {
        return [
            'association' => ['association', DataminingPayloadFixtures::association(), 'Kombinasi Menu yang Sering Dibeli'],
            'clustering-menu' => ['clustering', DataminingPayloadFixtures::menuClustering(), 'Pengelompokan Menu'],
            'clustering-bahan-baku' => ['clustering-bahan-baku', DataminingPayloadFixtures::ingredientClustering(), 'Pengelompokan Bahan Baku'],
            'prediction-menu' => ['prediction', DataminingPayloadFixtures::menuPrediction(), 'Prakiraan Penjualan Menu'],
            'prediction-bahan-baku' => ['prediction-bahan-baku', DataminingPayloadFixtures::ingredientPrediction(), 'Prakiraan Pemakaian Bahan Baku'],
        ];
    }

    #[DataProvider('typeFixtures')]
    public function test_projector_returns_type_specific_summary(string $type, array $payload, string $title): void
    {
        $summary = SummaryProjector::project($type, $payload['summary'], $payload['tables']);

        $this->assertSame($title, $summary['title']);
        $this->assertNotSame('', $summary['headline']);
        $this->assertArrayHasKey('level', $summary['confidence']);
        $this->assertSame(['title', 'headline', 'metrics', 'meaning', 'confidence', 'caveats', 'details'], array_keys($summary));
    }

    public function test_plan_aliases_use_the_same_projector(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();

        $this->assertSame(
            SummaryProjector::project('prediction', $payload['summary'], $payload['tables']),
            SummaryProjector::project('prediction-menu', $payload['summary'], $payload['tables']),
        );
    }

    public function test_unknown_type_is_unsupported_without_fallback(): void
    {
        $payload = DataminingPayloadFixtures::legacyV1();

        $summary = SummaryProjector::project('legacy', [], $payload);

        $this->assertSame('Ringkasan Bisnis', $summary['title']);
        $this->assertStringContainsString('tidak didukung', $summary['headline']);
        $this->assertSame([], $summary['metrics']);
        $this->assertSame([], $summary['details']);
    }

    public function test_each_extracted_builder_handles_its_own_fixture(): void
    {
        $cases = [
            [MenuPredictionSummary::class, DataminingPayloadFixtures::menuPrediction(), 'Prakiraan Penjualan Menu'],
            [IngredientPredictionSummary::class, DataminingPayloadFixtures::ingredientPrediction(), 'Prakiraan Pemakaian Bahan Baku'],
            [MenuClusteringSummary::class, DataminingPayloadFixtures::menuClustering(), 'Pengelompokan Menu'],
            [IngredientClusteringSummary::class, DataminingPayloadFixtures::ingredientClustering(), 'Pengelompokan Bahan Baku'],
            [AssociationSummary::class, DataminingPayloadFixtures::association(), 'Kombinasi Menu yang Sering Dibeli'],
        ];

        foreach ($cases as [$builder, $payload, $title]) {
            $summary = $builder::build($payload['summary'], $payload['tables']);

            $this->assertSame($title, $summary['title'], $builder);
        }
    }
}
