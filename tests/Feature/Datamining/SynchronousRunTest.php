<?php

namespace Tests\Feature\Datamining;

use App\Exceptions\QueryTooLargeException;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\Feature\Datamining\Fixtures\SeedsDataminingOrders;
use Tests\TestCase;

/**
 * Kontrak run data mining sinkron (P6-13): request pengguna menunggu HTTP
 * `/run`, payload v2 langsung tersimpan, dan kegagalan service menjadi baris
 * `failed` dengan pesan yang bisa ditampilkan — bukan exception ke halaman.
 */
class SynchronousRunTest extends TestCase
{
    use RefreshDatabase;
    use SeedsDataminingOrders;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
        Cache::flush();
        $this->seedDataminingOrders();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DataminingPayload::flush();
        Cache::flush();

        parent::tearDown();
    }

    public function test_successful_run_persists_completed_payload_and_duration(): void
    {
        config(['datamining.api_key' => 'shared-secret']);

        $start = Carbon::parse('2026-12-10 10:00:00');
        Carbon::setTestNow($start);

        $payload = DataminingPayloadFixtures::association();

        Http::fake(function () use ($payload, $start) {
            // Simulasikan pipeline 2 detik agar durasi tersimpan lewat
            // created_at/updated_at (skema datamining_runs tidak punya kolom
            // durasi terpisah).
            Carbon::setTestNow($start->copy()->addSeconds(2));

            return Http::response(
                ['status' => 'ok', 'payload' => $payload],
                200,
                ['X-Datamining-Cache-Key' => 'datamining:adopted:sync'],
            );
        });

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('completed', $run->status);
        $this->assertNull($run->error);
        $this->assertEquals(
            DataminingPayload::normalize($payload, 'association'),
            $run->payload,
        );
        $this->assertSame(2, (int) $run->created_at->diffInSeconds($run->updated_at));

        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $request->hasHeader('X-API-Key', 'shared-secret')
                && $body['type'] === 'association'
                && $body['dataset']['schema_version'] === 1;
        });
    }

    public function test_sync_run_restores_the_previous_php_time_limit(): void
    {
        $previous = ini_get('max_execution_time');

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => DataminingPayloadFixtures::association(),
        ]));

        app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame($previous, ini_get('max_execution_time'));
    }

    public function test_upstream_server_error_marks_run_failed_without_throwing(): void
    {
        config(['datamining.api_key' => 'shared-secret']);

        Http::fake(fn () => Http::response(['detail' => 'Mesin mining gagal.'], 500));

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('failed', $run->status);
        $this->assertNull($run->payload);
        $this->assertStringContainsString('Mesin mining gagal.', (string) $run->error);
        Http::assertSentCount(1);
    }

    public function test_client_error_is_not_retried(): void
    {
        Http::fake(fn () => Http::response(['detail' => 'Data terlalu sedikit.'], 422));

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Data terlalu sedikit.', (string) $run->error);
        Http::assertSentCount(1);
    }

    public function test_timeout_marks_run_failed_and_attempts_once(): void
    {
        config(['datamining.timeout' => 5]);

        $attempts = 0;

        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException(
                'cURL error 28: Operation timed out after 5000 milliseconds',
            );
        });

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('batas waktu 5 detik', (string) $run->error);
        $this->assertStringNotContainsString('504', (string) $run->error);
        $this->assertSame(1, $attempts);
    }

    public function test_connection_error_is_retried_once_before_succeeding(): void
    {
        $payload = DataminingPayloadFixtures::association();
        $attempts = 0;

        Http::fake(function () use (&$attempts, $payload) {
            $attempts++;

            if ($attempts === 1) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['status' => 'ok', 'payload' => $payload]);
        });

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $attempts);
        Http::assertSentCount(1);
    }

    public function test_missing_service_url_fails_with_clear_message(): void
    {
        config(['datamining.url' => '']);

        Http::fake();

        $run = app(DataMiningRunner::class)->dispatch(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('DATAMINING_URL', (string) $run->error);
        Http::assertNothingSent();
    }

    public function test_android_profile_is_forbidden_before_any_http_call(): void
    {
        config(['profiles.active' => Profile::Android->value]);
        $this->app->forgetInstance(ProfileManager::class);

        Http::fake();

        try {
            app(DataMiningRunner::class)->dispatch(
                'association',
                '2026-01-01',
                '2026-01-01',
            );

            $this->fail('Android harus menolak run data mining.');
        } catch (QueryTooLargeException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
            $this->assertStringContainsString('dinonaktifkan', $exception->getMessage());
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('datamining_runs', 0);
    }
}
