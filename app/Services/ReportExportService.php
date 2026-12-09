<?php

namespace App\Services;

use App\Enums\ReportExportStatus;
use App\Exports\ReportType;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Mencatat permintaan ekspor dan membuat URL unduhan bertanda tangan.
 *
 * Ekspor tidak lagi dikirim ke queue: halaman admin membuat baris audit
 * `pending`, lalu mengarahkan browser ke route unduhan yang menghasilkan dan
 * mengalirkan berkas secara sinkron. Service ini hanya menulis metadata dan
 * tidak menyentuh disk.
 *
 * Transaction: no.
 * Side effects: report_exports.
 * Caller: ExportReports page, ReportExportHistory.
 */
class ReportExportService
{
    /**
     * Buat catatan ekspor yang akan dialirkan oleh route unduhan.
     *
     * Baris dibuat dengan status `pending`; controller unduhan mengubahnya
     * menjadi `processing` lalu `completed` (atau `failed`). Tidak ada job,
     * berkas, atau path objek yang dibuat di sini.
     */
    public function request(ReportType $type, string $startDate, string $endDate, User $user): ReportExport
    {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => $type->value,
            'date_from' => $startDate,
            'date_to' => $endDate,
            'status' => ReportExportStatus::Pending,
            // Sentinel: ekspor sinkron tidak menulis ke disk mana pun.
            'disk' => ReportExport::DISK_STREAMED,
        ]);
    }

    /**
     * URL unduhan bertanda tangan untuk ekspor yang sudah selesai.
     *
     * Tanda tangan dibuat relatif (`absolute: false`) karena profil vercel
     * memaksa URL https tetapi container tanpa trusted proxy melihat request
     * sebagai http; signature absolut akan ditolak middleware `signed`.
     * Path, query, dan expiry tetap ditandatangani.
     *
     * `null` berarti halaman tidak boleh menampilkan tautan unduh: baris lama
     * yang berkasnya sudah kedaluwarsa tidak dapat diunduh lagi. Ekspor
     * sinkron (tanpa path) tetap dapat diunduh dengan membuat ulang laporan.
     */
    public function temporaryDownloadUrl(ReportExport $export): ?string
    {
        if (! $export->isDownloadable() && ! $export->isStreamed()) {
            return null;
        }

        return $this->signedUrl($export);
    }

    /**
     * URL bertanda tangan untuk memulai atau mengulang ekspor sinkron.
     *
     * Dipakai halaman admin setelah baris audit `pending` dibuat. Tanda tangan
     * tetap dipertahankan agar URL tidak dapat dibagikan ke pengguna lain;
     * controller juga memeriksa kepemilikan baris.
     */
    public function signedUrl(ReportExport $export): string
    {
        return URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            // Route ini di-bind oleh `public_id` (HasPublicId); memakai primary
            // key numerik akan menghasilkan URL bertanda tangan yang 404.
            ['reportExport' => $export->getRouteKey()],
            absolute: false,
        );
    }
}
