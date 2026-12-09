<?php

namespace Tests\Feature;

use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Services\DataMiningFingerprint;
use App\Services\DataMiningRunner;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\Feature\Datamining\Fixtures\SeedsDataminingOrders;
use Tests\TestCase;

class DataminingForecastSelectionTest extends TestCase
{
    use RefreshDatabase;
    use SeedsDataminingOrders;

    private function payload(string $menu = 'Kopi'): array
    {
        $payload = DataminingPayloadFixtures::menuPrediction();

        foreach (['predictions', 'summary_table'] as $table) {
            foreach ($payload['tables'][$table] as $index => $row) {
                $payload['tables'][$table][$index]['nama_menu'] = $menu;
            }
        }

        return $payload;
    }

    private function runner(string $fingerprint = 'fp'): DataMiningRunner
    {
        $this->mock(DataMiningFingerprint::class, function ($mock) use ($fingerprint): void {
            $mock->shouldReceive('for')->andReturn($fingerprint);
        });

        return app(DataMiningRunner::class);
    }

    public function test_cache_key_matches_the_t16_python_contract(): void
    {
        config(['datamining.code_version' => '3a']);
        $runner = $this->runner();

        $this->assertSame(
            'datamining:prediction:2026-01-01:2026-01-31:fp:3a',
            $runner->cacheKey('prediction', '2026-01-01', '2026-01-31'),
        );

        $this->assertSame(
            'datamining:prediction:2026-01-01:2026-01-31:menus=1,3:days=7:fp:3a',
            $runner->cacheKey(
                'prediction',
                '2026-01-01',
                '2026-01-31',
                DataminingSelection::fromInput([3, 1], null, 7),
            ),
        );

        $this->assertSame(
            'datamining:prediction-bahan-baku:2026-01-01:2026-01-31:ingredients=2,5:fp:3a',
            $runner->cacheKey(
                'prediction-bahan-baku',
                '2026-01-01',
                '2026-01-31',
                DataminingSelection::fromInput(null, [5, 2]),
            ),
        );
    }

    /**
     * The Python suite reads the same fixture, so the two cache-key builders
     * cannot drift apart without a failing test on one side.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cacheKeyVectors(): array
    {
        $path = dirname(__DIR__, 2).'/datamining/fixtures/cache_key_vectors.json';
        $vectors = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $cases = [];

        foreach ($vectors as $vector) {
            $cases[$vector['name']] = [$vector];
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $vector
     */
    #[DataProvider('cacheKeyVectors')]
    public function test_cache_key_matches_the_shared_python_vectors(array $vector): void
    {
        config(['datamining.code_version' => $vector['code_version']]);
        $runner = $this->runner($vector['fingerprint']);

        $this->assertSame(
            $vector['expected'],
            $runner->cacheKey(
                $vector['type'],
                $vector['date_from'],
                $vector['date_to'],
                DataminingSelection::fromInput(
                    $vector['menu_ids'] ?: null,
                    $vector['ingredient_ids'] ?: null,
                    $vector['horizon_days'],
                ),
            ),
        );
    }

    public function test_selection_order_does_not_change_the_cache_key(): void
    {
        $runner = $this->runner();

        $this->assertSame(
            $runner->cacheKey(
                'prediction',
                '2026-01-01',
                '2026-01-31',
                DataminingSelection::fromInput([3, 1]),
            ),
            $runner->cacheKey(
                'prediction',
                '2026-01-01',
                '2026-01-31',
                DataminingSelection::fromInput([1, 3]),
            ),
        );
    }

