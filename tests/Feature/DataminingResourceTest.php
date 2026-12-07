<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\KlasterisasiMenuResource\Pages\ListKlasterisasiMenu;
use App\Filament\Resources\PrediksiBahanBakuResource\Pages\ListPrediksiBahanBaku;
use App\Filament\Resources\PrediksiMenuResource\Pages\ListPrediksiMenu;
use App\Filament\Resources\PrediksiMenuResource\Pages\ViewPrediksiMenu;
use App\Filament\Widgets\PredictionBacktestWidget;
use App\Filament\Widgets\PredictionsPerDayWidget;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\User;
use App\Support\DataminingPayload;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;
use Tests\TestCase;

class DataminingResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    private function makeRun(): DataminingRun
    {
        return DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'parameters' => ['date_from' => '2025-01-01', 'date_to' => '2025-06-30'],
            'payload' => DataminingWidgetFixtures::menuPrediction(),
        ]);
    }

    private function makeHorizonRun(): DataminingRun
    {
        $payload = DataminingWidgetFixtures::menuPrediction(7);

        $payload['tables']['predictions'] = [
            ['nama_menu' => 'Kopi Robusta', 'total_forecast' => 91.0, 'forecast_7d' => 91.0, 'mape' => 10.0, 'satuan' => 'unit'],
        ];
        $payload['tables']['summary_table'] = [
            ['nama_menu' => 'Kopi Robusta', 'total_forecast' => 91.0, 'avg_per_day' => 13.0, 'mae' => 5, 'rmse' => 7, 'mape' => 10, 'smape' => 9, 'model' => 'Prophet'],
        ];
        $payload['tables']['prediction_days'] = array_map(
            fn (int $day): array => [
                'nama' => 'Kopi Robusta',
                'tanggal' => '2025-07-0'.$day,
                'hari' => 'Senin',
                'prediksi' => 10 + $day,
                'batas_bawah' => 8 + $day,
                'batas_atas' => 12 + $day,
            ],
            range(1, 7),
        );
        $payload['tables']['backtest'] = [[
            'horizon_days' => 7,
            'method' => 'last_n_test_days',
            'items' => 2,
            'evaluated' => 1,
            'skipped' => 1,
            'mae' => 1.5,
            'rmse' => 2.5,
            'mape' => 8.0,
            'smape' => 7.5,
        ]];

        return DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'parameters' => [
                'date_from' => '2025-01-01',
                'date_to' => '2025-06-30',
                'menu_ids' => [1, 2],
                'ingredient_ids' => [],
                'horizon_days' => 7,
            ],
            'payload' => $payload,
        ]);
    }

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin, 'admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_list_page_renders_run_history(): void
    {
        $this->actingAsAdmin();
        $this->makeRun();

        Livewire::test(ListPrediksiMenu::class)
            ->assertOk()
            ->assertSee('Jumlah Menu');
    }

    public function test_view_page_renders_result_widgets(): void
    {
        $this->actingAsAdmin();
        $run = $this->makeRun();

        Livewire::test(ViewPrediksiMenu::class, ['record' => $run->public_id])
            ->assertOk()
            ->assertSeeHtml('DataminingBusinessSummaryWidget')
            ->assertSeeHtml('DataminingBusinessNarrativeWidget')
            ->assertSeeHtml('PredictionChartWidget')
            ->assertSeeHtml('PredictionSummaryWidget')
            ->assertSeeHtml('PredictionBacktestWidget');
    }

    public function test_view_page_shows_the_daily_horizon_and_backtest(): void
    {
        $this->actingAsAdmin();
        $run = $this->makeHorizonRun();

        Livewire::test(ViewPrediksiMenu::class, ['record' => $run->public_id])
            ->assertOk()
            ->assertSeeHtml('PredictionBacktestWidget')
            ->assertSee('Item Dipilih')
            ->assertSee('2 menu')
            ->assertSee('7 hari');

        Livewire::test(PredictionsPerDayWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Prediksi 7 Hari ke Depan')
            ->assertSee('Kopi Robusta');

        Livewire::test(PredictionBacktestWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Backtest 7 Hari')
            ->assertSee('MAE')
            ->assertSee('Item Dilewati');
    }

    public function test_clustering_run_table_has_no_horizon_column(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ListKlasterisasiMenu::class)
            ->assertOk()
            ->assertSee('Item Dipilih')
            ->assertDontSee('Horizon');
    }

    public function test_prediction_action_forwards_menu_selection_and_horizon(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $menuIds = Menu::factory()->count(3)->create()->pluck('id')->all();

        Livewire::test(ListPrediksiMenu::class)
            ->callAction('jalankan', data: [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'menu_ids' => array_map('strval', [$menuIds[2], $menuIds[0]]),
                'horizon_days' => '7',
            ])
            ->assertHasNoFormErrors();

        $run = DataminingRun::query()->where('type', 'prediction')->latest('id')->firstOrFail();
        $sortedIds = [$menuIds[2], $menuIds[0]];
        sort($sortedIds);

        $this->assertSame([$menuIds[2], $menuIds[0]], $run->parameters['menu_ids']);
        $this->assertSame(7, $run->parameters['horizon_days']);

        Queue::assertPushed(RunDataMiningJob::class, function (RunDataMiningJob $job) use ($sortedIds): bool {
            return str_contains($job->cacheKey, 'menus='.implode(',', $sortedIds))
                && str_contains($job->cacheKey, 'days=7');
        });
    }

    public function test_ingredient_prediction_action_forwards_ingredient_selection(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $ingredientIds = Ingredient::factory()
            ->count(3)
            ->create(['batch_mode' => 'fefo'])
            ->pluck('id')
            ->all();

        Livewire::test(ListPrediksiBahanBaku::class)
            ->callAction('jalankan', data: [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'ingredient_ids' => array_map('strval', [$ingredientIds[1], $ingredientIds[0]]),
                'horizon_days' => '1',
            ])
            ->assertHasNoFormErrors();

        $run = DataminingRun::query()
            ->where('type', 'prediction-bahan-baku')
            ->latest('id')
            ->firstOrFail();

        $sortedIds = [$ingredientIds[1], $ingredientIds[0]];
        sort($sortedIds);

        $this->assertSame([$ingredientIds[1], $ingredientIds[0]], $run->parameters['ingredient_ids']);
        $this->assertSame(1, $run->parameters['horizon_days']);

        Queue::assertPushed(RunDataMiningJob::class, function (RunDataMiningJob $job) use ($sortedIds): bool {
            return str_contains($job->cacheKey, 'ingredients='.implode(',', $sortedIds))
                && str_contains($job->cacheKey, 'days=1');
        });
    }

    public function test_prediction_action_rejects_more_than_ten_items(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $menuIds = Menu::factory()->count(11)->create()->pluck('id')->all();

        Livewire::test(ListPrediksiMenu::class)
            ->callAction('jalankan', data: [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'menu_ids' => array_map('strval', $menuIds),
                'horizon_days' => '7',
            ])
            ->assertHasFormErrors(['menu_ids']);

        $this->assertDatabaseCount('datamining_runs', 0);
    }

    public function test_prediction_action_rejects_horizon_outside_one_to_seven(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $menuIds = Menu::factory()->count(1)->create()->pluck('id')->all();

        Livewire::test(ListPrediksiMenu::class)
            ->callAction('jalankan', data: [
                'date_from' => '2026-01-01',
                'date_to' => '2026-01-31',
                'menu_ids' => array_map('strval', $menuIds),
                'horizon_days' => '8',
            ])
            ->assertHasFormErrors(['horizon_days']);

        $this->assertDatabaseCount('datamining_runs', 0);
    }

    public function test_action_shows_error_instead_of_crashing_when_range_is_too_large(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        Livewire::test(ListPrediksiMenu::class)
            ->callAction('jalankan', data: [
                'date_from' => '2024-01-01',
                'date_to' => '2026-01-01',
                'horizon_days' => '7',
            ])
            ->assertNotified('Data mining tidak dapat dijalankan');

        $this->assertDatabaseCount('datamining_runs', 0);
    }
}
