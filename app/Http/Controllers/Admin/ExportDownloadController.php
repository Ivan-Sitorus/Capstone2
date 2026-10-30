<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReportExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportDownloadController extends Controller
{
    public function __invoke(Request $request, ReportExport $reportExport): StreamedResponse
    {
        $user = $request->user();

        // Signed URL tetap harus dimiliki pembuat ekspor; tautan yang bocor
        // tidak boleh dipakai akun admin lain.
        abort_unless($user !== null && (int) $user->getKey() === (int) $reportExport->user_id, 403);

        abort_unless($reportExport->isDownloadable(), 404);

        $disk = Storage::disk($reportExport->disk);

        abort_unless($disk->exists((string) $reportExport->path), 404);

        return $disk->download(
            (string) $reportExport->path,
            basename((string) $reportExport->path),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