    public function test_dispatch_stores_selection_and_horizon_in_run_parameters(): void
    {
        Queue::fake();
        Cache::flush();
        $this->seedDataminingOrders();

        $payload = $this->payload();

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => $payload,
        ]));

        $runner = $this->runner();
        $run = $runner->dispatch(
            'prediction',
            '2026-01-01',
            '2026-01-31',
            DataminingSelection::fromInput(['3', '1', '3'], null, '7'),
        );

        $this->assertSame('completed', $run->status);
        $this->assertSame([3, 1], $run->parameters['menu_ids']);
        $this->assertSame([], $run->parameters['ingredient_ids']);
        $this->assertSame(7, $run->parameters['horizon_days']);
        $this->assertEquals(DataminingPayload::normalize($payload, 'prediction'), $run->payload);

        Queue::assertNothingPushed();
        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $body['menu_ids'] === [3, 1]
                && $body['ingredient_ids'] === []
                && $body['horizon_days'] === 7
                && $body['fingerprint'] === 'fp'
                && $body['code_version'] === '3a';
        });
    }

    public function test_changing_the_selection_never_reuses_the_previous_cache_entry(): void
    {
        Queue::fake();
        Cache::flush();
        $this->seedDataminingOrders();

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => $this->payload('Menu baru'),
        ]));

        $runner = $this->runner();
        $firstChoice = DataminingSelection::fromInput([1, 2], null, 7);
        $firstKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31', $firstChoice);
        Cache::put($firstKey, $this->payload('Menu lama'), 3600);

        $firstRun = $runner->dispatch('prediction', '2026-01-01', '2026-01-31', $firstChoice);
        $this->assertSame('completed', $firstRun->status);
        $this->assertSame('Menu lama', $firstRun->payload['tables']['predictions'][0]['nama_menu']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();

        $secondChoice = DataminingSelection::fromInput([1], null, 7);
        $secondRun = $runner->dispatch('prediction', '2026-01-01', '2026-01-31', $secondChoice);

        $this->assertSame('completed', $secondRun->status);
        $this->assertSame('Menu baru', $secondRun->payload['tables']['predictions'][0]['nama_menu']);
        Queue::assertNothingPushed();
        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $body['menu_ids'] === [1];
        });
        $this->assertNotSame(
            $firstKey,
            $runner->cacheKey('prediction', '2026-01-01', '2026-01-31', $secondChoice),
        );
    }

    public function test_job_forwards_selection_and_adopts_the_python_cache_key(): void
    {
        config(['datamining.api_key' => '']);
        $this->seedDataminingOrders();
        $payload = $this->payload();

        Http::fake(fn () => Http::response(['status' => 'ok', 'payload' => $payload], 200, [
            'X-Datamining-Cache-Key' => 'datamining:prediction:2026-01-01:2026-01-31:menus=1,3:days=7:fp:3a',
        ]));

        $run = DataminingRun::create([
            'type' => 'prediction',
            'status' => 'running',
            'parameters' => [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'menu_ids' => [3, 1],
                'ingredient_ids' => [],
                'horizon_days' => 7,
            ],
        ]);

        (new RunDataMiningJob($run->id, 'datamining:local', 'fp', '3a'))->handle();

        Http::assertSent(function ($request): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/run')
                && $body['menu_ids'] === [3, 1]
                && $body['ingredient_ids'] === []
                && $body['horizon_days'] === 7
                && $body['fingerprint'] === 'fp'
                && $body['code_version'] === '3a';
        });

        $this->assertSame('completed', $run->refresh()->status);
        $this->assertEquals(
            DataminingPayload::normalize($payload, 'prediction'),
            Cache::get('datamining:prediction:2026-01-01:2026-01-31:menus=1,3:days=7:fp:3a'),
        );
        $this->assertNull(Cache::get('datamining:local'));
    }

    public function test_more_than_ten_selected_items_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Maksimal 10 item');

        DataminingSelection::fromInput(range(1, 11));
    }

    public function test_menu_and_ingredient_selection_cannot_be_combined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pilih menu atau bahan baku');

        DataminingSelection::fromInput([1], [2]);
    }

    public function test_horizon_outside_one_to_seven_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DataminingSelection::fromInput(null, null, 8);
    }
}
