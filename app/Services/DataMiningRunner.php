<?php

namespace App\Services;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\QueryGuard;
use Illuminate\Support\Facades\Cache;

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

    public function dispatch(string $type, ?string $dateFrom = null, ?string $dateTo = null): DataminingRun
    {
        $this->assertAllowed($type, $dateFrom, $dateTo);

        $run = DataminingRun::create([
            'type' => $type,
            'status' => DataminingRunStatus::Running->value,
            'parameters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);

        $cacheKey = $this->cacheKey($type, $dateFrom, $dateTo);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $run->forceFill([
                'status' => DataminingRunStatus::Completed->value,
                'payload' => $cached,
                'error' => null,
            ])->save();

            return $run->refresh();
        }

        RunDataMiningJob::dispatch($run->id, $cacheKey);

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

        if (in_array($type, self::PROPHET_TYPES, true) && ! Feature::enabled('prophet')) {
            throw new QueryTooLargeException('Prediksi Prophet sedang dinonaktifkan.', 404);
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

    public function cacheKey(string $type, ?string $dateFrom = null, ?string $dateTo = null): string
    {
        return sprintf(
            'datamining:%s:%s:%s:%s:%s',
            $type,
            $dateFrom ?: '-',
            $dateTo ?: '-',
            $this->fingerprints->for($type),
            (string) config('datamining.code_version', '3a'),
        );
    }
}
