<?php

namespace Tests\Feature\Datamining;

use App\Support\DataminingPayload;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingChartSpecTest extends TestCase
{
    private const FORBIDDEN_KEY_SEGMENTS = [
        'path',
        'paths',
        'file',
        'files',
        'filename',
        'image',
        'images',
        'base64',
        'png',
        'svg',
        'bytes',
        'width',
        'height',
        'mime',
        'blob',
        'disk',
    ];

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

    public function test_all_items_44_subplots_split_default(): void
    {
        $payload = DataminingPayload::normalize(
            DataminingPayloadFixtures::allItems44(),
            'prediction-bahan-baku',
        );

        $charts = $payload['charts'];

        $this->assertArrayNotHasKey('all_items', $charts);
        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($charts));

        $seriesCounts = array_map(
            fn (array $chart): int => count($chart['datasets']),
            array_values($charts),
        );

        $this->assertSame([20, 20, 4], $seriesCounts);

        foreach ($charts as $chart) {
            $this->assertLessThanOrEqual(DataminingPayload::MAX_SERIES_PER_CHART, count($chart['datasets']));
            $this->assertLessThanOrEqual(DataminingPayload::MAX_POINTS_PER_SERIES, count($chart['labels']));

            foreach ($chart['datasets'] as $dataset) {
                $this->assertLessThanOrEqual(DataminingPayload::MAX_POINTS_PER_SERIES, count($dataset['data']));
            }
        }

        $this->assertLessThan(DataminingPayload::MAX_CANONICAL_BYTES, DataminingPayload::canonicalBytes($payload));
        $this->assertLessThan(DataminingPayload::MAX_PAYLOAD_BYTES, DataminingPayload::payloadBytes($payload));
    }

    public function test_chart_specs_are_data_only(): void
    {
        $payload = DataminingPayload::normalize(
            DataminingPayloadFixtures::menuPrediction(),
            'prediction',
        );

        $this->assertNoImageOrPathKeys($payload['charts']);

        foreach ($payload['charts'] as $name => $chart) {
            $this->assertSame(['type', 'labels', 'datasets', 'options'], array_keys($chart), $name);
            $this->assertIsString($chart['type']);
            $this->assertIsArray($chart['labels']);
            $this->assertIsArray($chart['datasets']);
            $this->assertIsArray($chart['options']);
            $this->assertArrayNotHasKey('path', $chart);
            $this->assertArrayNotHasKey('bytes', $chart);
            $this->assertArrayNotHasKey('width', $chart);
            $this->assertArrayNotHasKey('height', $chart);
            $this->assertArrayNotHasKey('image', $chart);
            $this->assertArrayNotHasKey('base64', $chart);
        }
    }

    public function test_options_are_json_safe_without_javascript_values(): void
    {
        $payload = DataminingPayload::normalize(
            DataminingPayloadFixtures::menuPrediction(),
            'prediction',
        );

        $encoded = json_encode($payload['charts'], JSON_THROW_ON_ERROR);

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('RawJs', $encoded);
        $this->assertStringNotContainsString('Closure', $encoded);
        $this->assertStringNotContainsString('data:image', $encoded);
        $this->assertNoNonJsonValues($payload['charts']);
    }

    public function test_44_subplot_split_stays_below_size_caps(): void
    {
        $normalized = DataminingPayload::normalize(
            DataminingPayloadFixtures::allItems44(),
            'prediction-bahan-baku',
        );

        $summaryTablesCharts = DataminingPayload::canonicalBytes($normalized);
        $fullPayload = DataminingPayload::payloadBytes($normalized);

        $this->assertLessThan(256 * 1024, $summaryTablesCharts);
        $this->assertLessThan(1024 * 1024, $fullPayload);
        $this->assertSame(3, count($normalized['charts']));
    }

    public function test_chart_series_and_points_are_bounded(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['too_many_series'] = DataminingPayloadFixtures::chart(
            'bar',
            ['A'],
            array_fill(0, 21, ['label' => 'S', 'data' => [1]]),
        );

        $this->assertNull(DataminingPayload::parse($payload, 'prediction'));

        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['charts']['too_many_points'] = DataminingPayloadFixtures::chart(
            'bar',
            array_fill(0, 366, 'A'),
            [['label' => 'S', 'data' => array_fill(0, 366, 1)]],
        );

        $this->assertNull(DataminingPayload::parse($payload, 'prediction'));
    }

    private function assertNoImageOrPathKeys(array $value, string $path = 'charts'): void
    {
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalized = strtolower(str_replace(['-', ' '], '_', $key));
                $segments = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

                foreach ($segments as $segment) {
                    $this->assertNotContains(
                        $segment,
                        self::FORBIDDEN_KEY_SEGMENTS,
                        "Key {$path}.{$key} terlihat seperti field gambar/file.",
                    );
                }
            }

            if (is_array($item)) {
                $this->assertNoImageOrPathKeys($item, $path.'.'.$key);
            }

            if (is_string($item)) {
                $this->assertStringNotContainsString('data:image', strtolower($item));
                $this->assertStringNotContainsString('<svg', strtolower($item));
            }
        }
    }

    private function assertNoNonJsonValues(array $value, string $path = 'charts'): void
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $this->assertNoNonJsonValues($item, $path.'.'.$key);

                continue;
            }

            $this->assertTrue(
                $item === null || is_scalar($item),
                "Nilai {$path}.{$key} bukan JSON-safe.",
            );
        }
    }
}
