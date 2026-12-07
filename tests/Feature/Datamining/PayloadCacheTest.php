<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Support\Datamining\PayloadCache;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class PayloadCacheTest extends TestCase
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

    public function test_run_is_memoized_per_id(): void
    {
        $run = DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]);

        $this->assertSame(PayloadCache::run($run->id), PayloadCache::run($run->id));
        $this->assertNull(PayloadCache::run(null));
    }

    public function test_payload_returns_canonical_array_and_empty_for_legacy(): void
    {
        $canonical = DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]);
        $legacy = DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::legacyV1(),
        ]);

        $this->assertSame(2, PayloadCache::payload($canonical->id)['payload_schema_version']);
        $this->assertSame([], PayloadCache::payload($legacy->id));
        $this->assertNull(PayloadCache::canonical($legacy));
    }

    public function test_flush_clears_run_and_canonical_memo(): void
    {
        $run = DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]);

        $first = PayloadCache::run($run->id);
        PayloadCache::flush();

        $this->assertNotSame($first, PayloadCache::run($run->id));
        $this->assertSame(2, PayloadCache::payload($run->id)['payload_schema_version']);
    }
}
