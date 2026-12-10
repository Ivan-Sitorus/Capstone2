<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Profiles\Profile;
use App\Services\Datamining\MiningClient;
use App\Support\DataminingSelection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class MiningClientTest extends TestCase
{
    public function test_auth_headers_follow_config(): void
    {
        config(['datamining.api_key' => 'shared-secret']);
        $this->assertSame(['X-API-Key' => 'shared-secret'], MiningClient::authHeaders());

        config(['datamining.api_key' => '']);
        $this->assertSame([], MiningClient::authHeaders());
    }

    public function test_pipeline_request_carries_selection_without_credentials(): void
    {
        $run = new DataminingRun([
            'type' => 'prediction',
            'parameters' => [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'horizon_days' => 7,
            ],
        ]);

        $body = (new MiningClient)->pipelineRequest(
            $run,
            ['schema_version' => 1, 'rows' => [['Tanggal' => '2026-01-01']], 'total_transactions' => 1],
            DataminingSelection::fromInput([1], null, 7),
            'fp',
            '3a',
        );

        $this->assertSame('prediction', $body['type']);
        $this->assertSame([1], $body['menu_ids']);
        $this->assertSame(7, $body['horizon_days']);
        $this->assertSame('fp', $body['fingerprint']);
        $this->assertStringNotContainsString('password', strtolower(json_encode($body, JSON_THROW_ON_ERROR)));
    }

    public function test_send_returns_payload_and_adopted_cache_key(): void
    {
        config(['datamining.api_key' => 'shared-secret']);

        $fixture = DataminingPayloadFixtures::menuPrediction();

        Http::fake([
            '*' => Http::response(
                ['status' => 'ok', 'payload' => $fixture],
                200,
                ['X-Datamining-Cache-Key' => 'datamining:adopted'],
            ),
        ]);

        $result = (new MiningClient)->send(['run_id' => 1, 'type' => 'prediction']);

        $this->assertEquals($fixture, $result['payload']);
        $this->assertSame('datamining:adopted', $result['cache_key']);

        Http::assertSent(fn ($request): bool => $request->hasHeader('X-API-Key', 'shared-secret')
            && str_ends_with($request->url(), '/run'));
    }

    public function test_send_maps_http_failure_detail(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Data terlalu sedikit.'], 422)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Data terlalu sedikit.');

        (new MiningClient)->send(['run_id' => 1]);
    }

    public function test_send_rejects_invalid_envelope(): void
    {
        Http::fake(['*' => Http::response(['status' => 'error'], 200)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('respons yang tidak valid');

        (new MiningClient)->send(['run_id' => 1]);
    }

    public function test_exception_message_maps_timeout_and_generic_errors(): void
    {
        config(['datamining.timeout' => 5]);
        $client = new MiningClient;

        $this->assertSame(
            'Pipeline data mining melebihi batas waktu 5 detik.',
            $client->exceptionMessage(new ConnectionException('cURL error 28: Operation timed out')),
        );
        $this->assertSame(
            'Tidak dapat terhubung ke service data mining.',
            $client->exceptionMessage(new ConnectionException('Connection refused')),
        );
        $this->assertSame(
            'gagal',
            $client->exceptionMessage(new RuntimeException('gagal')),
        );
    }

    public function test_vps_profile_honors_the_configured_900_second_timeout(): void
    {
        config([
            'profiles.active' => Profile::Vps->value,
            'datamining.timeout' => 900,
        ]);

        $this->assertSame(900, MiningClient::pipelineTimeoutSeconds());
        $this->assertSame(
            'Pipeline data mining melebihi batas waktu 900 detik.',
            (new MiningClient)->exceptionMessage(
                new ConnectionException('cURL error 28: Operation timed out'),
            ),
        );
    }

    public function test_vercel_profile_keeps_the_60_second_synchronous_cap(): void
    {
        config([
            'profiles.active' => Profile::Vercel->value,
            'datamining.timeout' => 900,
        ]);

        $this->assertSame(60, MiningClient::pipelineTimeoutSeconds());
    }

    public function test_http_failure_without_detail_uses_status_message(): void
    {
        Http::fake(['*' => Http::response('', 403)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('menolak autentikasi (HTTP 403)');

        (new MiningClient)->send(['run_id' => 1]);
    }
}
