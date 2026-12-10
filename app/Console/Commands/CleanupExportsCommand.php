<?php

namespace App\Console\Commands;

use App\Models\ReportExport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class CleanupExportsCommand extends Command
{
    protected $signature = 'exports:cleanup {--days= : Retention period in days}';

    protected $description = 'Mark abandoned exports failed and delete generated report exports older than the retention period';

    public function handle(): int
    {
        $days = $this->option('days');
        $days = $days === null
            ? (int) config('limits.export_retention_days', 7)
            : (int) $days;

        $days = max(1, $days);
        $cutoff = Carbon::now()->subDays($days);
        $stale = $this->markStaleExports();
        $deleted = 0;

        ReportExport::query()
            ->where('created_at', '<=', $cutoff)
            ->chunkById(100, function ($exports) use (&$deleted): void {
                foreach ($exports as $export) {
                    if ($export->path !== null) {
                        Storage::disk($export->disk)->delete($export->path);
                    }

                    $export->delete();
                    $deleted++;
                }
            });

        if ($stale > 0) {
            $this->info("Marked {$stale} stale export(s) as failed.");
        }

        $this->info("Deleted {$deleted} expired export(s).");

        return self::SUCCESS;
    }

    /**
     * Pakai unit yang sama dengan jalur request agar tidak ada logika ganda.
     * Batch diulang sampai habis, lalu retensi berjalan seperti biasa.
     */
    private function markStaleExports(): int
    {
        $marked = 0;

        do {
            $batch = ReportExport::markStaleExportsFailed(
                ReportExport::STALE_PROCESSING_SECONDS,
                500,
            );
            $marked += $batch;
        } while ($batch === 500);

        return $marked;
    }
}
