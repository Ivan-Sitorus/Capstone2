<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingPayloadTest extends TestCase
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

    private function assertRejected(callable $callback, ?string $messagePart = null): void
    {
        try {
            $callback();
        } catch (InvalidArgumentException $exception) {
            $this->addToAssertionCount(1);

            if ($messagePart !== null) {
                $this->assertStringContainsString($messagePart, $exception->getMessage());
            }

            return;
        } catch (AssertionFailedError $exception) {
            throw $exception;
        }

        $this->fail('Payload seharusnya ditolak oleh kontrak v2.');
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function canonicalFixtures(): array
    {
        return [
            'association' => ['association', DataminingPayloadFixtures::association()],
            'clustering-menu' => ['clustering', DataminingPayloadFixtures::menuClustering()],
            'clustering-bahan-baku' => ['clustering-bahan-baku', DataminingPayloadFixtures::ingredientClustering()],
            'prediction-menu' => ['prediction', DataminingPayloadFixtures::menuPrediction()],
            'prediction-bahan-baku' => ['prediction-bahan-baku', DataminingPayloadFixtures::ingredientPrediction()],
        ];
    }

    public function test_all_run_type_fixtures_are_canonical_v2(): void
    {
        foreach (self::canonicalFixtures() as [$type, $fixture]) {
            $payload = DataminingPayload::normalize($fixture, $type);

            $this->assertSame(2, $payload['payload_schema_version']);
            $this->assertSame(
                ['payload_schema_version', 'summary', 'tables', 'charts', 'warnings'],
                array_keys($payload),
            );
            $this->assertSame(
                ['total_menu', 'total_ingredients', 'best_k', 'silhouette_score', 'total_rules', 'total_transactions', 'horizon_days'],
                array_keys($payload['summary']),
            );
            $this->assertIsArray($payload['tables']);
            $this->assertIsArray($payload['charts']);
            $this->assertIsArray($payload['warnings']);
            $this->assertLessThan(DataminingPayload::MAX_CANONICAL_BYTES, DataminingPayload::canonicalBytes($payload));
            $this->assertLessThan(DataminingPayload::MAX_PAYLOAD_BYTES, DataminingPayload::payloadBytes($payload));
            $this->assertSame($payload, DataminingPayload::parse($fixture, $type));
        }
    }

    public function test_legacy_v1_payload_is_rejected_without_fallback(): void
    {
        $legacy = DataminingPayloadFixtures::legacyV1();

        $this->assertNull(DataminingPayload::parse($legacy, 'prediction'));
        $this->assertFalse(DataminingPayload::isValid($legacy, 'prediction'));

        $this->assertRejected(
            fn () => DataminingPayload::normalize($legacy, 'prediction'),
            'wajib memiliki key',
        );
    }

    public function test_version_must_be_integer_two(): void
    {
        foreach ([1, '2', 2.0, true] as $version) {
            $payload = DataminingPayloadFixtures::menuPrediction();
            $payload['payload_schema_version'] = $version;

            $this->assertRejected(
                fn () => DataminingPayload::normalize($payload, 'prediction'),
                'payload_schema_version',
            );
        }
    }

    public function test_unknown_top_level_key_is_rejected(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['predictions'] = [];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'di luar kontrak',
        );
    }

    public function test_required_top_level_keys_are_enforced(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        unset($payload['summary']);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'wajib memiliki key',
        );
    }

    public function test_summary_requires_six_keys_and_rejects_unknown_keys(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        unset($payload['summary']['total_menu']);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'total_menu',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['summary']['extra_metric'] = 1;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'di luar kontrak',
        );
    }

    public function test_summary_matrix_is_enforced_per_run_type(): void
    {
        $associationWithBestK = DataminingPayloadFixtures::association();
        $associationWithBestK['summary']['best_k'] = 2;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($associationWithBestK, 'association'),
            'best_k',
        );

        $clusteringWithIngredients = DataminingPayloadFixtures::menuClustering();
        $clusteringWithIngredients['summary']['total_ingredients'] = 2;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($clusteringWithIngredients, 'clustering'),
            'total_ingredients',
        );

        $predictionWithoutMenu = DataminingPayloadFixtures::menuPrediction();
        $predictionWithoutMenu['summary']['total_menu'] = null;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($predictionWithoutMenu, 'prediction'),
            'total_menu',
        );

        $associationWithHorizon = DataminingPayloadFixtures::association();
        $associationWithHorizon['summary']['horizon_days'] = 7;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($associationWithHorizon, 'association'),
            'horizon_days',
        );
    }

    public function test_horizon_days_is_required_for_prediction_and_optional_null_for_others(): void
    {
        $predictionWithoutHorizon = DataminingPayloadFixtures::menuPrediction();
        unset($predictionWithoutHorizon['summary']['horizon_days']);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($predictionWithoutHorizon, 'prediction'),
            'horizon_days',
        );

        $associationWithoutHorizon = DataminingPayloadFixtures::association();
        unset($associationWithoutHorizon['summary']['horizon_days']);

        $normalized = DataminingPayload::normalize($associationWithoutHorizon, 'association');
        $this->assertNull($normalized['summary']['horizon_days']);
    }

    public function test_summary_values_are_range_checked(): void
    {
        $bestK = DataminingPayloadFixtures::menuClustering();
        $bestK['summary']['best_k'] = 0;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($bestK, 'clustering'),
            'best_k',
        );

        foreach ([2.0, -1.1] as $silhouette) {
            $payload = DataminingPayloadFixtures::menuClustering();
            $payload['summary']['silhouette_score'] = $silhouette;

            $this->assertRejected(
                fn () => DataminingPayload::normalize($payload, 'clustering'),
                'silhouette_score',
            );
        }

        $rules = DataminingPayloadFixtures::association();
        $rules['summary']['total_rules'] = 101;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($rules, 'association'),
            'total_rules',
        );

        $transactions = DataminingPayloadFixtures::association();
        $transactions['summary']['total_transactions'] = -1;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($transactions, 'association'),
            'total_transactions',
        );

        $prediction = DataminingPayloadFixtures::menuPrediction();
        $prediction['summary']['horizon_days'] = 0;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($prediction, 'prediction'),
            'horizon_days',
        );
    }

    public function test_tables_are_named_row_sets_with_bounded_rows(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['bulk'] = array_fill(0, 501, ['value' => 1]);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            '500',
        );

        $payload = DataminingPayloadFixtures::association();
        $payload['tables']['rules'] = array_fill(0, 101, ['menu_pertama' => 'A', 'menu_kedua' => 'B']);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'association'),
            '100',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['bulk'] = array_fill(0, 500, ['value' => 1]);
        $this->assertSame(500, count(DataminingPayload::normalize($payload, 'prediction')['tables']['bulk']));

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['table_rows'] = [[1, 2, 3]];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'kolom bernama',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['Bad-Name'] = [];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'snake_case',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['table_rows'] = [['value' => ['nested' => true]]];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'skalar',
        );
    }

    public function test_charts_require_canonical_shape_and_bounded_series(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['raw'] = [
            'type' => 'bar',
            'labels' => ['A'],
            'datasets' => array_fill(0, 21, ['label' => 'S', 'data' => [1]]),
            'options' => [],
        ];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            '20 series',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['raw'] = [
            'type' => 'bar',
            'labels' => array_fill(0, 366, 'x'),
            'datasets' => [['label' => 'S', 'data' => array_fill(0, 366, 1)]],
            'options' => [],
        ];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            '365',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['raw'] = ['type' => 'bar', 'labels' => ['A'], 'datasets' => []];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'wajib memiliki key',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['raw'] = [
            'type' => 'unknown',
            'labels' => ['A'],
            'datasets' => [['label' => 'S', 'data' => [1]]],
            'options' => [],
        ];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'tidak didukung',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['raw'] = [
            'type' => 'bar',
            'labels' => ['A', 'B'],
            'datasets' => [['label' => 'S', 'data' => [1]]],
            'options' => [],
        ];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'sepanjang labels',
        );
    }

    public function test_image_paths_and_base64_are_rejected(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['table_rows'] = [['image' => 'x']];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'tidak diizinkan',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['options']['path'] = '/tmp/chart.png';

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'tidak diizinkan',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['labels'][0] = 'data:image/png;base64,iVBORw0KGgo=';

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'base64',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['labels'][0] = 'chart.svg';

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'path gambar',
        );
    }

    public function test_options_must_be_json_safe_without_functions_or_rawjs(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['options']['handler'] = static fn (): int => 1;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'JSON-safe',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['options']['plugins'] = [
            'tooltip' => ['callbacks' => ['label' => 'x']],
        ];

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'tidak diizinkan',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['options']['object'] = new \stdClass;

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            'JSON-safe',
        );

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['forecast_all']['options'] = [
            'responsive' => true,
            'scales' => ['y' => ['beginAtZero' => true]],
        ];

        $normalized = DataminingPayload::normalize($payload, 'prediction');
        $this->assertTrue($normalized['charts']['forecast_all']['options']['responsive']);
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['table_rows'][0]['value'] = "\xB1\x31";

        $this->assertRejected(fn () => DataminingPayload::normalize($payload, 'prediction'));
    }

    public function test_all_items_44_subplots_split_default(): void
    {
        $payload = DataminingPayload::normalize(
            DataminingPayloadFixtures::allItems44(),
            'prediction-bahan-baku',
        );

        $this->assertArrayNotHasKey('all_items', $payload['charts']);
        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($payload['charts']));
        $this->assertSame([20, 20, 4], array_map(
            fn (array $chart): int => count($chart['datasets']),
            array_values($payload['charts']),
        ));

        foreach ($payload['charts'] as $chart) {
            $this->assertLessThanOrEqual(DataminingPayload::MAX_SERIES_PER_CHART, count($chart['datasets']));
            $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], $chart['labels']);
        }

        $this->assertLessThan(DataminingPayload::MAX_CANONICAL_BYTES, DataminingPayload::canonicalBytes($payload));
    }

    public function test_all_items_at_or_below_20_series_is_not_split(): void
    {
        $payload = DataminingPayloadFixtures::ingredientPrediction();
        $payload['charts']['all_items'] = DataminingPayloadFixtures::chart(
            'line',
            ['2026-11-01'],
            array_fill(0, 20, ['label' => 'Bahan', 'data' => [1]]),
        );

        $normalized = DataminingPayload::normalize($payload, 'prediction-bahan-baku');

        $this->assertArrayHasKey('all_items', $normalized['charts']);
        $this->assertCount(20, $normalized['charts']['all_items']['datasets']);
    }

    public function test_canonical_sections_are_capped_below_256kb(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['bulk'] = array_fill(0, 500, ['text' => str_repeat('a', 600)]);

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            '256 KB',
        );
    }

    public function test_full_payload_is_capped_below_1mib(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['warnings'] = [str_repeat('warning ', 140_000)];

        $this->assertGreaterThan(DataminingPayload::MAX_PAYLOAD_BYTES, DataminingPayload::payloadBytes($payload));

        $this->assertRejected(
            fn () => DataminingPayload::normalize($payload, 'prediction'),
            '1 MiB',
        );
    }

    public function test_run_helpers_return_canonical_only_and_ignore_legacy(): void
    {
        $canonicalRun = new DataminingRun([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]);

        $this->assertNotNull(DataminingPayload::canonical($canonicalRun));
        $this->assertSame(2, DataminingPayload::canonical($canonicalRun)['payload_schema_version']);
        $this->assertArrayHasKey('horizon_days', DataminingPayload::summary($canonicalRun));
        $this->assertArrayHasKey('predictions', DataminingPayload::tables($canonicalRun));
        $this->assertArrayHasKey('forecast_all', DataminingPayload::charts($canonicalRun));
        $this->assertNotEmpty(DataminingPayload::warnings($canonicalRun));

        $legacyRun = new DataminingRun([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::legacyV1(),
        ]);

        $this->assertNull(DataminingPayload::canonical($legacyRun));
        $this->assertSame([], DataminingPayload::summary($legacyRun));
        $this->assertSame([], DataminingPayload::tables($legacyRun));
        $this->assertSame([], DataminingPayload::charts($legacyRun));
        $this->assertSame([], DataminingPayload::warnings($legacyRun));
    }

    public function test_plan_type_aliases_use_the_same_summary_matrix(): void
    {
        $normalized = DataminingPayload::normalize(
            DataminingPayloadFixtures::menuPrediction(),
            'prediction-menu',
        );

        $this->assertSame(7, $normalized['summary']['horizon_days']);
    }
}
