<?php

namespace App\Services;

use App\Enums\ReportExportStatus;
use App\Exports\ReportType;
use App\Models\ReportExport;

/**
 * Menyiapkan baris riwayat ekspor untuk halaman Filament.
 *
 * Hanya ekspor milik pengguna aktif yang dikembalikan; tautan unduh tetap
 * berupa signed URL agar kepemilikan diverifikasi lagi oleh controller.
 *
 * Transaction: no (read-only).
 * Side effects: none (read-only).
 * Caller: ExportReports page.
 */
final class ReportExportHistory
{
    public function __construct(
        private readonly ReportExportService $exportService,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forUser(?int $userId, int $limit = 10): array
    {
        if ($userId === null) {
            return [];
        }

        return ReportExport::query()
            ->where('user_id', $userId)
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (ReportExport $export): array => $this->present($export))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ReportExport $export): array
    {
        return [
            'report' => ReportType::tryFrom($export->report_type)?->label() ?? $export->report_type,
            'range' => $export->date_from->format('d M Y').' s/d '.$export->date_to->format('d M Y'),
            'status' => $export->status->value,
            'progress' => $this->progressLabel($export),
            'download' => $this->exportService->temporaryDownloadUrl($export),
        ];
    }

    private function progressLabel(ReportExport $export): string
    {
        return match ($export->status) {
            ReportExportStatus::Pending => 'Menunggu unduhan',
            ReportExportStatus::Processing => 'Sedang dialirkan',
            ReportExportStatus::Completed => ($export->isDownloadable() || $export->isStreamed())
                ? number_format((int) $export->rows, 0, ',', '.').' baris siap diunduh'
                : 'Berkas kedaluwarsa',
            ReportExportStatus::Failed => 'Gagal'.($export->error !== null ? ': '.$export->error : ''),
        };
    }
}
