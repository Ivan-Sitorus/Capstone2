<?php

namespace Tests\Feature\Datamining;

use App\Support\Datamining\PayloadParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class PayloadParserTest extends TestCase
{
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

    #[DataProvider('canonicalFixtures')]
    public function test_normalizes_fixture_to_ordered_canonical_v2(string $type, array $fixture): void
    {
        $payload = PayloadParser::normalize($fixture, $type);

        $this->assertSame(2, $payload['payload_schema_version']);
        $this->assertSame(
            ['payload_schema_version', 'summary', 'tables', 'charts', 'warnings'],
            array_keys($payload),
        );
        $this->assertSame(
            ['total_menu', 'total_ingredients', 'best_k', 'silhouette_score', 'total_rules', 'total_transactions', 'horizon_days'],
            array_keys($payload['summary']),
        );
        $this->assertSame($payload, PayloadParser::parse($fixture, $type));
    }

    public function test_legacy_v1_is_rejected_without_fallback(): void
    {
        $legacy = DataminingPayloadFixtures::legacyV1();

        $this->assertNull(PayloadParser::parse($legacy, 'prediction'));
        $this->assertFalse(PayloadParser::isValid($legacy, 'prediction'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wajib memiliki key');

        PayloadParser::normalize($legacy, 'prediction');
    }

    public function test_canonical_sections_are_capped_below_256kb(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['bulk'] = array_fill(0, 500, ['text' => str_repeat('a', 600)]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('256 KB');

        PayloadParser::normalize($payload, 'prediction');
    }

    public function test_full_payload_is_capped_below_1mib(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['warnings'] = [str_repeat('warning ', 140_000)];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('1 MiB');

        PayloadParser::normalize($payload, 'prediction');
    }

    public function test_all_items_44_split_is_part_of_normalization(): void
    {
        $payload = PayloadParser::normalize(
            DataminingPayloadFixtures::allItems44(),
            'prediction-bahan-baku',
        );

        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($payload['charts']));
        $this->assertSame([20, 20, 4], array_map(
            static fn (array $chart): int => count($chart['datasets']),
            array_values($payload['charts']),
        ));
    }
}
