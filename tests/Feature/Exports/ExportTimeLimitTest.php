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
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Throwable;

/**
 * Kontrak batas eksekusi PHP pada endpoint unduhan ekspor.
 *
 * Ekspor 50k baris memang butuh limit 300 detik, tetapi limit itu harus
 * dipulihkan setelah request selesai/gagal/ditolak. Tanpa pemulihan, PHPUnit,
 * queue worker, atau container hangat mewarisi 300 detik sampai mati.
 */
class ExportTimeLimitTest extends TestCase
{
    use RefreshDatabase;

    private const BASELINE_SECONDS = 120;

    public function test_successful_streamed_export_restores_the_previous_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            $admin = $this->admin();
            $export = $this->pendingExport($admin);
            $this->seedMovements(2);

            $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

            $response->assertOk();
            $response->streamedContent();

            $this->assertSame(ReportExportStatus::Completed, $export->fresh()->status);
        });
    }

    public function test_streamed_export_runs_with_the_raised_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            $admin = $this->admin();
            $export = $this->pendingExport($admin);
            $this->seedMovements(2);

            $observed = [];
            DB::listen(function () use (&$observed): void {
                $observed[] = ini_get('max_execution_time');
            });

            $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

            $response->assertOk();
            $response->streamedContent();

            $this->assertContains(
                '300',
                $observed,
                'Ekspor harus berjalan dengan limit 300 detik, bukan limit proses sebelumnya.',
            );
        });
    }

    public function test_failed_mid_stream_export_restores_the_previous_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            config(['limits.export_max_file_rows' => 1]);

            $admin = $this->admin();
            $export = $this->pendingExport($admin);
            $this->seedMovements(2);

            $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

            $response->assertOk();

            $failure = $this->streamUntilFailure($response);

            $this->assertInstanceOf(StreamedResponseException::class, $failure);
            $this->assertInstanceOf(ExportLimitExceededException::class, $failure->getInnerException());

            $export->refresh();

            $this->assertSame(ReportExportStatus::Failed, $export->status);
        });
    }

    public function test_feature_flag_off_restores_the_previous_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            config(['features.exports' => false]);

            $admin = $this->admin();
            $export = $this->pendingExport($admin);

            $this->actingAs($admin, 'admin')
                ->get($this->signedUrl($export))
                ->assertNotFound();

            $this->assertSame(ReportExportStatus::Pending, $export->fresh()->status);
        });
    }

    public function test_over_cap_rejection_restores_the_previous_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            config(['exports.max_rows' => 4]);

            $admin = $this->admin();
            $export = $this->pendingExport($admin);
            $this->seedMovements(5);

            $response = $this->actingAs($admin, 'admin')->get($this->signedUrl($export));

            $response->assertStatus(422);
            $this->assertStringContainsString('melebihi batas 4 baris', (string) $response->getContent());

            $this->assertSame(ReportExportStatus::Failed, $export->fresh()->status);
        });
    }

    public function test_unauthorized_request_restores_the_previous_execution_limit(): void
    {
        $this->assertExecutionLimitRestoredAfter(function (): void {
            $export = $this->pendingExport($this->admin());

            $this->actingAs($this->admin(), 'admin')
                ->get($this->signedUrl($export))
                ->assertForbidden();
        });
    }

    /**
     * Jalankan request dengan baseline yang dikenal (bukan 300), lalu pastikan
     * `max_execution_time` identik setelah request. Baseline berbeda dari 300
     * membuat regresi "limit tidak dipulihkan" gagal, bukan lulus karena
     * kebetulan mewarisi 300 dari request sebelumnya.
     *
     * @param  callable(): void  $action
     */
    private function assertExecutionLimitRestoredAfter(callable $action): void
    {
        $original = ini_get('max_execution_time');
        $this->assertNotFalse($original);

        @set_time_limit(self::BASELINE_SECONDS);

        try {
            $baseline = ini_get('max_execution_time');
            $this->assertSame((string) self::BASELINE_SECONDS, $baseline);

            $action();

            $this->assertSame(
                $baseline,
                ini_get('max_execution_time'),
                'Batas eksekusi PHP harus kembali ke nilai sebelum request ekspor.',
            );
        } finally {
            if ($original !== false) {
                @set_time_limit(max(0, (int) $original));
            }
        }
    }

    /**
     * Konsumsi stream sampai exception, termasuk membersihkan output buffer
     * yang ditinggalkan `streamedContent()` saat callback gagal.
     */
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

    private function seedMovements(int $count): void
    {
        $ingredient = Ingredient::factory()->create([
            'name' => 'Kopi Batas Waktu',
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
                'reference' => 'ORD-TIME-'.$index,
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
