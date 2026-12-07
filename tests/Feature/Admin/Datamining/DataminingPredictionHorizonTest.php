<?php

namespace Tests\Feature\Admin\Datamining;

use App\Filament\Widgets\DataminingRunStatsWidget;
use App\Filament\Widgets\PredictionBahanBakuChartWidget;
use App\Filament\Widgets\PredictionBahanBakuSummaryWidget;
use App\Filament\Widgets\PredictionChartWidget;
use App\Filament\Widgets\PredictionsPerDayWidget;
use App\Filament\Widgets\PredictionSummaryWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;

class DataminingPredictionHorizonTest extends DataminingWidgetTestCase
{
    public function test_menu_prediction_widgets_read_horizon_from_summary(): void
    {
        $run = $this->createRun('prediction', DataminingWidgetFixtures::menuPrediction(21));

        $this->widget(PredictionSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('21 hari ke depan');

        $this->widget(PredictionsPerDayWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Prediksi 21 Hari ke Depan');

        $widget = new PredictionChartWidget;
        $widget->runId = $run->id;

        $this->assertSame(
            'Total Prediksi Penjualan per Menu (21 hari ke depan)',
            $widget->getHeading(),
        );
    }

    public function test_ingredient_prediction_widgets_read_horizon_from_summary(): void
    {
        $run = $this->createRun('prediction-bahan-baku', DataminingWidgetFixtures::ingredientPrediction(14));

        $this->widget(PredictionBahanBakuSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('14 hari ke depan');

        $this->widget(PredictionsPerDayWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Prediksi 14 Hari ke Depan');

        $widget = new PredictionBahanBakuChartWidget;
        $widget->runId = $run->id;

        $this->assertSame(
            'Total Prediksi Penggunaan Bahan Baku (14 hari ke depan)',
            $widget->getHeading(),
        );

        $statsWidget = new DataminingRunStatsWidget;
        $statsWidget->runId = $run->id;

        /** @var array<int, Stat> $stats */
        $stats = $this->invoke($statsWidget, 'getStats');
        $values = [];

        foreach ($stats as $stat) {
            $values[(string) $stat->getLabel()] = $stat->getValue();
        }

        $this->assertSame('14 hari', $values['Horizon Prediksi']);
    }

    public function test_top_level_legacy_horizon_is_not_used(): void
    {
        $run = $this->createRun('prediction', DataminingWidgetFixtures::legacyV1());

        $this->assertArrayHasKey('horizon_days', $run->payload);

        $this->widget(PredictionsPerDayWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Prediksi Harian')
            ->assertDontSee('Prediksi 7 Hari ke Depan');

        $this->widget(PredictionSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertDontSee('7 hari ke depan');
    }
}
