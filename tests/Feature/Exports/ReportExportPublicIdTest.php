<?php

namespace Tests\Feature\Exports;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\ReportExportHistory;
use App\Services\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ReportExportPublicIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_download_url_uses_public_id_and_resolves(): void
    {
        Storage::fake('exports');
        Storage::disk('exports')->put('laporan.xlsx', 'xlsx');

        $admin = User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);

        $export = ReportExport::create([
            'user_id' => $admin->id,
            'report_type' => 'sales',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => ReportExportStatus::Completed,
            'rows' => 1,
            'disk' => 'exports',
            'path' => 'laporan.xlsx',
            'expires_at' => now()->addDay(),
        ]);

        $url = app(ReportExportService::class)->temporaryDownloadUrl($export);

        $this->assertNotNull($url);
        $this->assertStringContainsString(
            '/admin/exports/'.$export->public_id.'/download',
            $url,
        );
        $this->assertStringNotContainsString(
            '/admin/exports/'.$export->id.'/download',
            $url,
        );

        $history = app(ReportExportHistory::class)->forUser($admin->id);
        $this->assertCount(1, $history);
        $this->assertStringContainsString($export->public_id, (string) $history[0]['download']);

        $this->actingAs($admin, 'admin')
            ->get($url)
            ->assertOk();

        // Signed URL dengan primary key numerik tetap harus 404 karena route
        // binding hanya menerima `public_id`.
        $numericSignedUrl = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            ['reportExport' => $export->id],
            absolute: false,
        );

        $this->get($numericSignedUrl)->assertNotFound();
    }
}
