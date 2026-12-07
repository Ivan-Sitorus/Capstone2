<?php

namespace App\Services;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Services\Datamining\DatasetQuery;
use App\Services\Datamining\MiningClient;
use App\Services\Datamining\RunRecorder;
use App\Support\DataminingCacheKey;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\QueryGuard;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Orkestrator pembuatan run data mining: validasi batas, cache, dispatch job,
 * dan kontrak HTTP stateless ke service Python.
 *
 * Query dataset dipisah ke DatasetQuery, kontrak HTTP ke MiningClient, dan
 * pencatatan status ke RunRecorder. Kelas ini menjaga urutan orkestrasi dan
 * public API yang dipakai Filament/job.
 *
 * Transaction: no (create run + cache + queue / HTTP execute).
 * Side effects: datamining_runs, cache data mining, queued RunDataMiningJob.
 * Caller: Filament DataminingRunAction; RunDataMiningJob.
 *
 * P4-05 contract: Python is stateless compute. Laravel reads and bounds the
 * dataset, sends it inside the request body, and persists the returned payload
 * v2 itself. No DB credentials or adapters are sent to Python.
 */
class DataMiningRunner
{
    /**
     * Tipe yang memakai pipeline Prophet di sisi Python.
     *
     * @var list<string>
     */
    public const PROPHET_TYPES = ['prediction', 'prediction-bahan-baku'];

    /**
     * Tipe yang memakai batas rentang training, bukan forecast.
     *
     * @var list<string>
     */
    public const TRAINING_TYPES = ['clustering', 'clustering-bahan-baku', 'association'];

    /**
     * Versi bentuk dataset yang dikirim ke Python.
     */
    public const DATASET_SCHEMA_VERSION = DatasetQuery::SCHEMA_VERSION;

    /**
     * Batas baris dataset per request. Laravel berhenti membaca (cursor)
     * begitu batas ini tercapai supaya service Python tidak menerima dataset
     * tak terbatas.
     */
    public const MAX_DATASET_ROWS = DatasetQuery::MAX_ROWS;

    public function __construct(
        private readonly DataMiningFingerprint $fingerprints,
        private readonly DatasetQuery $datasets,
        private readonly MiningClient $client,
        private readonly RunRecorder $recorder,
    ) {}

    /**
     * Header autentikasi service Python. Kosong bila secret belum diisi;
     * service Python akan menolak permintaan tanpa header tersebut.
     *
     * @return array<string, string>
     */
    public static function authHeaders(): array
    {
        return MiningClient::authHeaders();
    }

    public function dispatch(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): DataminingRun {
        $selection ??= DataminingSelection::none();

        $this->assertAllowed($type, $dateFrom, $dateTo);

        $run = $this->recorder->start($type, $dateFrom, $dateTo, $selection);

        // Fingerprint dihitung sekali dan dipakai ulang oleh job, sehingga key
        // cache lokal dan key yang dikembalikan Python selalu identik.
        $cacheKey = $this->cacheKeyObject($type, $dateFrom, $dateTo, $selection);

        $cached = Cache::get($cacheKey->toString());

        if (is_array($cached)) {
            // Cache lama bisa berisi payload v1. Hanya payload v2 yang
            // diadopsi; bentuk lain dibuang tanpa fallback dan run tetap
            // dikirim ke pipeline.
            $canonical = DataminingPayload::parse($cached, $type);

            if ($canonical !== null) {
                return $this->recorder->adoptCached($run, $canonical);
            }

            Cache::forget($cacheKey->toString());
        }

        RunDataMiningJob::dispatch(
            $run->id,
            $cacheKey->toString(),
            $cacheKey->fingerprint,
            $cacheKey->codeVersion,
        );

        return $run;
    }

