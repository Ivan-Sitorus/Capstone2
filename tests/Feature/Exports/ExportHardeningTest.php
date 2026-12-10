<?php

namespace Tests\Feature\Exports;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ExportLimitExceededException;
use App\Models\Ingredient;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Throwable;

/**
 * Penjagaan endpoint unduhan: feature flag, mode degradasi, kegagalan stream,
 * dan unduhan ulang ekspor yang sudah selesai.
 */
class ExportHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_feature_flag_off_rejects_a_valid_signed_url_without_producing_a_file(): void
    {
        Storage::fake('exports');
        config(['features.exports' => false]);

        $admin = $this->admin();
        $export = $this->pendingExport($admin);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertNotFound();
        $this->assertNull($response->headers->get('Content-Disposition'));
        $this->assertSame(ReportExportStatus::Pending, $export->fresh()->status);
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_feature_flag_off_makes_the_filament_page_refuse_access(): void
    {
        config(['features.exports' => false]);

        $this->actingAs($this->admin(), 'admin')
            ->get('/admin/ekspor-laporan')
            ->assertForbidden();
    }

    public function test_signed_url_rechecks_limit_guard_and_fails_the_run_with_the_same_page_message(): void
    {
        config(['limits.mode' => 'CONSERVE']);

        $admin = $this->admin();
        $export = $this->pendingExport($admin);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertStatus(503);
        $this->assertStringContainsString(
            'Server sedang dalam mode Hemat sumber daya. Ekspor besar hanya berjalan pada mode Normal; coba lagi setelah mode pulih.',
            (string) $response->getContent(),
        );
        $this->assertNull($response->headers->get('Content-Disposition'));

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertStringContainsString('Ekspor besar hanya berjalan pada mode Normal', (string) $export->error);
    }

    public function test_mid_stream_failure_marks_the_audit_row_failed_never_processing(): void
    {
        config(['limits.export_max_file_rows' => 1]);

        $admin = $this->admin();
        $this->seedMovements(2);
        $export = $this->pendingExport($admin);

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertOk();

        $failure = $this->streamUntilFailure($response);

        $this->assertStreamFailedWithLimit($failure);

        $export->refresh();

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertNotSame(ReportExportStatus::Processing, $export->status);
        $this->assertNotNull($export->finished_at);
        $this->assertStringContainsString('baris', (string) $export->error);
    }

    public function test_failed_redownload_of_a_completed_streamed_export_keeps_it_completed(): void
    {
        config(['limits.export_max_file_rows' => 1]);

        $admin = $this->admin();
        $this->seedMovements(2);

        $export = $this->pendingExport($admin);
        $export->markStreamed(2);
        $export->refresh();

        $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

        $response->assertOk();

        $failure = $this->streamUntilFailure($response);

        $this->assertStreamFailedWithLimit($failure);

        $export->refresh();

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertSame(2, $export->rows);
        $this->assertNull($export->error);
        $this->assertNotNull($export->finished_at);
    }

    private function streamUntilFailure(TestResponse $response): Throwable
    {
        $bufferLevel = ob_get_level();

        try {
            $response->streamedContent();
        } catch (Throwable $exception) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            return $exception;
        }

        $this->fail('Stream ekspor seharusnya melempar exception.');
    }

    private function assertStreamFailedWithLimit(Throwable $failure): void
    {
        $this->assertInstanceOf(StreamedResponseException::class, $failure);
        $this->assertInstanceOf(ExportLimitExceededException::class, $failure->getInnerException());
    }

    private function seedMovements(int $count): void
    {
        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Gagal Stream',
            'unit' => 'gram',
            'low_stock_threshold' => 10,
            'batch_mode' => 'fefo',
        ]);

        $rows = [];

        for ($index = 1; $index <= $count; $index++) {
            $at = sprintf('2026-01-%02d 08:00:00', $index);
            $rows[] = [
                'ingredient_id' => $ingredient->getKey(),
                'movement_type' => 'sale',
                'quantity_before' => 10,
                'quantity_change' => -1,
                'quantity_after' => 9,
                'reference' => 'ORD-STREAM-'.$index,
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }

        DB::table('stock_movements')->insert($rows);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    private function pendingExport(User $user): ReportExport
    {
        return ReportExport::create([
            'user_id' => $user->getKey(),
            'report_type' => 'ingredient_usage',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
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
}
