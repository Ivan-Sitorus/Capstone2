<?php

namespace Tests\Feature\Datamining;

use App\Exceptions\QueryTooLargeException;
use App\Models\DataminingRun;
use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataMiningRunnerStatelessContractTest extends TestCase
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

        parent::tearDown();
    }

    public function test_prediction_dataset_is_bounded_and_uses_canonical_columns(): void
    {
        $this->seedOrders();

        $dataset = app(DataMiningRunner::class)->datasetFor(
            'prediction',
            '2026-01-01',
            '2026-01-31',
            DataminingSelection::fromInput([1], null, 2),
        );

        $this->assertSame(DataMiningRunner::DATASET_SCHEMA_VERSION, $dataset['schema_version']);
        $this->assertSame(2, $dataset['total_transactions']);
        $this->assertCount(2, $dataset['rows']);
        $this->assertSame(
            ['Tanggal', 'Nama Item', 'Jumlah', 'Keuntungan'],
            array_keys($dataset['rows'][0]),
        );
        $this->assertSame('2026-01-01', $dataset['rows'][0]['Tanggal']);
        $this->assertSame('Kopi', $dataset['rows'][0]['Nama Item']);
        $this->assertSame(2.0, (float) $dataset['rows'][0]['Jumlah']);
        $this->assertSame(1.0, (float) $dataset['rows'][1]['Jumlah']);

        $encoded = json_encode($dataset, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('password', strtolower($encoded));
        $this->assertStringNotContainsString('db_password', strtolower($encoded));
        $this->assertStringNotContainsString('psycopg', strtolower($encoded));
    }

    public function test_association_dataset_uses_transaction_rows_and_date_bounds(): void
    {
        $this->seedOrders();

        $dataset = app(DataMiningRunner::class)->datasetFor(
            'association',
            '2026-01-01',
            '2026-01-01',
        );

        $this->assertSame(1, $dataset['total_transactions']);
        $this->assertCount(2, $dataset['rows']);
        $this->assertSame(
            ['Tanggal', 'Order_id', 'Nama Item'],
            array_keys($dataset['rows'][0]),
        );
        $this->assertSame('ORD-001', $dataset['rows'][0]['Order_id']);
        $this->assertSame('Kopi', $dataset['rows'][0]['Nama Item']);
    }

    public function test_ingredient_dataset_is_derived_from_menu_ingredient_usage(): void
    {
        $this->seedOrders();

        $dataset = app(DataMiningRunner::class)->datasetFor(
            'clustering-bahan-baku',
            '2026-01-01',
            '2026-01-31',
        );

        $this->assertSame(2, $dataset['total_transactions']);
        $this->assertNotEmpty($dataset['rows']);
        $this->assertSame(
            ['Tanggal', 'Bahan_Baku', 'Unit', 'Jumlah_Digunakan'],
            array_keys($dataset['rows'][0]),
        );
        $this->assertSame('Susu', $dataset['rows'][0]['Bahan_Baku']);
        $this->assertSame('ml', $dataset['rows'][0]['Unit']);
    }

    public function test_execute_sends_dataset_and_persists_canonical_v2_payload(): void
    {
        config([
            'datamining.api_key' => 'shared-secret',
            'datamining.timeout' => 30,
        ]);

        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'menu_ids' => [1],
            'ingredient_ids' => [],
            'horizon_days' => 7,
        ]);

        $fixture = DataminingPayloadFixtures::menuPrediction();
        $adoptedKey = 'datamining:prediction:adopted';

        Http::fake(function ($request) use ($fixture, $adoptedKey) {
            return Http::response(
                ['status' => 'ok', 'run_id' => 1, 'payload' => $fixture],
                200,
                ['X-Datamining-Cache-Key' => $adoptedKey],
            );
        });

        $result = app(DataMiningRunner::class)->execute($run, 'datamining:local', 'fp', '3a');

        $this->assertSame('completed', $result->status);
        $this->assertNull($result->error);
        $this->assertEquals(
            DataminingPayload::normalize($fixture, 'prediction'),
            $result->payload,
        );
        $this->assertEquals(
            DataminingPayload::normalize($fixture, 'prediction'),
            Cache::get($adoptedKey),
        );

        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $request->hasHeader('X-API-Key', 'shared-secret')
                && $body['run_id'] === 1
                && $body['type'] === 'prediction'
                && $body['menu_ids'] === [1]
                && $body['horizon_days'] === 7
                && $body['dataset']['schema_version'] === 1
                && count($body['dataset']['rows']) === 2
                && array_keys($body['dataset']['rows'][0]) === [
                    'Tanggal', 'Nama Item', 'Jumlah', 'Keuntungan',
                ];
        });
    }

    public function test_execute_maps_http_failure_to_run_error(): void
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
            app(DataMiningRunner::class)->execute($run, 'datamining:local');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('butuh minimal 3 hari', $exception->getMessage());
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('butuh minimal 3 hari', (string) $run->error);
    }

    public function test_execute_maps_server_failure_message(): void
    {
        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'horizon_days' => 2,
        ]);

        Http::fake(fn () => Http::response(['message' => 'Mesin sedang sibuk.'], 503));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mesin sedang sibuk.');

        app(DataMiningRunner::class)->execute($run, 'datamining:local');
    }

    public function test_execute_maps_timeout_to_clear_error(): void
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
            app(DataMiningRunner::class)->execute($run, 'datamining:local');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('batas waktu 5 detik', $exception->getMessage());
        }

        $this->assertSame('failed', $run->refresh()->status);
    }

    public function test_execute_rejects_non_v2_payload_without_fallback(): void
    {
        $this->seedOrders();

        $run = $this->makeRun('prediction', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'horizon_days' => 2,
        ]);

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'run_id' => $run->id,
            'payload' => ['status' => 'success', 'total_menu' => 2],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Payload data mining v2 tidak valid');

        try {
            app(DataMiningRunner::class)->execute($run, 'datamining:local');
        } finally {
            $this->assertSame('failed', $run->refresh()->status);
            $this->assertNull($run->payload);
        }
    }

    public function test_pipeline_request_has_no_database_credentials(): void
    {
        $run = $this->makeRun('association', [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        $body = app(DataMiningRunner::class)->pipelineRequest(
            $run,
            [
                'schema_version' => 1,
                'rows' => [['Tanggal' => '2026-01-01', 'Order_id' => 'ORD-1', 'Nama Item' => 'Kopi']],
                'total_transactions' => 1,
            ],
            DataminingSelection::none(),
            'fp',
            '3a',
        );

        $encoded = strtolower(json_encode($body, JSON_THROW_ON_ERROR));

        foreach (['password', 'dsn', 'db_host', 'db_user', 'credentials', 'psycopg'] as $needle) {
            $this->assertStringNotContainsString($needle, $encoded);
        }

        $this->assertSame('association', $body['type']);
        $this->assertSame(1, $body['dataset']['schema_version']);
        $this->assertSame('2026-01-01', $body['dataset']['rows'][0]['Tanggal']);
    }

    public function test_unknown_type_is_rejected_before_any_query(): void
    {
        $this->expectException(QueryTooLargeException::class);

        app(DataMiningRunner::class)->datasetFor('drop-table');
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function makeRun(string $type, array $parameters): DataminingRun
    {
        return DataminingRun::create([
            'type' => $type,
            'status' => 'running',
            'parameters' => $parameters,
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
