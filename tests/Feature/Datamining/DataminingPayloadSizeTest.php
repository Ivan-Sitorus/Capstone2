<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingPayloadSizeTest extends TestCase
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
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function fixtures(): array
    {
        return [
            'association' => ['association', DataminingPayloadFixtures::association()],
            'clustering' => ['clustering', DataminingPayloadFixtures::menuClustering()],
            'clustering-bahan-baku' => ['clustering-bahan-baku', DataminingPayloadFixtures::ingredientClustering()],
            'prediction' => ['prediction', DataminingPayloadFixtures::menuPrediction()],
            'prediction-bahan-baku' => ['prediction-bahan-baku', DataminingPayloadFixtures::ingredientPrediction()],
        ];
    }

    public function test_summary_tables_and_charts_are_under_256kb_per_run_type(): void
    {
        foreach (self::fixtures() as [$type, $fixture]) {
            $payload = DataminingPayload::normalize($fixture, $type);

            $this->assertLessThan(
                DataminingPayload::MAX_CANONICAL_BYTES,
                DataminingPayload::canonicalBytes($payload),
                "Payload {$type} melebihi 256 KB.",
            );
            $this->assertLessThan(
                DataminingPayload::MAX_PAYLOAD_BYTES,
                DataminingPayload::payloadBytes($payload),
                "Payload {$type} melebihi 1 MiB.",
            );
        }
    }

    public function test_sql_stored_payload_length_is_under_1mib(): void
    {
        foreach (self::fixtures() as [$type, $fixture]) {
            DataminingRun::create([
                'type' => $type,
                'status' => 'completed',
                'parameters' => ['date_from' => '2026-11-01', 'date_to' => '2026-11-07'],
                'payload' => DataminingPayload::normalize($fixture, $type),
            ]);
        }

        $maxLength = (int) DB::table('datamining_runs')
            ->selectRaw('MAX(LENGTH(payload)) as max_length')
            ->value('max_length');

        $this->assertGreaterThan(0, $maxLength);
        $this->assertLessThan(DataminingPayload::MAX_PAYLOAD_BYTES, $maxLength);
        $this->assertSame(5, DataminingRun::query()->count());
    }

    public function test_all_items_44_subplot_split_stays_within_both_caps(): void
    {
        $payload = DataminingPayload::normalize(
            DataminingPayloadFixtures::allItems44(),
            'prediction-bahan-baku',
        );

        $this->assertCount(3, $payload['charts']);
        $this->assertLessThan(DataminingPayload::MAX_CANONICAL_BYTES, DataminingPayload::canonicalBytes($payload));
        $this->assertLessThan(DataminingPayload::MAX_PAYLOAD_BYTES, DataminingPayload::payloadBytes($payload));

        $run = DataminingRun::create([
            'type' => 'prediction-bahan-baku',
            'status' => 'completed',
            'payload' => $payload,
        ]);

        $storedLength = (int) DB::table('datamining_runs')
            ->where('id', $run->id)
            ->selectRaw('LENGTH(payload) as payload_length')
            ->value('payload_length');

        $this->assertLessThan(DataminingPayload::MAX_PAYLOAD_BYTES, $storedLength);
    }

    public function test_oversized_sections_are_rejected_instead_of_being_stored(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['tables']['bulk'] = array_fill(0, 500, ['text' => str_repeat('x', 600)]);

        try {
            DataminingPayload::normalize($payload, 'prediction');
            $this->fail('Payload >256 KB seharusnya ditolak.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('256 KB', $exception->getMessage());
        }

        $this->assertSame(0, DataminingRun::query()->count());
    }

    public function test_oversized_warnings_are_rejected_by_the_hard_row_cap(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['warnings'] = [str_repeat('warning ', 140_000)];

        $this->assertGreaterThan(DataminingPayload::MAX_PAYLOAD_BYTES, DataminingPayload::payloadBytes($payload));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('1 MiB');

        DataminingPayload::normalize($payload, 'prediction');
    }

    public function test_warnings_are_bounded(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['warnings'] = array_fill(0, 101, 'terlalu banyak');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('warnings maksimal');

        DataminingPayload::normalize($payload, 'prediction');
    }
}
