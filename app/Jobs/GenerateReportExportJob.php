<?php

namespace App\Jobs;

use App\Exports\ExportLimits;
use App\Exports\ReportType;
use App\Models\ReportExport;
use App\Support\QueryGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Menulis XLSX ekspor ke disk dan memperbarui status catatan ekspor.
 *
 * Transaction: no.
 * Side effects: report_exports, file on the export disk, temporary file.
 * Caller: ReportExportService (queue `exports`).
 */
class GenerateReportExportJob implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'exports';

    /**
     * Batas waktu worker (detik). Diisi dari config saat job dibuat agar
     * profil deployment bisa menaikkannya tanpa mengubah kode; ekspor 590k
     * baris berjalan di queue, bukan di request HTTP.
     */
    public int $timeout;

    public int $tries = 1;

    public function __construct(public ReportExport $reportExport)
    {
        $this->timeout = max(60, ExportLimits::fromConfig()->jobTimeout);
        $this->onQueue(self::QUEUE);
    }

    /**
     * Tulis berkas XLSX ke disk privat dan perbarui status catatan ekspor.
     */
    public function handle(): void
    {
        $record = $this->reportExport;

        $type = ReportType::tryFrom($record->report_type)
            ?? throw new InvalidArgumentException("Unknown report type [{$record->report_type}].");

        $limits = ExportLimits::fromConfig();

        $this->assertValidDateRange($record, $limits);

        $record->markProcessing();

        $filename = sprintf(
            '%s_%s_%s_%s.xlsx',
            $type->filenamePrefix(),
            $record->date_from->toDateString(),
            $record->date_to->toDateString(),
            Str::lower(Str::random(10)),
        );

        $tmp = null;
        $disk = null;

        try {
            $disk = Storage::disk($record->disk);
            $tmp = tempnam(sys_get_temp_dir(), 'minepos_export_');

            if ($tmp === false) {
                throw new RuntimeException('Unable to create a temporary export file.');
            }

            $exporter = $type->exporter();
            $exporter->export($tmp, $record->date_from->toDateString(), $record->date_to->toDateString());

            $stream = fopen($tmp, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Unable to read the generated export file.');
            }

            try {
                $stored = $disk->put($filename, $stream);
            } finally {
                fclose($stream);
            }

            if (! $stored) {
                throw new RuntimeException("Unable to store the export on disk [{$record->disk}].");
            }

            $record->markCompleted($filename, $exporter->rowCount());
        } catch (Throwable $e) {
            if ($disk !== null) {
                $disk->delete($filename);
            }

            $record->markFailed($e->getMessage());

            throw $e;
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function assertValidDateRange(ReportExport $record, ExportLimits $limits): void
    {
        if ($record->date_to->lessThan($record->date_from)) {
            throw new InvalidArgumentException('End date must be on or after start date.');
        }

        // Batas yang sama dengan halaman export; config dibaca ulang di job
        // karena antrean bisa berjalan di proses/instance lain.
        QueryGuard::assertDateRange(
            $record->date_from->toDateString(),
            $record->date_to->toDateString(),
            $limits->maxDays,
        );
    }

    public function failed(?Throwable $e): void
    {
        $this->reportExport->markFailed($e?->getMessage() ?? 'Export job failed.');
    }
}
