<?php

namespace App\Services\Datamining;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use App\Support\DataminingSelection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Pencatat status run data mining dan adopsi payload kanonis.
 *
 * Semua perubahan status memakai forceFill + save; kegagalan cache tidak
 * membatalkan run yang payload v2-nya sudah tersimpan.
 */
final class RunRecorder
{
    public function start(
        string $type,
        ?string $dateFrom,
        ?string $dateTo,
        DataminingSelection $selection,
    ): DataminingRun {
        return DataminingRun::create([
            'type' => $type,
            'status' => DataminingRunStatus::Running->value,
            'parameters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                ...$selection->toArray(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $canonical
     */
    public function adoptCached(DataminingRun $run, array $canonical): DataminingRun
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Completed->value,
            'payload' => $canonical,
            'error' => null,
        ])->save();

        return $run->refresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function complete(DataminingRun $run, array $payload): void
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Completed->value,
            'payload' => $payload,
            'error' => null,
        ])->save();
    }

    public function fail(DataminingRun $run, string $message): void
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Failed->value,
            'error' => mb_substr($message, 0, 2000),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function cache(string $key, array $payload): void
    {
        try {
            Cache::put(
                $key,
                $payload,
                now()->addSeconds((int) config('datamining.cache_ttl', 3600)),
            );
        } catch (Throwable) {
            // Cache adalah optimasi; kegagalan cache tidak boleh membatalkan
            // run yang payload v2-nya sudah tersimpan.
        }
    }
}
