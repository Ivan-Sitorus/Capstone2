<?php

namespace Tests\Feature\Admin\Datamining;

use App\Filament\Support\ChartPalette;
use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\AssociationChartWidget;
use App\Filament\Widgets\ClusteringBahanBakuChartWidget;
use App\Filament\Widgets\ClusteringChartWidget;
use App\Filament\Widgets\ElbowChartWidget;
use App\Filament\Widgets\FeatureImportanceChartWidget;
use App\Filament\Widgets\ForecastVsActualChartWidget;
use App\Filament\Widgets\PredictionBahanBakuChartWidget;
use App\Filament\Widgets\PredictionChartWidget;
use App\Filament\Widgets\SilhouetteChartWidget;
use App\Support\DataminingPayload;
use Filament\Support\RawJs;
use Filament\Widgets\BarChartWidget;
use Filament\Widgets\BubbleChartWidget;
use Filament\Widgets\DoughnutChartWidget;
use Filament\Widgets\LineChartWidget;
use Filament\Widgets\PieChartWidget;
use Filament\Widgets\PolarAreaChartWidget;
use Filament\Widgets\RadarChartWidget;
use Filament\Widgets\ScatterChartWidget;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;

class DataminingChartWidgetRenderTest extends DataminingWidgetTestCase
{
    public function test_chart_widgets_render_labels_datasets_and_types_from_canonical_charts(): void
    {
        $runs = [
            'association' => $this->createRun('association'),
            'clustering' => $this->createRun('clustering'),
            'clustering-bahan-baku' => $this->createRun('clustering-bahan-baku'),
            'prediction' => $this->createRun('prediction'),
            'prediction-bahan-baku' => $this->createRun('prediction-bahan-baku'),
        ];

        $cases = [
            AssociationChartWidget::class => [
                'run' => 'association',
                'type' => 'bar',
                'labels' => ['Kopi', 'Roti'],
                'dataset_labels' => ['Frekuensi'],
                'dataset_data' => [[10, 8]],
            ],
            ClusteringChartWidget::class => [
                'run' => 'clustering',
                'type' => 'bar',
                'labels' => ['Paling Laris', 'Laris'],
                'dataset_labels' => ['Jumlah menu'],
                'dataset_data' => [[1, 2]],
            ],
            ClusteringBahanBakuChartWidget::class => [
                'run' => 'clustering-bahan-baku',
                'type' => 'bar',
                'labels' => ['Pemakaian Tertinggi', 'Pemakaian Tinggi'],
                'dataset_labels' => ['Jumlah bahan'],
                'dataset_data' => [[1, 2]],
            ],
            ElbowChartWidget::class => [
                'run' => 'clustering',
                'type' => 'line',
                'labels' => ['1', '2', '3'],
                'dataset_labels' => ['Inertia'],
                'dataset_data' => [[12.5, 8.25, 5.5]],
            ],
            SilhouetteChartWidget::class => [
                'run' => 'clustering',
                'type' => 'line',
                'labels' => ['1', '2', '3'],
                'dataset_labels' => ['Silhouette Score'],
                'dataset_data' => [[0.31, 0.62, 0.48]],
            ],
            FeatureImportanceChartWidget::class => [
                'run' => 'prediction',
                'type' => 'bar',
                'labels' => ['Kopi', 'Roti'],
                'dataset_labels' => ['Weekday', 'Weekend'],
                'dataset_data' => [[2.0, 1.0], [4.0, 3.0]],
            ],
            PredictionChartWidget::class => [
                'run' => 'prediction',
                'type' => 'line',
                'labels' => ['2026-11-01', '2026-11-02'],
                'dataset_labels' => ['Kopi', 'Roti'],
                'dataset_data' => [[10, 12], [5, 6]],
            ],
            PredictionBahanBakuChartWidget::class => [
                'run' => 'prediction-bahan-baku',
                'type' => 'line',
                'labels' => ['2026-11-01', '2026-11-02'],
                'dataset_labels' => ['Susu', 'Gula'],
                'dataset_data' => [[60, 65], [30, 32]],
            ],
        ];

        foreach ($cases as $widgetClass => $expected) {
            $widget = new $widgetClass;
            $widget->runId = $runs[$expected['run']]->id;

            $data = $this->invoke($widget, 'getData');

            $this->assertSame($expected['labels'], $data['labels'], $widgetClass);
            $this->assertSame(
                $expected['dataset_labels'],
                array_column($data['datasets'], 'label'),
                $widgetClass,
            );

            foreach ($expected['dataset_data'] as $index => $values) {
                $this->assertSame(
                    array_map('floatval', $values),
                    array_map('floatval', $data['datasets'][$index]['data']),
                    $widgetClass.' dataset '.$index,
                );
            }

            $this->assertSame($expected['type'], $this->invoke($widget, 'getType'), $widgetClass);
        }
    }

