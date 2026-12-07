<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Widgets\DataminingBusinessNarrativeWidget;
use App\Filament\Widgets\DataminingBusinessSummaryWidget;
use App\Filament\Widgets\PredictionSummaryWidget;
use App\Models\DataminingRun;
use App\Models\User;
use App\Support\DataminingPayload;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class DataminingBusinessSummaryWidgetTest extends TestCase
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
        $payload = DataminingPayloadFixtures::menuPrediction();
        $payload['summary']['total_menu'] = 1;
        $payload['tables']['predictions'] = [[
            'nama_menu' => 'Kopi Robusta',
            'total_forecast' => 12.0,
            'forecast_7d' => 42.0,
            'forecast_30d' => 180.0,
            'mape' => 8.5,
            'satuan' => 'unit',
        ]];
        $payload['tables']['summary_table'] = [[
            'nama_menu' => 'Kopi Robusta',
            'total_forecast' => 12.0,
            'avg_per_day' => 6.0,
            'mae' => 1.2,
            'rmse' => 1.8,
            'mape' => 8.5,
            'smape' => 8.0,
            'model' => 'Prophet',
        ]];
        $payload['tables']['feature_importance'] = [[
            'item' => 'Kopi Robusta',
            'Weekday' => 2.0,
            'Weekend' => 3.0,
        ]];

        return DataminingRun::create([
            'type' => 'prediction',
            'status' => 'completed',
            'parameters' => ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'],
            'payload' => $payload,
        ]);
    }

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_business_summary_shows_horizon_and_plain_language(): void
    {
        $this->actingAsAdmin();
        $run = $this->makeRun();

        Livewire::test(DataminingBusinessSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Perkiraan 7 Hari')
            ->assertSee('42');

        Livewire::test(DataminingBusinessNarrativeWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Apa artinya?')
            ->assertSee('Tingkat keyakinan')
            ->assertSee('Kopi Robusta')
            ->assertSee('Prakiraan menu teratas (7 hari)');
    }

    public function test_narrative_widget_renders_from_schema_without_a_custom_blade_view(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/filament/widgets/datamining-business-narrative.blade.php'));
    }

    public function test_technical_metrics_are_still_available_in_the_advanced_tab(): void
    {
        $this->actingAsAdmin();
        $run = $this->makeRun();

        Livewire::test(PredictionSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('MAE');
    }
}
