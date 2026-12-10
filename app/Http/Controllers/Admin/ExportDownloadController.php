<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportExportStatus;
use App\Exceptions\QueryTooLargeException;
use App\Exports\ReportExport as ReportExportContract;
use App\Exports\ReportType;
use App\Http\Controllers\Controller;
use App\Models\ReportExport;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\OpportunisticThrottle;
use App\Support\QueryGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Menghasilkan ekspor laporan secara sinkron dan mengalirkannya ke browser.
 *
 * Alur: route bertanda tangan → preflight batas baris → query berchunk →
 * respons streaming XLSX → catatan audit diperbarui. Tidak ada job, worker,
 * berkas sementara aplikasi, atau objek S3. Baris `report_exports` lama yang
 * masih memiliki path tetap dilayani dari disk sampai dibersihkan
 * `exports:cleanup`.
 */
class ExportDownloadController extends Controller
{
    /**
     * Vercel membatasi satu invokasi fungsi maksimal 300 detik. Batas waktu
     * PHP tidak boleh melebihi cap platform agar proses tidak dibunuh di
     * tengah penulisan XLSX tanpa sempat mencatat kegagalan.
     */
    private const REQUEST_TIME_LIMIT_SECONDS = 300;

    public function __invoke(Request $request, ReportExport $reportExport): Response
    {
        // Batas waktu PHP hanya dinaikkan selama request ekspor berjalan.
        // Tanpa pemulihan, proses panjang (PHPUnit, queue worker, container
        // hangat) mewarisi 300 detik untuk sisa hidupnya.
        $previousTimeLimit = ini_get('max_execution_time');

        try {
            @set_time_limit(self::REQUEST_TIME_LIMIT_SECONDS);

            $user = $request->user();

            // Tanda tangan URL saja tidak cukup: tautan yang bocor tidak boleh
            // dipakai akun admin lain.
            abort_unless($user !== null && (int) $user->getKey() === (int) $reportExport->user_id, 403);

            // Vercel tidak menjalankan scheduler. Request unduhan yang sah
            // menjadi titik sapu untuk ekspor yang prosesnya mati di tengah
            // stream; throttled dan tidak boleh menggagalkan unduhan.
            $this->sweepStaleExports();

            $type = ReportType::tryFrom($reportExport->report_type);

            abort_if($type === null, 404);

            // Kill switch deployment harus menutup seluruh permukaan ekspor,
            // termasuk tautan bertanda tangan yang sudah beredar dan berkas lama.
            abort_unless(Feature::enabled('exports'), 404);

            // Ekspor lama (sebelum streaming sinkron) tetap dapat diunduh dari
            // berkasnya sampai retensi menghapusnya.
            if ($reportExport->isDownloadable()) {
                $disk = Storage::disk($reportExport->disk);

                abort_unless($disk->exists((string) $reportExport->path), 404);

                return $disk->download(
                    (string) $reportExport->path,
                    basename((string) $reportExport->path),
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                );
            }

            // Mode degradasi harus diperiksa ulang di endpoint unduhan: URL
            // bertanda tangan dapat dipakai tanpa melewati halaman Filament.
            if (! LimitGuard::allowsHeavyAnalytics()) {
                $message = 'Server sedang dalam mode '.LimitGuard::label().'. Ekspor besar hanya berjalan pada mode Normal; coba lagi setelah mode pulih.';

                $this->failPendingRecord($reportExport, $message);

                return $this->plainResponse($request, $message, 503);
            }

            $maxRows = max(1, (int) config('exports.max_rows', 100_000));
            $perMinute = max(1, (int) config('exports.rate_limit_per_minute', 3));
            $rateKey = 'report-exports:'.$user->getKey();

            if (RateLimiter::tooManyAttempts($rateKey, $perMinute)) {
                $seconds = max(1, RateLimiter::availableIn($rateKey));
                $message = "Batas {$perMinute} ekspor per menit tercapai. Tunggu {$seconds} detik lalu coba lagi.";

                $this->failPendingRecord($reportExport, $message);

                return $this->plainResponse($request, $message, 429)
                    ->header('Retry-After', (string) $seconds);
            }

            RateLimiter::hit($rateKey, 60);

            $from = $reportExport->date_from->toDateString();
            $to = $reportExport->date_to->toDateString();

            try {
                QueryGuard::assertDateRange(
                    $from,
                    $to,
                    max(1, (int) config('limits.export_max_days', 366)),
                );
            } catch (QueryTooLargeException $e) {
                $this->failPendingRecord($reportExport, $e->getMessage());

                return $this->plainResponse($request, $e->getMessage(), $e->getStatusCode());
            }

            $exporter = $type->exporter();

            try {
                $rows = $exporter->countRows($from, $to);
            } catch (Throwable $e) {
                $this->failPendingRecord($reportExport, $e->getMessage());

                throw $e;
            }

            if ($rows > $maxRows) {
                $message = "Ekspor memuat {$rows} baris, melebihi batas {$maxRows} baris. "
                    .'Persempit rentang tanggal lalu ekspor bertahap.';

                $this->failPendingRecord($reportExport, $message);

                return $this->plainResponse($request, $message, 422);
            }

            // Unduhan ulang ekspor yang sudah selesai tidak boleh mengubah
            // riwayat menjadi "processing" lalu "failed"; status Completed
            // dipertahankan walau stream ulang gagal.
            if ($reportExport->status !== ReportExportStatus::Completed) {
                $reportExport->markProcessing();
            }

            $filename = sprintf(
                '%s_%s_%s.xlsx',
                $type->filenamePrefix(),
                $from,
                $to,
            );

            return response()->streamDownload(function () use ($reportExport, $exporter, $from, $to, $previousTimeLimit): void {
                // Selesaikan penulisan dan catatan audit walau klien memutus
                // koneksi di tengah unduhan.
                ignore_user_abort(true);

                // Callback berjalan setelah __invoke kembali dan `finally` di
                // bawah sudah memulihkan limit; naikkan lagi selama stream.
                @set_time_limit(self::REQUEST_TIME_LIMIT_SECONDS);

                try {
                    $this->streamExport($reportExport, $exporter, $from, $to, $previousTimeLimit);
                } finally {
                    $this->restoreExecutionTimeLimit($previousTimeLimit);
                }
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Accel-Buffering' => 'no',
            ]);
        } finally {
            // Semua jalur keluar awal (403/404, feature mati, guard limit,
            // rate limit, rentang/baris melebihi batas, legacy, exception
            // preflight) memulihkan limit di sini.
            $this->restoreExecutionTimeLimit($previousTimeLimit);
        }
    }

