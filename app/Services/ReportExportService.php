<?php

namespace App\Services;

use App\Enums\ReportExportStatus;
use App\Exports\ReportType;
use App\Jobs\GenerateReportExportJob;
use App\Models\ReportExport;
use App\Models\User;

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
}
