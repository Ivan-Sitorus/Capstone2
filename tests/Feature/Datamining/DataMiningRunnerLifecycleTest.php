<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Services\DataMiningFingerprint;
use App\Services\DataMiningRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Run yang sudah dibuat tidak boleh tertinggal `running` saat kegagalan
 * terjadi sebelum `execute()` (misalnya fingerprint atau cache gagal).
 */
class DataMiningRunnerLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_pre_execute_runtime_failure_marks_the_run_failed_and_returns_it(): void
    {
        $this->failFingerprintWith(new RuntimeException('Fingerprint data mining gagal.'));

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-31',
        );

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Fingerprint data mining gagal.', (string) $run->error);
        $this->assertSame(1, DataminingRun::query()->count());
        $this->assertSame(1, DataminingRun::query()->where('status', 'failed')->count());
        $this->assertSame(0, DataminingRun::query()->where('status', 'running')->count());
    }

    public function test_pre_execute_unexpected_throwable_marks_the_run_failed_and_propagates(): void
    {
        $this->failFingerprintWith(new LogicException('Boom sebelum execute.'));

        try {
            app(DataMiningRunner::class)->dispatch(
                'association',
                '2026-01-01',
                '2026-01-31',
            );

            $this->fail('Throwable tak terduga harus tetap dilempar ke caller.');
        } catch (LogicException $exception) {
            $this->assertSame('Boom sebelum execute.', $exception->getMessage());
        }

        $run = DataminingRun::query()->sole();

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Boom sebelum execute.', (string) $run->error);
    }

    private function failFingerprintWith(Throwable $exception): void
    {
        $fingerprints = Mockery::mock(DataMiningFingerprint::class);
        $fingerprints->shouldReceive('for')->once()->andThrow($exception);

        $this->app->instance(DataMiningFingerprint::class, $fingerprints);
    }
}
