<?php

namespace Tests\Feature\Exports;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\OpportunisticThrottle;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Ekspor yang prosesnya mati di tengah stream harus disapu tanpa scheduler.
 * Unit sapuan bersifat kondisional dan dipanggil dari request unduhan normal.
 */
class ExportStaleReaperTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        OpportunisticThrottle::flush();
    }

    public function test_a_stale_processing_export_is_failed_by_a_normal_download_request(): void
    {
        $admin = $this->admin();
        $stale = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(11));
        $current = $this->export($admin, ReportExportStatus::Pending);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($current));

        $response->assertOk();
        $response->streamedContent();

        $stale->refresh();

        $this->assertSame(ReportExportStatus::Failed, $stale->status);
        $this->assertStringContainsString('Ekspor tidak selesai', (string) $stale->error);
        $this->assertNotNull($stale->finished_at);
        $this->assertSame(ReportExportStatus::Completed, $current->fresh()->status);
    }

    public function test_a_fresh_processing_export_is_not_touched(): void
    {
        $admin = $this->admin();
        $fresh = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(9));
        $current = $this->export($admin, ReportExportStatus::Pending);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($current));

        $response->assertOk();
        $response->streamedContent();

        $fresh->refresh();

        $this->assertSame(ReportExportStatus::Processing, $fresh->status);
        $this->assertNull($fresh->error);
        $this->assertNull($fresh->finished_at);
    }

    public function test_two_sweepers_flip_each_stale_export_exactly_once(): void
    {
        $admin = $this->admin();
        $first = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(11));
        $second = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(12));

        // Dua panggilan model dua proses yang berlomba. Panggilan kedua
        // menjalankan UPDATE kondisional yang sama dan mencocokkan nol baris.
        $this->assertSame(
            2,
            ReportExport::markStaleExportsFailed(ReportExport::STALE_PROCESSING_SECONDS, 100),
        );

        $firstFinishedAt = $first->fresh()->finished_at;

        $this->assertSame(
            0,
            ReportExport::markStaleExportsFailed(ReportExport::STALE_PROCESSING_SECONDS, 100),
        );

        $this->assertSame(ReportExportStatus::Failed, $first->fresh()->status);
        $this->assertSame(ReportExportStatus::Failed, $second->fresh()->status);
        $this->assertEquals($firstFinishedAt, $first->fresh()->finished_at);
    }

    public function test_the_opportunistic_export_sweep_runs_at_most_once_per_interval(): void
    {
        config(['exports.rate_limit_per_minute' => 100]);

        $admin = $this->admin();
        $current = $this->export($admin, ReportExportStatus::Pending);
        $url = $this->signedUrl($current);

        $first = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(11));
        $this->actingAs($admin, 'admin')->get($url)->streamedContent();

        $this->assertSame(ReportExportStatus::Failed, $first->fresh()->status);

        // Masih di dalam jendela throttle: kandidat baru dibiarkan.
        $second = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(11));
        $this->actingAs($admin, 'admin')->get($url)->streamedContent();

        $this->assertSame(ReportExportStatus::Processing, $second->fresh()->status);

        $this->travel(61)->seconds();

        $this->actingAs($admin, 'admin')->get($url)->streamedContent();

        $this->assertSame(ReportExportStatus::Failed, $second->fresh()->status);
    }

    public function test_exports_cleanup_command_uses_the_same_stale_sweep(): void
    {
        $admin = $this->admin();
        $stale = $this->export($admin, ReportExportStatus::Processing, now()->subMinutes(11));

        $this->artisan('exports:cleanup')
            ->expectsOutputToContain('Marked 1 stale export(s) as failed.')
            ->assertSuccessful();

        $this->assertSame(ReportExportStatus::Failed, $stale->fresh()->status);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function export(
        User $user,
        ReportExportStatus $status,
        ?CarbonInterface $startedAt = null,
    ): ReportExport {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => 'ingredient_usage',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => $status,
            'started_at' => $startedAt,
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
}
