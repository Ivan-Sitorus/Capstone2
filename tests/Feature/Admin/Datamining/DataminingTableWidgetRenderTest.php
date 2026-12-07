<?php

namespace Tests\Feature\Admin\Datamining;

use App\Filament\Widgets\AssociationSummaryWidget;
use App\Filament\Widgets\FrequentItemsWidget;
use App\Filament\Widgets\KategorisasiMenuWidget;
use App\Filament\Widgets\PredictionBacktestWidget;
use App\Filament\Widgets\PredictionBahanBakuSummaryWidget;
use App\Filament\Widgets\PredictionsPerDayWidget;
use App\Filament\Widgets\PredictionSummaryWidget;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;

class DataminingTableWidgetRenderTest extends DataminingWidgetTestCase
{
    public function test_association_rules_and_frequent_items_render_from_tables(): void
    {
        $run = $this->createRun('association');

        $this->widget(AssociationSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Kopi')
            ->assertSee('Roti')
            ->assertSee('Lift');

        $this->widget(FrequentItemsWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Kopi')
            ->assertSee('10');
    }

    public function test_kategorisasi_menu_renders_from_table_rows(): void
    {
        $run = $this->createRun('clustering');

        $this->widget(KategorisasiMenuWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Paling Laris')
            ->assertSee('Kopi')
            ->assertSee('Rp');
    }

    public function test_prediction_summary_table_renders_with_horizon_from_summary(): void
    {
        $run = $this->createRun('prediction');

        $this->widget(PredictionSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Kopi')
            ->assertSee('Prophet')
            ->assertSee('7 hari ke depan');
    }

    public function test_prediction_bahan_baku_summary_table_renders_with_horizon_from_summary(): void
    {
        $run = $this->createRun('prediction-bahan-baku');

        $this->widget(PredictionBahanBakuSummaryWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Susu')
            ->assertSee('ml')
            ->assertSee('14 hari ke depan');
    }

    public function test_predictions_per_day_renders_flat_prediction_days_table(): void
    {
        $run = $this->createRun('prediction');

        $this->widget(PredictionsPerDayWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Prediksi 7 Hari ke Depan')
            ->assertSee('Kopi')
            ->assertSee('Sabtu')
            ->assertSee('10');
    }

    public function test_backtest_renders_from_table_and_summary_horizon(): void
    {
        $run = $this->createRun('prediction');

        $this->widget(PredictionBacktestWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Backtest 7 Hari')
            ->assertSee('MAE')
            ->assertSee('Item Dilewati');
    }

    public function test_table_widgets_ignore_legacy_v1_payload_without_fallback(): void
    {
        $run = $this->createRun('prediction', DataminingWidgetFixtures::legacyV1());

        foreach ([
            PredictionSummaryWidget::class,
            PredictionBahanBakuSummaryWidget::class,
            PredictionsPerDayWidget::class,
            PredictionBacktestWidget::class,
        ] as $widget) {
            $this->widget($widget, ['runId' => $run->id])
                ->assertOk()
                ->assertDontSee('Kopi');
        }

        $associationRun = $this->createRun('association', DataminingWidgetFixtures::legacyV1());

        foreach ([AssociationSummaryWidget::class, FrequentItemsWidget::class] as $widget) {
            $this->widget($widget, ['runId' => $associationRun->id])
                ->assertOk()
                ->assertDontSee('Kopi');
        }
    }
}
