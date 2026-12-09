<?php

namespace Tests\Feature;

use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\Feature\Datamining\Fixtures\SeedsDataminingOrders;
use Tests\TestCase;

class DataminingRunnerTest extends TestCase
{
    use RefreshDatabase;
    use SeedsDataminingOrders;

    private function payload(): array
    {
        return DataminingPayloadFixtures::menuPrediction();
    }

    public function test_dispatch_runs_synchronously_over_http_and_completes_run(): void
    {
        Queue::fake();
        Cache::flush();
        $this->seedDataminingOrders();

        $payload = $this->payload();

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => $payload,
        ]));

        $runner = app(DataMiningRunner::class);
        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertNull($run->error);
        $this->assertEquals(DataminingPayload::normalize($payload, 'prediction'), $run->payload);

        Queue::assertNothingPushed();
        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $body['type'] === 'prediction'
                && $body['date_from'] === '2026-01-01'
                && $body['date_to'] === '2026-01-31'
                && $body['dataset']['schema_version'] === DataMiningRunner::DATASET_SCHEMA_VERSION
                && $body['dataset']['rows'] !== [];
        });
    }

    public function test_cache_hit_completes_run_without_calling_python(): void
    {
        Queue::fake();
        Http::fake();

        $runner = app(DataMiningRunner::class);
        $payload = $this->payload();
        $key = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($key, $payload, 3600);

        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertEquals(DataminingPayload::normalize($payload, 'prediction'), $run->payload);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_two_consecutive_runs_hit_cache_on_the_second_run(): void
    {
        Cache::flush();
        $this->seedDataminingOrders();
        $payload = $this->payload();

        Http::fake(fn () => Http::response(['status' => 'ok', 'payload' => $payload]));

        $runner = app(DataMiningRunner::class);
        $first = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');
        $second = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $first->refresh()->status);
        $this->assertSame('completed', $second->status);
        $this->assertEquals(DataminingPayload::normalize($payload, 'prediction'), $second->payload);
        Http::assertSentCount(1);
    }

    public function test_cache_key_changes_when_the_code_version_changes(): void
    {
        $runner = app(DataMiningRunner::class);
        $first = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        config(['datamining.code_version' => 'next']);
        $second = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        $this->assertNotSame($first, $second);
    }

    public function test_http_timeout_is_not_one_second(): void
    {
        $this->assertGreaterThan(1, (int) config('datamining.timeout'));
    }

    public function test_auth_headers_follow_configured_api_key(): void
    {
        config(['datamining.api_key' => 'shared-secret']);

        $this->assertSame(['X-API-Key' => 'shared-secret'], DataMiningRunner::authHeaders());

        config(['datamining.api_key' => '']);

        $this->assertSame([], DataMiningRunner::authHeaders());
    }

    public function test_run_job_sends_api_key_header_to_python_service(): void
    {
        config(['datamining.api_key' => 'shared-secret']);
        $this->seedDataminingOrders();

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => DataminingPayloadFixtures::menuClustering(),
        ]));

        $run = DataminingRun::create([
            'type' => 'clustering',
            'status' => 'running',
            'parameters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-07'],
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/run')
            && $request->hasHeader('X-API-Key', 'shared-secret'));

        $this->assertSame('completed', $run->refresh()->status);
    }

    public function test_forecast_range_uses_configured_limit(): void
    {
        config(['limits.datamining_forecast_max_days' => 30]);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Rentang tanggal maksimal 30 hari');

        app(DataMiningRunner::class)->dispatch('prediction', '2026-01-01', '2026-03-01');
    }

    public function test_training_range_uses_configured_limit(): void
    {
        config(['limits.datamining_training_max_days' => 30]);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Rentang tanggal maksimal 30 hari');

        app(DataMiningRunner::class)->dispatch('association', '2026-01-01', '2026-03-01');
    }

    public function test_disabled_datamining_feature_rejects_dispatch(): void
    {
        config(['features.datamining' => false]);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Fitur data mining sedang dinonaktifkan.');

        app(DataMiningRunner::class)->dispatch('clustering', '2026-01-01', '2026-01-31');
    }

    public function test_legacy_prophet_flag_is_not_a_kill_switch(): void
    {
        Queue::fake();
        Cache::flush();
        $this->seedDataminingOrders();
        config(['features.prophet' => false]);

        $payload = $this->payload();

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => $payload,
        ]));

        $run = app(DataMiningRunner::class)->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertNull($run->error);
        $this->assertEquals(DataminingPayload::normalize($payload, 'prediction'), $run->payload);

        Queue::assertNothingPushed();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/run')
            && json_decode($request->body(), true)['type'] === 'prediction');
    }

    public function test_conserve_mode_rejects_heavy_datamining(): void
    {
        config(['limits.mode' => 'CONSERVE']);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('mode Hemat sumber daya');

        app(DataMiningRunner::class)->dispatch('clustering', '2026-01-01', '2026-01-31');
    }
}