    /**
     * Kontrak job: baca dataset bounded, panggil Python, simpan payload v2.
     *
     * Method ini tidak dipanggil dari `dispatch()` karena eksekusi tetap
     * berjalan di queue `datamining`; RunDataMiningJob memanggil `execute()`
     * dengan id run dan cache key yang sudah dimilikinya.
     *
     * @throws RuntimeException saat timeout, koneksi gagal, HTTP gagal, atau
     *                          respons bukan payload v2 yang valid.
     */
    public function execute(
        DataminingRun $run,
        string $cacheKey,
        string $fingerprint = '-',
        string $codeVersion = '3a',
    ): DataminingRun {
        try {
            $parameters = $run->parameters ?? [];

            $selection = DataminingSelection::fromInput(
                $parameters['menu_ids'] ?? [],
                $parameters['ingredient_ids'] ?? [],
                $parameters['horizon_days'] ?? null,
            );

            $dataset = $this->datasets->datasetFor(
                $run->type,
                $parameters['date_from'] ?? null,
                $parameters['date_to'] ?? null,
                $selection,
            );

            $body = $this->client->pipelineRequest(
                $run,
                $dataset,
                $selection,
                $fingerprint,
                $codeVersion,
            );

            $result = $this->client->send($body);

            $payload = DataminingPayload::parse($result['payload'], $run->type);

            if ($payload === null) {
                throw new RuntimeException(
                    'Payload data mining v2 tidak valid; hasil tidak disimpan.',
                );
            }

            $this->recorder->complete($run, $payload);

            $adoptedKey = $result['cache_key'];

            $this->recorder->cache(
                $adoptedKey !== '' ? $adoptedKey : $cacheKey,
                $payload,
            );

            return $run->refresh();
        } catch (Throwable $exception) {
            if ($run->status !== DataminingRunStatus::Completed->value) {
                $this->recorder->fail($run, $this->client->exceptionMessage($exception));
            }

            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                $this->client->exceptionMessage($exception),
                0,
                $exception,
            );
        }
    }

    /**
     * Bentuk request HTTP ke service Python. Dataset sudah bounded dan
     * terfilter; tidak ada kredensial/DSN database di body.
     *
     * @param  array{schema_version?: int, rows: list<array<string, mixed>>, total_transactions?: int|null}  $dataset
     * @return array<string, mixed>
     */
    public function pipelineRequest(
        DataminingRun $run,
        array $dataset,
        DataminingSelection $selection,
        string $fingerprint = '-',
        string $codeVersion = '3a',
    ): array {
        return $this->client->pipelineRequest(
            $run,
            $dataset,
            $selection,
            $fingerprint,
            $codeVersion,
        );
    }

    /**
     * Baca dataset bounded dari database Laravel. Tidak ada koneksi DB di
     * service Python; semua query memakai cursor/chunk dan batas tanggal.
     *
     * @return array{schema_version: int, rows: list<array<string, mixed>>, total_transactions: int}
     */
    public function datasetFor(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): array {
        return $this->datasets->datasetFor($type, $dateFrom, $dateTo, $selection);
    }

    /**
     * Validasi feature flag, mode degradasi, dan batas rentang sebelum run
     * dibuat. Semua pesan memakai bahasa Indonesia dan membawa status HTTP
     * yang sesuai bila dilempar dari request HTTP.
     */
    public function assertAllowed(string $type, ?string $dateFrom = null, ?string $dateTo = null): void
    {
        if (! Feature::enabled('datamining')) {
            throw new QueryTooLargeException('Fitur data mining sedang dinonaktifkan.', 404);
        }

        if (! LimitGuard::allowsHeavyAnalytics()) {
            throw new QueryTooLargeException(
                'Data mining ditunda sementara karena server berada pada mode '
                .LimitGuard::label().'. Coba lagi saat mode Normal.',
                503,
            );
        }

        $maxDays = in_array($type, self::TRAINING_TYPES, true)
            ? (int) config('limits.datamining_training_max_days')
            : (int) config('limits.datamining_forecast_max_days');

        QueryGuard::assertDateRange($dateFrom, $dateTo, $maxDays);
    }

    public function cacheKey(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): string {
        return $this->cacheKeyObject($type, $dateFrom, $dateTo, $selection)->toString();
    }

    private function cacheKeyObject(
        string $type,
        ?string $dateFrom,
        ?string $dateTo,
        ?DataminingSelection $selection,
    ): DataminingCacheKey {
        return new DataminingCacheKey(
            $type,
            $dateFrom,
            $dateTo,
            $selection ?? DataminingSelection::none(),
            trim($this->fingerprints->for($type)),
            trim((string) config('datamining.code_version', '3a')) ?: '3a',
        );
    }
}
