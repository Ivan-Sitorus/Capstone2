<?php

namespace Tests\Feature\Datamining;

use App\Support\DataminingPayload;
use Tests\TestCase;

/**
 * Cross-language parity: fixtures written by the Python payload builder
 * (datamining/make_v2_fixtures.py) must be accepted unchanged by the Laravel
 * v2 contract from P4-04.
 */
class PythonPayloadParityTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function fixtures(): array
    {
        $base = dirname(__DIR__, 3).'/datamining/fixtures/v2';
        $cases = [];

        foreach ([
            'association' => 'association',
            'clustering' => 'clustering',
            'clustering-bahan-baku' => 'clustering-bahan-baku',
            'prediction' => 'prediction',
            'prediction-bahan-baku' => 'prediction-bahan-baku',
        ] as $runType => $file) {
            $cases[$runType] = [$runType, $base.'/'.$file.'.json'];
        }

        return $cases;
    }

    public function test_python_payloads_are_canonical_v2_contracts(): void
    {
        foreach (self::fixtures() as $runType => [$type, $path]) {
            $this->assertFileExists($path);

            $payload = json_decode(
                (string) file_get_contents($path),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            $this->assertSame(
                [
                    'payload_schema_version',
                    'summary',
                    'tables',
                    'charts',
                    'warnings',
                ],
                array_keys($payload),
                $type,
            );
            $this->assertSame(2, $payload['payload_schema_version'], $type);

            $canonical = DataminingPayload::parse($payload, $type);

            $this->assertNotNull($canonical, "Python payload rejected for {$type}");
            $this->assertSame($payload, $canonical, "Normalization changed {$type}");
            $this->assertLessThan(
                DataminingPayload::MAX_CANONICAL_BYTES,
                DataminingPayload::canonicalBytes($canonical),
                $type,
            );
            $this->assertLessThan(
                DataminingPayload::MAX_PAYLOAD_BYTES,
                DataminingPayload::payloadBytes($canonical),
                $type,
            );

            foreach ($canonical['charts'] as $name => $chart) {
                $this->assertLessThanOrEqual(
                    DataminingPayload::MAX_SERIES_PER_CHART,
                    count($chart['datasets']),
                    "{$type}:{$name} series",
                );
                $this->assertLessThanOrEqual(
                    DataminingPayload::MAX_POINTS_PER_SERIES,
                    count($chart['labels']),
                    "{$type}:{$name} labels",
                );
            }
        }
    }

    public function test_prediction_python_payloads_carry_horizon_in_summary(): void
    {
        foreach (['prediction', 'prediction-bahan-baku'] as $type) {
            [$_, $path] = self::fixtures()[$type];
            $payload = json_decode(
                (string) file_get_contents($path),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            $this->assertIsInt($payload['summary']['horizon_days']);
            $this->assertGreaterThanOrEqual(1, $payload['summary']['horizon_days']);
        }
    }

    public function test_python_payloads_have_no_chart_files_or_images(): void
    {
        foreach (self::fixtures() as $runType => [$type, $path]) {
            $raw = strtolower((string) file_get_contents($path));

            foreach (['data:image', '<svg', 'ivborw0kggo', 'phn2zy', '.png', '.svg'] as $needle) {
                $this->assertStringNotContainsString($needle, $raw, $type);
            }
        }
    }
}
