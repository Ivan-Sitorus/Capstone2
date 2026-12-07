<?php

namespace App\Services;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Support\DataminingCacheKey;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\QueryGuard;
use Illuminate\Support\Facades\Cache;

/**
 * Pintu masuk pembuatan run data mining: validasi batas, cache, dan dispatch job.
 *
 * Transaction: no (create run + cache + queue).
 * Side effects: datamining_runs, cache data mining, queued RunDataMiningJob.
 * Caller: Filament DataminingRunAction; RunDataMiningJob (assertAllowed).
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

    public function __construct(private readonly DataMiningFingerprint $fingerprints) {}

    /**
     * Header autentikasi service Python. Kosong bila secret belum diisi;
     * service Python akan menolak permintaan tanpa header tersebut.
     *
     * @return array<string, string>
     */
    public static function authHeaders(): array
    {
        $key = (string) config('datamining.api_key', '');

        return $key === '' ? [] : ['X-API-Key' => $key];
    }

    public function dispatch(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): DataminingRun {
        $selection ??= DataminingSelection::none();

        $this->assertAllowed($type, $dateFrom, $dateTo);

        $run = DataminingRun::create([
            'type' => $type,
            'status' => DataminingRunStatus::Running->value,
            'parameters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                ...$selection->toArray(),
            ],
        ]);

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
                $run->forceFill([
                    'status' => DataminingRunStatus::Completed->value,
                    'payload' => $canonical,
                    'error' => null,
                ])->save();

                return $run->refresh();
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
