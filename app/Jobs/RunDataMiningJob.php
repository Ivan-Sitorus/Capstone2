<?php

namespace App\Jobs;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Models\DataminingRun;
use App\Profiles\Profile;
use App\Services\DataMiningRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Menjalankan pipeline Python stateless untuk satu datamining run dan
 * menyimpan payload v2 data-only.
 *
 * Transaction: no.
 * Side effects: HTTP POST ke service Python (lewat DataMiningRunner),
 * datamining_runs, cache payload, failed_jobs saat job gagal permanen.
 *
 * Sejak P6-13, run baru dieksekusi sinkron oleh DataMiningRunner dan tidak
 * lagi di-dispatch ke queue. Job ini dipertahankan hanya untuk menguras job
 * `datamining` yang sudah masuk antrean sebelum deploy P6-13 (misalnya di
 * VPS); jangan menambah caller dispatch baru.
 *
 * Profil deployment menentukan timeout/tries/backoff. Run yang selesai atau
 * sudah gagal bersifat terminal dan tidak boleh dijalankan ulang oleh job
 * duplikat; job unik per run mencegah dua pipeline untuk run yang sama.
 */
#[FailOnTimeout]
class RunDataMiningJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Batas waktu worker per profil: VPS 900 detik, Vercel <=780 detik.
     */
    public int $timeout;

    public int $tries;

    public int $backoff;

    public string $fingerprint = '-';

    public string $codeVersion = '3a';

    public function __construct(
        public int $runId,
        public string $cacheKey,
        string $fingerprint = '-',
        string $codeVersion = '3a',
    ) {
        $this->fingerprint = $fingerprint;
        $this->codeVersion = $codeVersion;

        $profile = Profile::fromConfig();
        $settings = self::profileSettings($profile);

        $this->timeout = max(1, (int) ($settings['timeout'] ?? config('datamining.timeout', 900)));

        // Defense-in-depth: config already caps Vercel at 780 detik, but a
        // stale config cache or manual override must not exceed Daemon limits.
        if ($profile === Profile::Vercel) {
            $this->timeout = min(780, $this->timeout);
        }

        $this->tries = max(1, (int) ($settings['tries'] ?? config('datamining.tries', 1)));
        $this->backoff = max(0, (int) ($settings['backoff'] ?? config('datamining.backoff', 60)));

        $this->onQueue((string) ($settings['queue'] ?? config('datamining.queue', 'datamining')));
    }

    /**
     * Satu job unik per run, bukan per cache key. Dua dispatch untuk run yang
     * sama tidak boleh menghasilkan dua pipeline Python.
     */
    public function uniqueId(): string
    {
        return 'datamining-run:'.$this->runId;
    }

    public function uniqueFor(): int
    {
        return max(60, (int) config('datamining.unique_for', 3600));
    }

    public function handle(): void
    {
        $run = DataminingRun::find($this->runId);

        if (! $run instanceof DataminingRun) {
            return;
        }

        // Terminal: job duplikat atau retry setelah run selesai/gagal tidak
        // boleh memanggil pipeline lagi.
        if (in_array($run->status, [
            DataminingRunStatus::Completed->value,
            DataminingRunStatus::Failed->value,
        ], true)) {
            return;
        }

        if (! self::jobEnabled()) {
            $this->markFailed(
                $run,
                'Job data mining tidak dijalankan pada profil '
                .ucfirst(Profile::fromConfig()->value)
                .'; gunakan VPS untuk mining live atau snapshot read-only.',
            );

            return;
        }

        // Lapisan kedua selain ShouldBeUnique: bila dua worker sempat
        // memegang payload job yang sama, hanya satu yang menjalankan pipeline.
        $lock = Cache::lock('datamining-run:'.$this->runId, max(60, $this->timeout + 120));

        if (! $lock->get()) {
            return;
        }

        try {
            $parameters = $run->parameters ?? [];

            // Flag/mode/batas bisa berubah setelah job masuk antrean; validasi
            // ulang agar run tidak memanggil pipeline saat fitur dimatikan atau
            // server sedang dalam mode degradasi.
            try {
                app(DataMiningRunner::class)->assertAllowed(
                    $run->type,
                    $parameters['date_from'] ?? null,
                    $parameters['date_to'] ?? null,
                );
            } catch (QueryTooLargeException $e) {
                $this->markFailed($run, $e->getMessage());

                return;
            }

            try {
                app(DataMiningRunner::class)->execute(
                    $run,
                    $this->cacheKey,
                    $this->fingerprint,
                    $this->codeVersion,
                );
            } catch (QueryTooLargeException $e) {
                // execute() sudah menandai run failed; ini kegagalan input
                // yang tidak perlu masuk failed_jobs worker.
                $run->refresh();

                if (! $run->isFinished()) {
                    $this->markFailed($run, $e->getMessage());
                }

                return;
            } catch (Throwable $e) {
                report($e);

                $run->refresh();

                if (! $run->isFinished()) {
                    $this->markFailed($run, $this->failureMessage($e));
                }

                // Biarkan worker mencatat failed_jobs; run sendiri sudah
                // membawa pesan error yang bisa ditindaklanjuti pengguna.
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Dipanggil worker saat job gagal permanen, termasuk timeout yang
     * mematikan proses sebelum catch di handle() sempat berjalan.
     */
    public function failed(?Throwable $e): void
    {
        $run = DataminingRun::find($this->runId);

        if (! $run instanceof DataminingRun || $run->isFinished()) {
            return;
        }

        $this->markFailed($run, $this->failureMessage($e));
    }

    /**
     * @return array<string, mixed>
     */
    private static function profileSettings(?Profile $profile = null): array
    {
        $profile ??= Profile::fromConfig();
        $settings = config('datamining.profiles.'.$profile->value);

        if (! is_array($settings)) {
            $settings = [
                'job_enabled' => true,
                'queue' => config('datamining.queue', 'datamining'),
                'timeout' => config('datamining.timeout', 900),
                'tries' => config('datamining.tries', 1),
                'backoff' => config('datamining.backoff', 60),
            ];
        }

        return $settings;
    }

    private static function jobEnabled(): bool
    {
        return (bool) (self::profileSettings()['job_enabled'] ?? true);
    }

    private function markFailed(DataminingRun $run, string $message): void
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Failed->value,
            'error' => mb_substr(
                $message !== '' ? $message : 'Job data mining gagal tanpa pesan error.',
                0,
                2000,
            ),
        ])->save();
    }

    private function failureMessage(?Throwable $e): string
    {
        if ($e instanceof TimeoutExceededException) {
            return "Job data mining melebihi batas waktu {$this->timeout} detik; "
                .'run ditandai gagal tanpa hasil parsial.';
        }

        if ($e instanceof MaxAttemptsExceededException) {
            return "Job data mining gagal setelah batas percobaan ({$this->tries} kali); "
                .'periksa log worker untuk penyebabnya.';
        }

        $message = $e?->getMessage();
        $message = is_string($message) ? trim($message) : '';

        return $message !== ''
            ? mb_substr($message, 0, 2000)
            : 'Job data mining gagal tanpa pesan error.';
    }
}
