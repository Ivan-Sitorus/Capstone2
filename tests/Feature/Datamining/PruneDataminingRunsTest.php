<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneDataminingRunsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-07 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeRun(string $type, string $createdAt, string $status = 'completed'): DataminingRun
    {
        $run = DataminingRun::create([
            'type' => $type,
            'status' => $status,
            'parameters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'],
        ]);

        DB::table('datamining_runs')->where('id', $run->id)->update(['created_at' => $createdAt]);

        return $run->refresh();
    }

    public function test_prune_deletes_runs_older_than_90_days(): void
    {
        $old = $this->makeRun('association', '2026-08-01 12:00:00');
        $recent = $this->makeRun('association', '2026-12-01 12:00:00');

        $this->artisan('datamining:prune')
            ->expectsOutputToContain('Deleted 1 datamining run(s).')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('datamining_runs', ['id' => $old->id]);
        $this->assertDatabaseHas('datamining_runs', ['id' => $recent->id]);
    }

    public function test_prune_keeps_only_three_runs_per_type(): void
    {
        $predictionRuns = [];
        $associationRuns = [];

        foreach (range(1, 5) as $day) {
            $predictionRuns[] = $this->makeRun('prediction', '2026-12-0'.$day.' 12:00:00');
        }

        foreach (range(1, 4) as $day) {
            $associationRuns[] = $this->makeRun('association', '2026-11-0'.$day.' 12:00:00');
        }

        $this->artisan('datamining:prune')
            ->expectsOutputToContain('Deleted 3 datamining run(s).')
            ->assertExitCode(0);

        $remainingPredictionIds = DataminingRun::query()
            ->where('type', 'prediction')
            ->orderByDesc('created_at')
            ->pluck('id')
            ->all();

        $remainingAssociationIds = DataminingRun::query()
            ->where('type', 'association')
            ->orderByDesc('created_at')
            ->pluck('id')
            ->all();

        $this->assertSame(
            array_slice(array_reverse(array_map(fn (DataminingRun $run): int => $run->id, $predictionRuns)), 0, 3),
            $remainingPredictionIds,
        );
        $this->assertSame(
            array_slice(array_reverse(array_map(fn (DataminingRun $run): int => $run->id, $associationRuns)), 0, 3),
            $remainingAssociationIds,
        );
        $this->assertSame(6, DataminingRun::query()->count());
    }

    public function test_dry_run_reports_without_deleting(): void
    {
        foreach (range(1, 5) as $day) {
            $this->makeRun('prediction', '2026-12-0'.$day.' 12:00:00');
        }

        $this->artisan('datamining:prune', ['--dry-run' => true])
            ->expectsOutputToContain('Would delete 2 datamining run(s).')
            ->assertExitCode(0);

        $this->assertSame(5, DataminingRun::query()->count());
    }

    public function test_running_runs_are_not_deleted_while_they_can_still_be_in_progress(): void
    {
        config(['datamining.timeout' => 60]);

        // 60s timeout + 300s margin: one minute old is still inside the
        // pipeline window and must survive both the stale sweep and pruning.
        $running = $this->makeRun('prediction', '2026-12-07 11:59:00', 'running');

        foreach (range(1, 4) as $day) {
            $this->makeRun('prediction', '2026-12-0'.$day.' 12:00:00');
        }

        $this->artisan('datamining:prune')->assertExitCode(0);

        $this->assertDatabaseHas('datamining_runs', ['id' => $running->id, 'status' => 'running']);
        $this->assertSame(3, DataminingRun::query()->count());
    }

    public function test_prune_marks_running_runs_stale_after_the_pipeline_timeout_and_margin(): void
    {
        config(['datamining.timeout' => 60]);

        // 60s timeout + 300s margin = 360s. Ten minutes is stale; one minute
        // is still within the pipeline window.
        $stale = $this->makeRun('prediction', '2026-12-07 11:50:00', 'running');
        $fresh = $this->makeRun('prediction', '2026-12-07 11:59:00', 'running');

        $this->artisan('datamining:prune')
            ->expectsOutputToContain('Marked 1 stale datamining run(s) as failed.')
            ->assertExitCode(0);

        $stale->refresh();
        $fresh->refresh();

        $this->assertSame('failed', $stale->status);
        $this->assertStringContainsString('batas waktu pipeline 60 detik', (string) $stale->error);
        $this->assertSame('running', $fresh->status);
    }

    public function test_dry_run_reports_stale_running_runs_without_updating_them(): void
    {
        config(['datamining.timeout' => 60]);

        $stale = $this->makeRun('prediction', '2026-12-07 11:50:00', 'running');

        $this->artisan('datamining:prune', ['--dry-run' => true])
            ->expectsOutputToContain('Would mark 1 stale datamining run(s) as failed.')
            ->assertExitCode(0);

        $this->assertSame('running', $stale->refresh()->status);
    }

    public function test_prune_deletes_rows_only_and_never_touches_chart_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('datamining/chart.png', 'png');
        Storage::disk('local')->put('datamining/chart.svg', '<svg></svg>');

        $old = $this->makeRun('clustering', '2026-08-01 12:00:00');

        $this->artisan('datamining:prune')->assertExitCode(0);

        $this->assertDatabaseMissing('datamining_runs', ['id' => $old->id]);
        $this->assertTrue(Storage::disk('local')->exists('datamining/chart.png'));
        $this->assertTrue(Storage::disk('local')->exists('datamining/chart.svg'));
        $this->assertCount(2, Storage::disk('local')->allFiles('datamining'));
        $this->assertNull(config('filesystems.disks.datamining'));

        $source = (string) file_get_contents(app_path('Console/Commands/PruneDataminingRuns.php'));

        $this->assertStringNotContainsString('Storage::', $source);
        $this->assertStringNotContainsString('File::', $source);
        $this->assertStringNotContainsString('unlink(', $source);
        $this->assertStringNotContainsString('glob(', $source);
    }
}
