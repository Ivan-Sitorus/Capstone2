<?php

namespace Tests\Feature;

use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Services\DataMiningRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DataminingRunnerTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        return [
            'status' => 'success',
            'total_menu' => 2,
            'predictions' => [
                ['nama_menu' => 'Kopi', 'total_forecast' => 10.0, 'forecast_7d' => 35.0, 'forecast_30d' => 150.0],
            ],
        ];
    }

    public function test_dispatch_enqueues_background_job_and_keeps_run_running(): void
    {
        Queue::fake();
        Cache::flush();

        $runner = app(DataMiningRunner::class);
        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('running', $run->status);
        Queue::assertPushed(RunDataMiningJob::class, function (RunDataMiningJob $job) use ($run): bool {
            return $job->runId === $run->id
                && str_starts_with($job->cacheKey, 'datamining:prediction:2026-01-01:2026-01-31:');
        });
    }

    public function test_cache_hit_completes_run_without_calling_python(): void
    {
        Queue::fake();
        Http::fake();

        $runner = app(DataMiningRunner::class);
        $key = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($key, $this->payload(), 3600);

        $run = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $run->status);
        $this->assertEquals($this->payload(), $run->payload);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_two_consecutive_runs_hit_cache_on_the_second_run(): void
    {
        Cache::flush();

        Http::fake(function ($request) {
            $body = json_decode($request->body(), true);
            DataminingRun::find($body['run_id'])->update([
                'status' => 'completed',
                'payload' => $this->payload(),
            ]);

            return Http::response(['status' => 'ok']);
        });

        $runner = app(DataMiningRunner::class);
        $first = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');
        $second = $runner->dispatch('prediction', '2026-01-01', '2026-01-31');

        $this->assertSame('completed', $first->refresh()->status);
        $this->assertSame('completed', $second->status);
        $this->assertEquals($this->payload(), $second->payload);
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

        Http::fake(function ($request) {
            $body = json_decode($request->body(), true);

            DataminingRun::find($body['run_id'])->forceFill([
                'status' => 'completed',
                'payload' => $this->payload(),
            ])->save();

            return Http::response(['status' => 'ok']);
        });

        $run = DataminingRun::create([
            'type' => 'clustering',
            'status' => 'running',
            'parameters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-07'],
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/run')
            && $request->hasHeader('X-API-Key', 'shared-secret'));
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

    public function test_disabled_prophet_feature_rejects_prediction_dispatch(): void
    {
        config(['features.prophet' => false]);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('Prediksi Prophet sedang dinonaktifkan.');

        app(DataMiningRunner::class)->dispatch('prediction', '2026-01-01', '2026-01-31');
    }

    public function test_conserve_mode_rejects_heavy_datamining(): void
    {
        config(['limits.mode' => 'CONSERVE']);

        $this->expectException(QueryTooLargeException::class);
        $this->expectExceptionMessage('mode Hemat sumber daya');

        app(DataMiningRunner::class)->dispatch('clustering', '2026-01-01', '2026-01-31');
    }
}
