<?php

namespace Tests\Feature\Datamining;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use App\Services\Datamining\StaleRunReaper;
use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use App\Support\OpportunisticThrottle;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

/**
 * Run yang mati karena OOM/SIGKILL harus disapu tanpa scheduler. Unit sapuan
 * dipakai baik oleh command prune maupun awal dispatch data mining.
 */
class StaleRunReaperTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['datamining.timeout' => 60]);

        OpportunisticThrottle::flush();
        DataminingPayload::flush();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();
        Cache::flush();

        parent::tearDown();
    }

    public function test_a_stale_running_mining_row_is_failed_by_the_next_dispatch(): void
    {
        $stale = $this->makeRun(now()->subSeconds(601));

        $run = $this->dispatchWithCachedPayload();

        $stale->refresh();

        $this->assertSame(DataminingRunStatus::Failed->value, $stale->status);
        $this->assertStringContainsString('batas waktu pipeline 60 detik', (string) $stale->error);
        $this->assertSame(DataminingRunStatus::Completed->value, $run->status);
    }

    public function test_a_fresh_running_mining_row_is_not_touched(): void
    {
        $fresh = $this->makeRun(now()->subSeconds(60));

        $run = $this->dispatchWithCachedPayload();

        $fresh->refresh();

        $this->assertSame(DataminingRunStatus::Running->value, $fresh->status);
        $this->assertNull($fresh->error);
        $this->assertSame(DataminingRunStatus::Completed->value, $run->status);
    }

    public function test_two_reapers_flip_each_stale_mining_row_exactly_once(): void
    {
        $first = $this->makeRun(now()->subSeconds(601));
        $second = $this->makeRun(now()->subSeconds(601));

        $reaperA = new StaleRunReaper;
        $reaperB = new StaleRunReaper;
        $threshold = $reaperA->staleThresholdSeconds();

        // Dua instance model dua proses. Panggilan kedua menjalankan UPDATE
        // kondisional yang sama dan mencocokkan nol baris.
        $this->assertSame(2, $reaperA->markStaleMiningRunsFailed($threshold, 100));

        $firstUpdatedAt = $first->fresh()->updated_at;

        $this->assertSame(0, $reaperB->markStaleMiningRunsFailed($threshold, 100));

        $this->assertSame(DataminingRunStatus::Failed->value, $first->fresh()->status);
        $this->assertSame(DataminingRunStatus::Failed->value, $second->fresh()->status);
        $this->assertEquals($firstUpdatedAt, $first->fresh()->updated_at);
    }

    public function test_the_opportunistic_mining_sweep_runs_at_most_once_per_interval(): void
    {
        $reaper = new StaleRunReaper;

        $first = $this->makeRun(now()->subSeconds(601));
        $this->assertSame(1, $reaper->reapOpportunistically());
        $this->assertSame(DataminingRunStatus::Failed->value, $first->fresh()->status);

        // Masih di dalam jendela throttle: kandidat baru dibiarkan.
        $second = $this->makeRun(now()->subSeconds(601));
        $this->assertSame(0, $reaper->reapOpportunistically());
        $this->assertSame(DataminingRunStatus::Running->value, $second->fresh()->status);

        $this->travel(61)->seconds();

        $this->assertSame(1, $reaper->reapOpportunistically());
        $this->assertSame(DataminingRunStatus::Failed->value, $second->fresh()->status);
    }

    public function test_stale_threshold_is_pipeline_timeout_plus_the_margin(): void
    {
        config(['datamining.timeout' => 45]);

        $this->assertSame(
            45 + StaleRunReaper::STALE_MARGIN_SECONDS,
            (new StaleRunReaper)->staleThresholdSeconds(),
        );
    }

    private function makeRun(CarbonInterface $createdAt): DataminingRun
    {
        $run = DataminingRun::create([
            'type' => 'association',
            'status' => DataminingRunStatus::Running->value,
            'parameters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'],
        ]);

        DB::table('datamining_runs')->where('id', $run->getKey())->update([
            'created_at' => $createdAt->toDateTimeString(),
            'updated_at' => $createdAt->toDateTimeString(),
        ]);

        return $run->refresh();
    }

    private function dispatchWithCachedPayload(): DataminingRun
    {
        $runner = app(DataMiningRunner::class);
        $cacheKey = $runner->cacheKey('association', '2026-01-01', '2026-01-31');

        Cache::put($cacheKey, DataminingPayloadFixtures::association(), 3600);

        return $runner->dispatch('association', '2026-01-01', '2026-01-31');
    }
}
