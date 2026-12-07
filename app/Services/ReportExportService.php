<?php

namespace App\Services;

use App\Enums\ReportExportStatus;
use App\Exports\ReportType;
use App\Jobs\GenerateReportExportJob;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Membuat permintaan ekspor dan menyediakan signed URL unduhan sementara.
 *
 * Transaction: no.
 * Side effects: report_exports, queued GenerateReportExportJob.
 * Caller: ExportReports page, ReportExportHistory.
 */
class ReportExportService
{
    /**
     * Buat catatan ekspor lalu kirim pekerjaan ke queue `exports`.
     *
     * Halaman admin tidak pernah menjalankan job secara langsung: worker
     * terpisah yang mengonsumsi queue ini agar request HTTP tetap singkat.
     */
    public function request(ReportType $type, string $startDate, string $endDate, User $user): ReportExport
    {
        $export = ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => $type->value,
            'date_from' => $startDate,
            'date_to' => $endDate,
            'status' => ReportExportStatus::Pending,
            'disk' => (string) config('filesystems.export_disk', 'exports'),
        ]);

        GenerateReportExportJob::dispatch($export);

        return $export;
    }

    /**
     * URL unduh bertanda tangan berumur pendek untuk ekspor yang sudah selesai
     * dan belum kedaluwarsa. `null` berarti halaman tidak boleh menampilkan
     * tautan unduh.
     *
     * Transaction: no (read-only).
     * Side effects: none (generates a signed URL, no storage/DB writes).
     * Caller: ReportExportHistory, export download flow.
     */
    public function temporaryDownloadUrl(ReportExport $export): ?string
    {
        if (! $export->isDownloadable()) {
            return null;
        }

        return URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            // Route ini di-bind oleh `public_id` (HasPublicId); memakai primary
            // key numerik akan menghasilkan URL bertanda tangan yang 404.
            ['reportExport' => $export->getRouteKey()],
        );
    }
}
