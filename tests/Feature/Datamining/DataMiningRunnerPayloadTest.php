<?php

namespace Tests\Feature\Datamining;

use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\Feature\Datamining\Fixtures\SeedsDataminingOrders;
use Tests\TestCase;

class DataMiningRunnerPayloadTest extends TestCase
{
    use RefreshDatabase;
    use SeedsDataminingOrders;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    public function test_cache_hit_with_v2_payload_completes_run_without_http_call(): void
    {
        Http::fake();

        $runner = app(DataMiningRunner::class);
        $key = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($key, DataminingPayloadFixtures::menuPrediction(), 3600);

        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->payload['payload_schema_version']);
        $this->assertSame(7, $run->payload['summary']['horizon_days']);
        Http::assertNothingSent();
    }

    public function test_cache_hit_with_legacy_v1_payload_is_ignored_and_pipeline_runs_synchronously(): void
    {
        $this->seedDataminingOrders();

        $runner = app(DataMiningRunner::class);
        $key = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($key, DataminingPayloadFixtures::legacyV1(), 3600);

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]));

        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertNotNull($run->payload);
        $this->assertSame(2, Cache::get($key)['payload_schema_version'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_cache_hit_payload_is_normalized_before_it_is_stored(): void
    {
        Http::fake();

        $runner = app(DataMiningRunner::class);
        $key = $runner->cacheKey('prediction-bahan-baku', '2026-01-01', '2026-01-31');
        Cache::put($key, DataminingPayloadFixtures::allItems44(), 3600);

        $run = $runner->dispatch('prediction-bahan-baku', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertArrayNotHasKey('all_items', $run->payload['charts']);
        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($run->payload['charts']));
        Http::assertNothingSent();
    }
}
