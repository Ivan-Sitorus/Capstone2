<?php

namespace App\Jobs;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Models\DataminingRun;
use App\Services\DataMiningRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Menjalankan pipeline Python untuk satu datamining run dan menyimpan payload.
 *
 * Transaction: no.
 * Side effects: HTTP POST to the Python service, datamining_runs, cache.
 * Caller: DataMiningRunner (queue `datamining`).
 */
class RunDataMiningJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $tries = 1;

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
        $this->timeout = (int) config('datamining.timeout', 900);
        $this->onQueue((string) config('datamining.queue', 'datamining'));
    }

    public function handle(): void
    {
        $run = DataminingRun::find($this->runId);

        if (! $run || $run->status === DataminingRunStatus::Completed->value) {
            return;
        }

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
            $response = Http::timeout((int) config('datamining.timeout', 900))
                ->acceptJson()
                ->withHeaders(DataMiningRunner::authHeaders())
                ->post(config('datamining.url').'/run', [
                    'run_id' => $run->id,
                    'type' => $run->type,
                    'date_from' => $parameters['date_from'] ?? null,
                    'date_to' => $parameters['date_to'] ?? null,
                    'menu_ids' => array_values((array) ($parameters['menu_ids'] ?? [])),
                    'ingredient_ids' => array_values((array) ($parameters['ingredient_ids'] ?? [])),
                    'horizon_days' => (int) ($parameters['horizon_days'] ?? 2),
                    'fingerprint' => $this->fingerprint,
                    'code_version' => $this->codeVersion,
                ]);

            $run->refresh();

            // Python commits datamining_runs sebelum merespons; beri jeda
            // singkat agar pembacaan tidak menangkap status lama.
            for ($attempt = 0; $attempt < 3 && $run->status === DataminingRunStatus::Running->value; $attempt++) {
                usleep(200_000);
                $run->refresh();
            }

            if ($run->status === DataminingRunStatus::Completed->value && is_array($run->payload)) {
                // Python adalah sumber kebenaran format key (termasuk selection
                // dan horizon); pakai header bila tersedia agar put dan lookup
                // Laravel tidak menyimpang dari kontrak T16.
                $adoptedKey = trim((string) $response->header('X-Datamining-Cache-Key'));

                Cache::put(
                    $adoptedKey !== '' ? $adoptedKey : $this->cacheKey,
                    $run->payload,
                    now()->addSeconds((int) config('datamining.cache_ttl', 3600)),
                );

                return;
            }

            if ($run->status === DataminingRunStatus::Running->value) {
                $this->markFailed($run, $response->successful()
                    ? 'Pipeline selesai tanpa payload.'
                    : 'Pipeline gagal (HTTP '.$response->status().').');
            }
        } catch (Throwable $e) {
            report($e);

            $run->refresh();

            if ($run->status === DataminingRunStatus::Running->value) {
                $this->markFailed($run, $e->getMessage());
            }
        }
    }

    private function markFailed(DataminingRun $run, string $message): void
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Failed->value,
            'error' => mb_substr($message, 0, 2000),
        ])->save();
    }
}