    /**
     * Alirkan XLSX dan pastikan baris audit tidak tertinggal "processing".
     *
     * - Throwable biasa ditangkap, dicatat gagal, lalu dilempar ulang.
     * - Fatal error tidak dapat ditangkap; shutdown handler memeriksa
     *   `error_get_last()` dan mencatat gagal selama stream belum selesai.
     */
    private function streamExport(
        ReportExport $reportExport,
        ReportExportContract $exporter,
        string $from,
        string $to,
        string|false $previousTimeLimit,
    ): void {
        $finished = false;
        $initialError = error_get_last();

        register_shutdown_function(function () use ($reportExport, $previousTimeLimit, &$finished, $initialError): void {
            if ($finished) {
                return;
            }

            // Fatal error melewati `finally`; pulihkan limit proses di sini
            // supaya test runner/worker tidak mewarisi 300 detik setelah mati.
            $this->restoreExecutionTimeLimit($previousTimeLimit);

            $error = error_get_last();

            if ($error === null || $error === $initialError || ! $this->isFatalError($error['type'] ?? 0)) {
                return;
            }

            try {
                $reportExport->markFailedUnlessCompleted(
                    'Ekspor berhenti karena kesalahan fatal: '.((string) ($error['message'] ?? 'tidak diketahui')),
                );
            } catch (Throwable) {
                // Jangan menutupi fatal error asli dengan kegagalan pencatatan.
            }
        });

        try {
            // `php://output` menulis langsung ke respons; tidak ada berkas
            // ekspor sementara yang disimpan aplikasi.
            $exporter->export('php://output', $from, $to);

            $reportExport->markStreamed($exporter->rowCount());
        } catch (Throwable $e) {
            try {
                $reportExport->markFailedUnlessCompleted($e->getMessage());
            } catch (Throwable) {
                // Kegagalan pencatatan tidak boleh mengganti error utama.
            }

            throw $e;
        } finally {
            $finished = true;
        }
    }

    /**
     * Kembalikan `max_execution_time` ke nilai sebelum ekspor.
     *
     * `max(0, ...)` menjaga nilai `0`/negatif (tanpa batas) tetap tanpa batas.
     * `@` dipakai karena `set_time_limit` dapat dinonaktifkan di sebagian
     * deployment; pemulihan yang gagal tidak boleh menggagalkan respons.
     */
    private function restoreExecutionTimeLimit(string|false $previousTimeLimit): void
    {
        if ($previousTimeLimit === false) {
            return;
        }

        @set_time_limit(max(0, (int) $previousTimeLimit));
    }

    private function isFatalError(int $type): bool
    {
        return in_array($type, [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
            E_USER_ERROR,
            E_RECOVERABLE_ERROR,
        ], true);
    }

    /**
     * Sapu ekspor `processing` yang yatim paling sering sekali per interval.
     *
     * Probe `exists()` dijalankan lebih dulu agar request normal tanpa
     * kandidat tidak mengonsumsi jendela throttle. Kegagalan maintenance
     * dilaporkan tetapi tidak menggagalkan unduhan.
     */
    private function sweepStaleExports(): void
    {
        try {
            if (! ReportExport::hasStaleProcessing(ReportExport::STALE_PROCESSING_SECONDS)) {
                return;
            }

            if (! OpportunisticThrottle::allows(
                'exports.stale-processing',
                ReportExport::STALE_SWEEP_INTERVAL_SECONDS,
            )) {
                return;
            }

            ReportExport::markStaleExportsFailed(
                ReportExport::STALE_PROCESSING_SECONDS,
                ReportExport::STALE_SWEEP_LIMIT,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function failPendingRecord(ReportExport $export, string $message): void
    {
        // Jangan menimpa riwayat ekspor yang sudah selesai saat pengguna
        // mengulang unduhan dan terkena rate limit.
        if (! $export->status->isFinished()) {
            $export->markFailed($message);
        }
    }

    private function plainResponse(Request $request, string $message, int $status): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return response($message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
