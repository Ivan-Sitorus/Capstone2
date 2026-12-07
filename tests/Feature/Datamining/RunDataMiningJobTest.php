<?php

namespace Tests\Feature\Datamining;

use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class RunDataMiningJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();
        Cache::flush();

        parent::tearDown();
    }

    public function test_job_runs_on_datamining_queue_with_vps_profile_limits(): void
    {
        $job = new RunDataMiningJob(1, 'datamining:test');

        $this->assertSame('datamining', $job->queue);
        $this->assertSame(900, $job->timeout);
        $this->assertSame(1, $job->tries);
        $this->assertSame(60, $job->backoff);
        $this->assertSame('datamining-run:1', $job->uniqueId());
        $this->assertGreaterThanOrEqual(60, $job->uniqueFor());
        $this->assertSame(3600, $job->uniqueFor());
        $this->assertNotEmpty(
            (new \ReflectionClass(RunDataMiningJob::class))->getAttributes(FailOnTimeout::class),
            'Job harus fail-on-timeout agar run ditandai gagal saat worker timeout.',
        );
    }

    public function test_completed_run_is_skipped_without_calling_python(): void
    {
        $payload = DataminingPayloadFixtures::association();
        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ], 'completed', $payload);

        Http::fake();

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertNothingSent();

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame($payload, $run->payload);
    }

    public function test_failed_run_is_terminal_and_not_executed_again(): void
    {
        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ], 'failed', null, 'Gagal sebelumnya.');

        Http::fake();

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertNothingSent();

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame('Gagal sebelumnya.', $run->error);
    }

    public function test_duplicate_dispatch_for_the_same_run_is_deduplicated(): void
    {
        Queue::fake();

        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        RunDataMiningJob::dispatch($run->id, 'datamining:test');
        RunDataMiningJob::dispatch($run->id, 'datamining:test');

        Queue::assertPushed(RunDataMiningJob::class, 1);
        Queue::assertPushedOn('datamining', RunDataMiningJob::class);
    }

    public function test_successful_job_persists_v2_payload_and_writes_no_chart_files(): void
    {
        $this->seedOrders();

        Storage::fake('local');
        Storage::fake('public');

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'menu_ids' => [1],
            'ingredient_ids' => [],
            'horizon_days' => 7,
        ]);

        $fixture = DataminingPayloadFixtures::menuPrediction();

        Http::fake(fn () => Http::response(
            ['status' => 'ok', 'run_id' => $run->id, 'payload' => $fixture],
            200,
            ['X-Datamining-Cache-Key' => 'datamining:adopted:key'],
        ));

        $job = new RunDataMiningJob($run->id, 'datamining:local', 'fp', '3a');
        $job->handle();

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertNull($run->error);
        $this->assertSame(2, $run->payload['payload_schema_version']);
        // JSON round-trip through the model cast converts whole-number floats
        // to ints; the canonical v2 structure and values must still match.
        $this->assertEquals(
            DataminingPayload::normalize($fixture, 'prediction'),
            $run->payload,
        );

        // A duplicate/retried handle must be a no-op once the run is terminal.
        $job->handle();
        Http::assertSentCount(1);

        // Charts are data-only; no PNG/SVG/chart artifact may reach disk.
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());

        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $body['dataset']['schema_version'] === 1
                && count($body['dataset']['rows']) === 2;
        });
    }

    public function test_pipeline_failure_marks_run_failed_and_rethrows_actionable_error(): void
    {
        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'horizon_days' => 2,
        ]);

        Http::fake(fn () => Http::response(
            ['detail' => 'Data terlalu sedikit: butuh minimal 3 hari transaksi.'],
            422,
        ));

        try {
            (new RunDataMiningJob($run->id, 'datamining:test'))->handle();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('butuh minimal 3 hari', $exception->getMessage());
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('butuh minimal 3 hari', (string) $run->error);
    }

    public function test_pipeline_timeout_marks_run_failed_with_clear_message_not_504(): void
    {
        config(['datamining.timeout' => 5]);

        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'horizon_days' => 2,
        ]);

        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 5000 milliseconds',
        ));

        try {
            (new RunDataMiningJob($run->id, 'datamining:test'))->handle();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('batas waktu 5 detik', $exception->getMessage());
            $this->assertStringNotContainsString('504', $exception->getMessage());
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('batas waktu 5 detik', (string) $run->error);
    }

    public function test_gateway_timeout_response_is_mapped_to_actionable_message(): void
    {
        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'horizon_days' => 2,
        ]);

        Http::fake(fn () => Http::response(
            ['detail' => 'Pipeline Python melewati batas waktu di server.'],
            504,
        ));

        try {
            (new RunDataMiningJob($run->id, 'datamining:test'))->handle();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('melewati batas waktu', $exception->getMessage());
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('melewati batas waktu', (string) $run->error);
        $this->assertStringNotContainsString('504', (string) $run->error);
    }

    public function test_feature_flag_is_rechecked_before_the_pipeline_runs(): void
    {
        config(['features.datamining' => false]);
        Http::fake();

        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertNothingSent();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertStringContainsString('dinonaktifkan', (string) $run->error);
    }

    public function test_limit_guard_is_rechecked_before_the_pipeline_runs(): void
    {
        config(['limits.mode' => 'CONSERVE']);
        Http::fake();

        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertNothingSent();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertStringContainsString('Hemat sumber daya', (string) $run->error);
    }

    public function test_android_profile_refuses_the_job_with_an_actionable_error(): void
    {
        config(['profiles.active' => 'android']);
        Http::fake();

        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))->handle();

        Http::assertNothingSent();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertStringContainsString('Android', (string) $run->error);
    }

    public function test_failed_hook_marks_a_still_running_run_failed(): void
    {
        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))
            ->failed(new RuntimeException('Worker berhenti setelah 900 detik.'));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('900 detik', (string) $run->error);
    }

    public function test_failed_hook_maps_worker_timeout_to_a_clear_message(): void
    {
        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        (new RunDataMiningJob($run->id, 'datamining:test'))
            ->failed(new TimeoutExceededException('Job has timed out.'));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('batas waktu 900 detik', (string) $run->error);
        $this->assertStringNotContainsString('504', (string) $run->error);
    }

    public function test_missing_run_is_a_noop(): void
    {
        Http::fake();

        (new RunDataMiningJob(999_999, 'datamining:test'))->handle();

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>|null  $payload
     */
    private function makeRun(
        string $type,
        array $parameters,
        string $status = 'running',
        ?array $payload = null,
        ?string $error = null,
    ): DataminingRun {
        return DataminingRun::create([
            'type' => $type,
            'status' => $status,
            'parameters' => $parameters,
            'payload' => $payload,
            'error' => $error,
        ]);
    }

    private function seedOrders(): void
    {
        $now = '2026-01-01 10:00:00';
        $categoryId = DB::table('menu_categories')->insertGetId([
            'name' => 'Minuman',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menus')->insert([
            [
                'id' => 1,
                'category_id' => $categoryId,
                'name' => 'Kopi',
                'price' => 20000,
                'cost_price' => 8000,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'category_id' => $categoryId,
                'name' => 'Roti',
                'price' => 15000,
                'cost_price' => 5000,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('orders')->insert([
            [
                'id' => 1,
                'order_code' => 'ORD-001',
                'status' => 'completed',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 55000,
                'created_at' => '2026-01-01 10:00:00',
                'updated_at' => '2026-01-01 10:00:00',
            ],
            [
                'id' => 2,
                'order_code' => 'ORD-002',
                'status' => 'completed',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 20000,
                'created_at' => '2026-01-02 10:00:00',
                'updated_at' => '2026-01-02 10:00:00',
            ],
            [
                'id' => 3,
                'order_code' => 'ORD-003',
                'status' => 'pending',
                'order_type' => 'dine-in',
                'receipt_token' => (string) Str::uuid(),
                'total_amount' => 99999,
                'created_at' => '2026-01-02 11:00:00',
                'updated_at' => '2026-01-02 11:00:00',
            ],
        ]);

        DB::table('order_items')->insert([
            [
                'order_id' => 1,
                'menu_id' => 1,
                'quantity' => 2,
                'unit_price' => 20000,
                'cost_price' => 8000,
                'subtotal' => 40000,
            ],
            [
                'order_id' => 1,
                'menu_id' => 2,
                'quantity' => 1,
                'unit_price' => 15000,
                'cost_price' => 5000,
                'subtotal' => 15000,
            ],
            [
                'order_id' => 2,
                'menu_id' => 1,
                'quantity' => 1,
                'unit_price' => 20000,
                'cost_price' => 8000,
                'subtotal' => 20000,
            ],
            [
                'order_id' => 3,
                'menu_id' => 1,
                'quantity' => 9,
                'unit_price' => 20000,
                'cost_price' => 8000,
                'subtotal' => 180000,
            ],
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Susu',
            'unit' => 'ml',
            'batch_mode' => 'none',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('menu_ingredients')->insert([
            'menu_id' => 1,
            'ingredient_id' => $ingredientId,
            'quantity_used' => 10,
            'unit' => 'ml',
        ]);
    }
}
