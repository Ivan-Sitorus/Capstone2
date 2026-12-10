<?php

namespace App\Services\Datamining;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use App\Support\OpportunisticThrottle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Satu unit idempotent yang menandai run data mining `running` yatim gagal.
 *
 * Dipanggil dari dua pintu:
 * - command terjadwal `datamining:prune` (VPS/ops);
 * - awal `DataMiningRunner::dispatch()` secara opportunistic, karena Vercel
 *   tidak menjalankan scheduler.
 *
 * Correctness: markStaleMiningRunsFailed() adalah satu conditional UPDATE.
 * Subquery hanya memilih kandidat; WHERE luar mengulang filter status dan
 * `created_at`, sehingga dua proses yang berlomba hanya mengubah tiap baris
 * sekali. Throttle pada jalur opportunistic hanyalah penghemat biaya
 * per-proses, bukan kunci kebenaran.
 */
final class StaleRunReaper
{
    /**
     * Margin setelah timeout pipeline sebelum run dianggap yatim, dalam detik.
     * Memberi ruang untuk penulisan status terakhir dan clock skew.
     */
    public const STALE_MARGIN_SECONDS = 300;

    /** Jeda minimum antar sapuan opportunistic per proses. */
    public const SWEEP_INTERVAL_SECONDS = 60;

    /** Jumlah maksimum baris yang disapu satu request agar tetap murah. */
    public const SWEEP_LIMIT = 100;

    private const THROTTLE_KEY = 'datamining.stale-runs';

    /**
     * Batas umur efektif: timeout pipeline profil aktif + margin.
     */
    public function staleThresholdSeconds(): int
    {
        return max(0, MiningClient::pipelineTimeoutSeconds()) + self::STALE_MARGIN_SECONDS;
    }

    /**
     * Sapu run yatim pada request path paling sering sekali per interval.
     * Kegagalan maintenance tidak boleh menggagalkan dispatch run baru.
     */
    public function reapOpportunistically(): int
    {
        try {
            $olderThanSeconds = $this->staleThresholdSeconds();

            // Probe murah dulu: bila tidak ada kandidat, jendela throttle tidak
            // dikonsumsi sehingga run yang menjadi yatim sesaat kemudian tetap
            // disapu pada dispatch berikutnya.
            if (! $this->hasStaleMiningRuns($olderThanSeconds)) {
                return 0;
            }

            if (! OpportunisticThrottle::allows(self::THROTTLE_KEY, self::SWEEP_INTERVAL_SECONDS)) {
                return 0;
            }

            return $this->markStaleMiningRunsFailed($olderThanSeconds, self::SWEEP_LIMIT);
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }

    /**
     * Tandai paling banyak $limit run `running` yang lebih tua dari threshold.
     *
     * Satu conditional UPDATE dengan filter yang diulang di WHERE luar; aman
     * dipanggil berulang dan dari beberapa proses sekaligus.
     */
    public function markStaleMiningRunsFailed(int $olderThanSeconds, int $limit): int
    {
        $limit = max(1, $limit);
        $cutoff = now()->subSeconds(max(0, $olderThanSeconds));

        $query = DataminingRun::query();
        self::applyStaleRunningConditions($query, $cutoff);

        return $query
            ->whereIn('id', function (QueryBuilder $candidates) use ($cutoff, $limit): void {
                $candidates->select('id')
                    ->from('datamining_runs');

                self::applyStaleRunningConditions($candidates, $cutoff);
                $candidates->orderBy('id')->limit($limit);
            })
            ->update([
                'status' => DataminingRunStatus::Failed->value,
                'error' => sprintf(
                    'Run tidak selesai dalam batas waktu pipeline %d detik; ditandai gagal oleh pembersihan run yatim.',
                    MiningClient::pipelineTimeoutSeconds(),
                ),
            ]);
    }

    /**
     * Hitung kandidat untuk mode dry-run command; tidak mengubah baris.
     */
    public function countStaleMiningRuns(int $olderThanSeconds): int
    {
        $query = DataminingRun::query();
        self::applyStaleRunningConditions(
            $query,
            now()->subSeconds(max(0, $olderThanSeconds)),
        );

        return $query->count();
    }

    /**
     * Probe murah sebelum sapuan opportunistic dijalankan.
     */
    public function hasStaleMiningRuns(int $olderThanSeconds): bool
    {
        $query = DataminingRun::query();
        self::applyStaleRunningConditions(
            $query,
            now()->subSeconds(max(0, $olderThanSeconds)),
        );

        return $query->exists();
    }

    private static function applyStaleRunningConditions(
        Builder|QueryBuilder $query,
        CarbonInterface $cutoff,
    ): void {
        $query->where('status', DataminingRunStatus::Running->value)
            ->where('created_at', '<=', $cutoff);
    }
}
