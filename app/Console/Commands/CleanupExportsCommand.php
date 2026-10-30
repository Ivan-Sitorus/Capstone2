<?php

namespace App\Console\Commands;

use App\Models\ReportExport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class CleanupExportsCommand extends Command
{
    protected $signature = 'exports:cleanup {--days= : Retention period in days}';

    protected $description = 'Delete generated report exports older than the retention period';

    public function handle(): int
    {
        $days = $this->option('days');
        $days = $days === null
            ? (int) config('limits.export_retention_days', 7)
            : (int) $days;

        $days = max(1, $days);
        $cutoff = Carbon::now()->subDays($days);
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

        $this->info("Deleted {$deleted} expired export(s).");

        return self::SUCCESS;
    }
}
