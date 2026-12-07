<?php

namespace App\Console\Commands;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Prune run data mining lama.
 *
 * Hanya baris `datamining_runs` yang dihapus. Payload v2 menyimpan chart
 * sebagai spec JSON, jadi tidak ada file chart/gambar yang perlu atau boleh
 * dihapus oleh command ini.
 */
class PruneDataminingRuns extends Command
{
    public const RETENTION_DAYS = 90;

    public const KEEP_PER_TYPE = 3;

    protected $signature = 'datamining:prune
        {--dry-run : Hitung run yang akan dihapus tanpa menghapus}
        {--days= : Retensi run dalam hari (default 90)}
        {--keep= : Jumlah run terbaru yang disimpan per tipe (default 3)}';

    protected $description = 'Hapus run data mining lebih dari 90 hari atau di luar 3 run terbaru per tipe';

    public function handle(): int
    {
        $days = $this->option('days') === null
            ? self::RETENTION_DAYS
            : max(1, (int) $this->option('days'));
        $keep = $this->option('keep') === null
            ? self::KEEP_PER_TYPE
            : max(1, (int) $this->option('keep'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = Carbon::now()->subDays($days);

        $ids = $this->prunableIds($cutoff, $keep);
        $deleted = count($ids);

        if (! $dryRun && $ids !== []) {
            foreach (array_chunk($ids, 200) as $chunk) {
                DataminingRun::query()->whereIn('id', $chunk)->delete();
            }
        }

        $this->info(($dryRun ? 'Would delete ' : 'Deleted ')."{$deleted} datamining run(s).");

        return self::SUCCESS;
    }

    /**
     * Id run yang memenuhi salah satu aturan retensi: lebih tua dari cutoff
     * atau bukan bagian dari `$keep` run terbaru per tipe. Run yang masih
     * berjalan tidak pernah dihapus.
     *
     * @return list<int>
     */
    private function prunableIds(Carbon $cutoff, int $keep): array
    {
        $ids = DataminingRun::query()
            ->where('created_at', '<', $cutoff)
            ->where('status', '!=', DataminingRunStatus::Running->value)
            ->pluck('id')
            ->all();

        $types = DataminingRun::query()
            ->select('type')
            ->distinct()
            ->pluck('type');

        foreach ($types as $type) {
            $keptIds = DataminingRun::query()
                ->where('type', $type)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($keep)
                ->pluck('id')
                ->all();

            $query = DataminingRun::query()
                ->where('type', $type)
                ->where('status', '!=', DataminingRunStatus::Running->value);

            if ($keptIds !== []) {
                $query->whereNotIn('id', $keptIds);
            }

            $ids = array_merge($ids, $query->pluck('id')->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