    public function test_forecast_vs_actual_uses_forecast_test_chart_and_payload_options(): void
    {
        $run = $this->createRun('prediction');
        $widget = new ForecastVsActualChartWidget;
        $widget->runId = $run->id;

        $data = $this->invoke($widget, 'getData');

        $this->assertSame(['2026-10-01', '2026-10-02'], $data['labels']);
        $this->assertSame(['Kopi', 'Roti'], array_column($data['datasets'], 'label'));
        $this->assertSame([9.0, 11.0], array_map('floatval', $data['datasets'][0]['data']));
        $this->assertSame('line', $this->invoke($widget, 'getType'));

        $options = $this->invoke($widget, 'getOptions');

        $this->assertInstanceOf(RawJs::class, $options);
        $this->assertStringContainsString(ChartPalette::idNumberFormat(), (string) $options);
        $this->assertStringContainsString('"responsive":true', (string) $options);

        $this->widget(ForecastVsActualChartWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('forecast_test');
    }

    public function test_chart_widget_options_keep_rawjs_number_formatting(): void
    {
        $run = $this->createRun('prediction');
        $widget = new PredictionChartWidget;
        $widget->runId = $run->id;

        $options = $this->invoke($widget, 'getOptions');

        $this->assertInstanceOf(RawJs::class, $options);
        $this->assertStringContainsString(ChartPalette::idNumberFormat(), (string) $options);
        $this->assertStringContainsString('ctx.dataset.label', (string) $options);
        $this->assertStringContainsString('"animation":false', preg_replace('/\s+/', '', (string) $options));
    }

    public function test_chart_type_maps_to_filament_chart_widget_classes(): void
    {
        $mapping = [
            'line' => LineChartWidget::class,
            'bar' => BarChartWidget::class,
            'area' => LineChartWidget::class,
            'pie' => PieChartWidget::class,
            'doughnut' => DoughnutChartWidget::class,
            'radar' => RadarChartWidget::class,
            'polarArea' => PolarAreaChartWidget::class,
            'scatter' => ScatterChartWidget::class,
            'bubble' => BubbleChartWidget::class,
        ];

        foreach ($mapping as $type => $widgetClass) {
            $this->assertSame(
                $widgetClass,
                DataminingChartSpec::widgetClass(['type' => $type]),
                "Tipe {$type} harus memetakan ke {$widgetClass}.",
            );
        }

        $this->assertSame('line', DataminingChartSpec::type(null));
        $this->assertSame(LineChartWidget::class, DataminingChartSpec::widgetClass(null));
        $this->assertSame('line', DataminingChartSpec::renderType(['type' => 'area']));
        $this->assertSame('bar', DataminingChartSpec::renderType(['type' => 'bar']));
    }

    public function test_all_items_44_subplots_render_as_split_panels(): void
    {
        $run = $this->createRun('prediction-bahan-baku', DataminingWidgetFixtures::allItems44());
        $charts = DataminingPayload::charts($run);

        $this->assertArrayNotHasKey('all_items', $charts);
        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($charts));

        $panels = DataminingChartSpec::panels($charts, DataminingChartSpec::ALL_ITEMS);

        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($panels));
        $this->assertSame([20, 20, 4], array_map(
            static fn (array $panel): int => count($panel['datasets']),
            array_values($panels),
        ));

        $widget = new ForecastVsActualChartWidget;
        $widget->runId = $run->id;

        $filters = $this->invoke($widget, 'getFilters');

        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($filters));

        foreach ($panels as $panel => $spec) {
            $widget->filter = $panel;

            $data = $this->invoke($widget, 'getData');

            $this->assertCount(count($spec['datasets']), $data['datasets'], $panel);
            $this->assertLessThanOrEqual(DataminingPayload::MAX_SERIES_PER_CHART, count($data['datasets']), $panel);
        }

        $this->widget(ForecastVsActualChartWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('all_items_1')
            ->assertSee('all_items_2')
            ->assertSee('all_items_3');
    }

    public function test_chart_render_writes_no_files_and_embeds_no_image_data(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $runs = [
            $this->createRun('association'),
            $this->createRun('clustering'),
            $this->createRun('clustering-bahan-baku'),
            $this->createRun('prediction'),
            $this->createRun('prediction-bahan-baku'),
        ];

        foreach ($runs as $run) {
            $encoded = json_encode(DataminingPayload::charts($run), JSON_THROW_ON_ERROR);

            $this->assertStringNotContainsString('data:image', $encoded);
            $this->assertStringNotContainsString('.png', $encoded);
            $this->assertStringNotContainsString('.svg', $encoded);
            $this->assertStringNotContainsString('base64', $encoded);
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
