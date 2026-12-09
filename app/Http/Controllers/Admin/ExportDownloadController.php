<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\QueryTooLargeException;
use App\Exports\ReportType;
use App\Http\Controllers\Controller;
use App\Models\ReportExport;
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
    public function __invoke(Request $request, ReportExport $reportExport): Response
    {
        $user = $request->user();

        // Tanda tangan URL saja tidak cukup: tautan yang bocor tidak boleh
        // dipakai akun admin lain.
        abort_unless($user !== null && (int) $user->getKey() === (int) $reportExport->user_id, 403);

        $type = ReportType::tryFrom($reportExport->report_type);

        abort_if($type === null, 404);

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

        $reportExport->markProcessing();

        $filename = sprintf(
            '%s_%s_%s.xlsx',
            $type->filenamePrefix(),
            $from,
            $to,
        );

        return response()->streamDownload(function () use ($reportExport, $exporter, $from, $to): void {
            // Selesaikan penulisan dan catatan audit walau klien memutus
            // koneksi di tengah unduhan.
            ignore_user_abort(true);

            try {
                // `php://output` menulis langsung ke respons; tidak ada berkas
                // ekspor sementara yang disimpan aplikasi.
                $exporter->export('php://output', $from, $to);
                $reportExport->markStreamed($exporter->rowCount());
            } catch (Throwable $e) {
                $reportExport->markFailed($e->getMessage());

                throw $e;
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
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
