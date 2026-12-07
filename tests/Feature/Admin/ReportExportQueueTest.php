<?php

namespace Tests\Feature\Admin;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\ExportReports;
use App\Jobs\GenerateReportExportJob;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class ReportExportQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_dispatches_job_to_exports_queue_without_running_it_inline(): void
    {
        Queue::fake();
        Storage::fake('exports');
        $admin = $this->admin();

        $this->actingAs($admin, 'admin');

        Livewire::test(ExportReports::class)
            ->set('ranges.sales.start', '2026-10-01')
            ->set('ranges.sales.end', '2026-10-31')
            ->call('download', 'sales')
            ->assertHasNoErrors()
            ->assertNotified('Laporan sedang diproses');

        Queue::assertPushedOn('exports', GenerateReportExportJob::class);

        $export = ReportExport::query()->sole();

        $this->assertSame($admin->getKey(), $export->user_id);
        $this->assertSame('sales', $export->report_type);
        $this->assertSame('2026-10-01', $export->date_from->toDateString());
        $this->assertSame('2026-10-31', $export->date_to->toDateString());
        $this->assertSame(ReportExportStatus::Pending, $export->status);
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_record_moves_from_pending_to_processing_before_completion(): void
    {
        $export = $this->pendingExport($this->admin());

        $export->markProcessing();
        $export->refresh();

        $this->assertSame(ReportExportStatus::Processing, $export->status);
        $this->assertNotNull($export->started_at);
        $this->assertNull($export->finished_at);
    }

    public function test_job_writes_private_file_and_completes_record(): void
    {
        Storage::fake('exports');
        $export = $this->pendingExport($this->admin());

        (new GenerateReportExportJob($export))->handle();

        $export->refresh();

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertSame(0, $export->rows);
        $this->assertNotNull($export->started_at);
        $this->assertNotNull($export->finished_at);
        $this->assertNotNull($export->expires_at);
        $this->assertTrue($export->expires_at->isBetween(now()->addDays(6), now()->addDays(8)));
        $this->assertMatchesRegularExpression(
            '/^penjualan_2026-10-01_2026-10-31_[a-z0-9]+\.xlsx$/',
            (string) $export->path,
        );
        Storage::disk('exports')->assertExists((string) $export->path);
    }

    public function test_job_marks_record_failed_when_storage_is_unavailable(): void
    {
        $export = $this->pendingExport($this->admin(), disk: 'missing-disk');

        try {
            (new GenerateReportExportJob($export))->handle();
            $this->fail('The job should have thrown when the disk is missing.');
        } catch (Throwable) {
            // Expected: failure is recorded before the exception is rethrown.
        }

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertNotNull($export->error);
        $this->assertNotNull($export->started_at);
        $this->assertNotNull($export->finished_at);
    }

    public function test_failed_hook_marks_record_failed(): void
    {
        $export = $this->pendingExport($this->admin());

        (new GenerateReportExportJob($export))->failed(new RuntimeException('Worker timed out.'));

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertSame('Worker timed out.', $export->error);
        $this->assertNotNull($export->finished_at);
    }

    public function test_export_service_issues_download_urls_only_for_downloadable_records(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $export = $this->completedExport($admin, 'penjualan_url.xlsx');
        Storage::disk('exports')->put((string) $export->path, 'xlsx');

        $service = app(ReportExportService::class);

        $this->assertNotNull($service->temporaryDownloadUrl($export));

        $export->forceFill(['expires_at' => now()->subDay()])->save();

        $this->assertNull($service->temporaryDownloadUrl($export->fresh()));
    }

    public function test_signed_url_downloads_only_for_the_export_owner(): void
    {
        Storage::fake('exports');

        $owner = $this->admin();
        $export = $this->completedExport($owner, 'penjualan_2026-10-01_2026-10-31_abcd1234.xlsx');
        Storage::disk('exports')->put((string) $export->path, 'xlsx');

        $url = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            ['reportExport' => $export->public_id],
        );

        $this->actingAs($owner, 'admin')
            ->get($url)
            ->assertOk()
            ->assertDownload((string) $export->path)
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->actingAs($this->admin(), 'admin')
            ->get($url)
            ->assertForbidden();
    }

    public function test_unsigned_or_expired_download_url_is_rejected(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $export = $this->completedExport($admin, 'penjualan_2026-10-01_2026-10-31_efgh5678.xlsx');
        Storage::disk('exports')->put((string) $export->path, 'xlsx');

        $this->actingAs($admin, 'admin')
            ->get(route('filament.admin.exports.download', ['reportExport' => $export->public_id]))
            ->assertForbidden();

        $expired = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->subMinute(),
            ['reportExport' => $export->public_id],
        );

        $this->actingAs($admin, 'admin')
            ->get($expired)
            ->assertForbidden();
    }

    public function test_guest_cannot_download_with_a_valid_signed_url(): void
    {
        Storage::fake('exports');

        $export = $this->completedExport($this->admin(), 'penjualan_2026-10-01_2026-10-31_ijkl9012.xlsx');
        Storage::disk('exports')->put((string) $export->path, 'xlsx');

        $url = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            ['reportExport' => $export->public_id],
        );

        $this->get($url)->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_retention_command_deletes_expired_records_and_files_only(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();

        $old = $this->completedExport($admin, 'penjualan_old.xlsx');
        Storage::disk('exports')->put((string) $old->path, 'old');
        $old->forceFill(['created_at' => now()->subDays(8)])->saveQuietly();

        $fresh = $this->completedExport($admin, 'penjualan_fresh.xlsx');
        Storage::disk('exports')->put((string) $fresh->path, 'fresh');

        $this->artisan('exports:cleanup')->assertSuccessful();

        Storage::disk('exports')->assertMissing((string) $old->path);
        Storage::disk('exports')->assertExists((string) $fresh->path);
        $this->assertDatabaseMissing('report_exports', ['id' => $old->getKey()]);
        $this->assertDatabaseHas('report_exports', ['id' => $fresh->getKey()]);
    }

    public function test_expired_record_is_not_downloadable_even_with_a_valid_signature(): void
    {
        Storage::fake('exports');

        $admin = $this->admin();
        $export = $this->completedExport($admin, 'penjualan_expired.xlsx');
        Storage::disk('exports')->put((string) $export->path, 'xlsx');

        $export->forceFill(['expires_at' => now()->subDay()])->save();

        $url = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(30),
            ['reportExport' => $export->public_id],
        );

        $this->actingAs($admin, 'admin')
            ->get($url)
            ->assertNotFound();
    }

    public function test_worker_override_consumes_default_and_exports_queues(): void
    {
        $compose = file_get_contents(base_path('docker-compose.worker.yml'));

        $this->assertIsString($compose);
        $this->assertStringContainsString('--queue=default,exports', $compose);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function pendingExport(
        User $user,
        string $report = 'sales',
        string $from = '2026-10-01',
        string $to = '2026-10-31',
        string $disk = 'exports',
    ): ReportExport {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => $report,
            'date_from' => $from,
            'date_to' => $to,
            'status' => ReportExportStatus::Pending,
            'disk' => $disk,
        ]);
    }

    private function completedExport(User $user, string $path): ReportExport
    {
        $export = $this->pendingExport($user);

        $export->markCompleted($path, 0);

        return $export;
    }
}
