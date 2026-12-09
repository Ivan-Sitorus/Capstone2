<?php

namespace Tests\Feature\Exports;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Ingredient;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Kontrak route unduhan ekspor sinkron: otorisasi, rate limit, batas baris,
 * catatan audit, dan jaminan tidak ada berkas yang tersimpan.
 */
class ExportDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_admin_login(): void
    {
        $export = $this->pendingExport($this->admin());

        $this->get($this->signedUrl($export))
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_another_admin_cannot_download_someone_elses_export(): void
    {
        $owner = $this->admin();
        $export = $this->pendingExport($owner);

        $this->actingAs($this->admin(), 'admin')
            ->get($this->signedUrl($export))
            ->assertForbidden();

        $this->assertSame(ReportExportStatus::Pending, $export->fresh()->status);
    }

    public function test_rate_limit_returns_a_clear_error_on_the_fourth_request(): void
    {
        config(['exports.rate_limit_per_minute' => 3]);

        $admin = $this->admin();
        RateLimiter::clear('report-exports:'.$admin->getKey());
        $export = $this->pendingExport($admin);
        $url = $this->signedUrl($export);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $response = $this->actingAs($admin, 'admin')->get($url);

            $response->assertOk();
            $response->streamedContent();
        }

        $blocked = $this->actingAs($admin, 'admin')->get($url);

        $blocked->assertStatus(429);
        $this->assertStringContainsString('3 ekspor per menit', (string) $blocked->getContent());
        $this->assertNull($blocked->headers->get('Content-Disposition'));
        $this->assertNotNull($blocked->headers->get('Retry-After'));

        // Tiga ekspor pertama selesai; permintaan keempat tidak menimpa
        // riwayat yang sudah completed.
        $this->assertSame(ReportExportStatus::Completed, $export->fresh()->status);
    }

    public function test_audit_row_records_row_count_requester_and_completion_time(): void
    {
        $admin = $this->admin();
        $ingredient = $this->ingredient();

        foreach (['2026-01-01 08:00:00', '2026-01-02 08:00:00'] as $at) {
            DB::table('stock_movements')->insert([
                'ingredient_id' => $ingredient->id,
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => 'ORD-AUDIT',
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        $export = $this->pendingExport($admin, '2026-01-01', '2026-01-31');

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertOk();
        $response->streamedContent();

        $export->refresh();

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertSame($admin->getKey(), $export->user_id);
        $this->assertSame('ingredient_usage', $export->report_type);
        $this->assertSame(2, $export->rows);
        $this->assertSame(ReportExport::DISK_STREAMED, $export->disk);
        $this->assertNull($export->path);
        $this->assertNotNull($export->started_at);
        $this->assertNotNull($export->finished_at);
        $this->assertNull($export->expires_at);
    }

    public function test_export_does_not_create_any_file_under_storage_app(): void
    {
        $admin = $this->admin();
        $this->ingredient();

        $before = $this->snapshotDirectory(storage_path('app'));
        $export = $this->pendingExport($admin);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertOk();
        $response->streamedContent();

        $after = $this->snapshotDirectory(storage_path('app'));

        $this->assertSame($before, $after, 'Ekspor sinkron tidak boleh membuat berkas di storage/app.');
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_legacy_stored_export_is_still_downloadable_by_its_owner(): void
    {
        Storage::fake('exports');

        $owner = $this->admin();
        $export = ReportExport::create([
            'user_id' => $owner->getKey(),
            'report_type' => 'sales',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => ReportExportStatus::Completed,
            'rows' => 12,
            'disk' => 'exports',
            'path' => 'penjualan_legacy.xlsx',
        ]);
        $export->markCompleted('penjualan_legacy.xlsx', 12);
        Storage::disk('exports')->put('penjualan_legacy.xlsx', 'legacy-xlsx');

        $this->actingAs($owner, 'admin')
            ->get($this->signedUrl($export))
            ->assertOk()
            ->assertDownload('penjualan_legacy.xlsx');
    }

    public function test_cleanup_removes_expired_streamed_and_legacy_rows_without_touching_fresh_rows(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();

        $oldStreamed = $this->pendingExport($admin);
        $oldStreamed->forceFill(['status' => ReportExportStatus::Completed, 'rows' => 1])->save();
        $oldStreamed->forceFill(['created_at' => now()->subDays(8)])->saveQuietly();

        $freshStreamed = $this->pendingExport($admin);

        $oldLegacy = ReportExport::create([
            'user_id' => $admin->getKey(),
            'report_type' => 'sales',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'status' => ReportExportStatus::Completed,
            'rows' => 1,
            'disk' => 'exports',
            'path' => 'penjualan_old.xlsx',
        ]);
        Storage::disk('exports')->put('penjualan_old.xlsx', 'old');
        $oldLegacy->forceFill(['created_at' => now()->subDays(8)])->saveQuietly();

        $this->artisan('exports:cleanup')->assertSuccessful();

        $this->assertDatabaseMissing('report_exports', ['id' => $oldStreamed->getKey()]);
        $this->assertDatabaseMissing('report_exports', ['id' => $oldLegacy->getKey()]);
        $this->assertDatabaseHas('report_exports', ['id' => $freshStreamed->getKey()]);
        Storage::disk('exports')->assertMissing('penjualan_old.xlsx');
    }

    public function test_download_url_is_relative_so_an_https_to_http_hop_keeps_the_signature_valid(): void
    {
        // Profil vercel memaksa URL https, tetapi container tanpa trusted
        // proxy melihat request sebagai http. URL relatif menandatangani path
        // dan query saja, sehingga perbedaan skema/host tidak membatalkannya.
        $admin = $this->admin();
        $this->ingredient();
        $export = $this->pendingExport($admin);

        URL::forceScheme('https');
        $relative = $this->signedUrl($export);

        $this->assertStringStartsWith('/admin/exports/', $relative);
        $this->assertStringNotContainsString('://', $relative);

        $response = $this->actingAs($admin, 'admin')->get($relative);

        $response->assertOk()->assertDownload('pemakaian-bahan-baku_2026-01-01_2026-01-31.xlsx');
        $response->streamedContent();

        $export->refresh();

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertNull($export->path);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function ingredient(): Ingredient
    {
        return Ingredient::factory()->create([
            'name' => 'Kopi Uji',
            'unit' => 'gram',
            'low_stock_threshold' => 10,
            'batch_mode' => 'fefo',
        ]);
    }

    private function pendingExport(User $user, string $from = '2026-01-01', string $to = '2026-01-31'): ReportExport
    {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => 'ingredient_usage',
            'date_from' => $from,
            'date_to' => $to,
            'status' => ReportExportStatus::Pending,
            'disk' => ReportExport::DISK_STREAMED,
        ]);
    }

    private function signedUrl(ReportExport $export): string
    {
        return URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(10),
            ['reportExport' => $export->getRouteKey()],
            absolute: false,
        );
    }

    /**
     * @return list<string>
     */
    private function snapshotDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $entries[] = str_replace($directory, '', $file->getPathname()).':'.$file->getSize();
        }

        sort($entries);

        return $entries;
    }
}
