<?php

namespace Tests\Feature\Admin\Datamining;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\AssociationChartWidget;
use App\Filament\Widgets\AssociationSummaryWidget;
use App\Filament\Widgets\ClusteringBahanBakuChartWidget;
use App\Filament\Widgets\ClusteringBahanBakuSummaryWidget;
use App\Filament\Widgets\ClusteringChartWidget;
use App\Filament\Widgets\ClusteringSummaryWidget;
use App\Filament\Widgets\DataminingBusinessNarrativeWidget;
use App\Filament\Widgets\DataminingBusinessSummaryWidget;
use App\Filament\Widgets\DataminingPreprocessingLogsWidget;
use App\Filament\Widgets\DataminingRunStatsWidget;
use App\Filament\Widgets\ElbowChartWidget;
use App\Filament\Widgets\FeatureImportanceChartWidget;
use App\Filament\Widgets\ForecastVsActualChartWidget;
use App\Filament\Widgets\FrequentItemsWidget;
use App\Filament\Widgets\KategorisasiMenuWidget;
use App\Filament\Widgets\PredictionBacktestWidget;
use App\Filament\Widgets\PredictionBahanBakuChartWidget;
use App\Filament\Widgets\PredictionBahanBakuSummaryWidget;
use App\Filament\Widgets\PredictionChartWidget;
use App\Filament\Widgets\PredictionsPerDayWidget;
use App\Filament\Widgets\PredictionSummaryWidget;
use App\Filament\Widgets\SilhouetteChartWidget;
use Filament\Widgets\Widget;
use ReflectionClass;

class DataminingWidgetRenderTest extends DataminingWidgetTestCase
{
    /**
     * Inventory exact 22 widget mining (plan Appendix H).
     *
     * @var list<class-string>
     */
    public const MINING_WIDGETS = [
        AssociationChartWidget::class,
        ClusteringBahanBakuChartWidget::class,
        ClusteringChartWidget::class,
        ElbowChartWidget::class,
        FeatureImportanceChartWidget::class,
        ForecastVsActualChartWidget::class,
        PredictionBahanBakuChartWidget::class,
        PredictionChartWidget::class,
        SilhouetteChartWidget::class,
        AssociationSummaryWidget::class,
        KategorisasiMenuWidget::class,
        FrequentItemsWidget::class,
        PredictionSummaryWidget::class,
        PredictionBahanBakuSummaryWidget::class,
        PredictionsPerDayWidget::class,
        PredictionBacktestWidget::class,
        ClusteringBahanBakuSummaryWidget::class,
        ClusteringSummaryWidget::class,
        DataminingBusinessNarrativeWidget::class,
        DataminingBusinessSummaryWidget::class,
        DataminingPreprocessingLogsWidget::class,
        DataminingRunStatsWidget::class,
    ];

    public function test_inventory_contains_exactly_22_mining_widgets(): void
    {
        $this->assertCount(22, self::MINING_WIDGETS);
        $this->assertSame(self::MINING_WIDGETS, array_values(array_unique(self::MINING_WIDGETS)));

        foreach (self::MINING_WIDGETS as $widget) {
            $this->assertTrue(class_exists($widget), "Widget {$widget} tidak ditemukan.");
            $this->assertTrue(is_subclass_of($widget, Widget::class), "{$widget} bukan widget Filament.");
            $this->assertTrue(property_exists($widget, 'runId'), "{$widget} harus punya properti runId.");
        }
    }

    public function test_all_22_widgets_render_from_canonical_v2_payload(): void
    {
        $runs = [];

        foreach (['association', 'clustering', 'clustering-bahan-baku', 'prediction', 'prediction-bahan-baku'] as $type) {
            $runs[$type] = $this->createRun($type);
        }

        $widgets = [
            AssociationChartWidget::class => ['association', null],
            ClusteringBahanBakuChartWidget::class => ['clustering-bahan-baku', null],
            ClusteringChartWidget::class => ['clustering', null],
            ElbowChartWidget::class => ['clustering', null],
            FeatureImportanceChartWidget::class => ['prediction', null],
            ForecastVsActualChartWidget::class => ['prediction', null],
            PredictionBahanBakuChartWidget::class => ['prediction-bahan-baku', null],
            PredictionChartWidget::class => ['prediction', null],
            SilhouetteChartWidget::class => ['clustering', null],
            AssociationSummaryWidget::class => ['association', 'Kopi'],
            KategorisasiMenuWidget::class => ['clustering', 'Paling Laris'],
            FrequentItemsWidget::class => ['association', 'Kopi'],
            PredictionSummaryWidget::class => ['prediction', 'Kopi'],
            PredictionBahanBakuSummaryWidget::class => ['prediction-bahan-baku', 'Susu'],
            PredictionsPerDayWidget::class => ['prediction', 'Kopi'],
            PredictionBacktestWidget::class => ['prediction', 'Backtest 7 Hari'],
            ClusteringBahanBakuSummaryWidget::class => ['clustering-bahan-baku', 'Susu'],
            ClusteringSummaryWidget::class => ['clustering', 'Kopi'],
            DataminingBusinessNarrativeWidget::class => ['prediction', 'Apa artinya?'],
            DataminingBusinessSummaryWidget::class => ['prediction', 'Menu Diprediksi'],
            DataminingPreprocessingLogsWidget::class => ['prediction', 'Training'],
            DataminingRunStatsWidget::class => ['prediction', 'Jumlah Menu'],
        ];

        $this->assertCount(22, $widgets);

        foreach ($widgets as $widget => [$runType, $expected]) {
            $component = $this->widget($widget, ['runId' => $runs[$runType]->id])
                ->assertOk();

            if ($expected !== null) {
                $component->assertSee($expected);
            }
        }
    }

    public function test_widgets_read_helpers_only_and_never_raw_payload_or_chart_files(): void
    {
        $files = [
            (new ReflectionClass(DataminingChartSpec::class))->getFileName(),
            dirname((new ReflectionClass(self::MINING_WIDGETS[0]))->getFileName()).DIRECTORY_SEPARATOR.'Concerns'.DIRECTORY_SEPARATOR.'RendersDataminingChart.php',
        ];

        foreach (self::MINING_WIDGETS as $widget) {
            $files[] = (new ReflectionClass($widget))->getFileName();
        }

        $forbidden = [
            '->payload',
            'Storage::',
            'File::',
            'file_put_contents',
            'fopen(',
            'imagepng',
            'imagejpeg',
            'base64_encode',
            'data:image',
            '.png',
            '.svg',
        ];

        foreach (array_unique($files) as $file) {
            $source = (string) file_get_contents($file);

            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString(
                    $needle,
                    $source,
                    basename($file)." tidak boleh memuat {$needle}.",
                );
            }
        }
    }
}
