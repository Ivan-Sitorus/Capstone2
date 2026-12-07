<?php

namespace Tests\Feature\Admin\Datamining;

use App\Filament\Widgets\ClusteringBahanBakuSummaryWidget;
use App\Filament\Widgets\ClusteringSummaryWidget;
use App\Filament\Widgets\DataminingBusinessNarrativeWidget;
use App\Filament\Widgets\DataminingBusinessSummaryWidget;
use App\Filament\Widgets\DataminingPreprocessingLogsWidget;
use App\Filament\Widgets\DataminingRunStatsWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DataminingSummaryWidgetRenderTest extends DataminingWidgetTestCase
{
    public function test_run_stats_skip_null_summary_keys_instead_of_rendering_zero(): void
    {
        $run = $this->createRun('association');
        $widget = new DataminingRunStatsWidget;
        $widget->runId = $run->id;

        /** @var array<int, Stat> $stats */
        $stats = $this->invoke($widget, 'getStats');
        $labels = array_map(static fn (Stat $stat): string => (string) $stat->getLabel(), $stats);

        $this->assertSame(
            ['Jumlah Menu', 'Jumlah Bahan Baku', 'Jumlah Rules', 'Jumlah Transaksi'],
            $labels,
        );
        $this->assertNotContains('K Optimal', $labels);
        $this->assertNotContains('Silhouette Score', $labels);
        $this->assertNotContains('Horizon Prediksi', $labels);

        foreach ($stats as $stat) {
            $this->assertNotSame('0', (string) $stat->getValue());
            $this->assertNotSame('', (string) $stat->getValue());
        }

        $this->widget(DataminingRunStatsWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Jumlah Menu')
            ->assertDontSee('K Optimal')
            ->assertDontSee('Silhouette Score');
    }

    public function test_run_stats_render_prediction_horizon_from_summary(): void
    {
        $run = $this->createRun('prediction');
        $widget = new DataminingRunStatsWidget;
        $widget->runId = $run->id;

        /** @var array<int, Stat> $stats */
        $stats = $this->invoke($widget, 'getStats');
        $values = [];

        foreach ($stats as $stat) {
            $values[(string) $stat->getLabel()] = $stat->getValue();
        }

        $this->assertArrayHasKey('Horizon Prediksi', $values);
        $this->assertSame('7 hari', $values['Horizon Prediksi']);
        $this->assertArrayNotHasKey('K Optimal', $values);
        $this->assertArrayNotHasKey('Silhouette Score', $values);
    }

    public function test_preprocessing_logs_render_from_tables(): void
    {
        $run = $this->createRun('prediction');

        $this->widget(DataminingPreprocessingLogsWidget::class, ['runId' => $run->id])
            ->assertOk()
            ->assertSee('Tahapan Preprocessing')
            ->assertSee('Training')
            ->assertSee('2 menu dilatih');
    }

    public function test_clustering_summary_widgets_render_from_tables(): void
    {
        $menuRun = $this->createRun('clustering');
        $ingredientRun = $this->createRun('clustering-bahan-baku');

        $this->widget(ClusteringSummaryWidget::class, ['runId' => $menuRun->id])
            ->assertOk()
            ->assertSee('Hasil Clustering Menu')
            ->assertSee('Kopi')
            ->assertSee('Total Keuntungan');

        $this->widget(ClusteringBahanBakuSummaryWidget::class, ['runId' => $ingredientRun->id])
            ->assertOk()
            ->assertSee('Hasil Clustering Bahan Baku')
            ->assertSee('Susu')
            ->assertSee('Total Penggunaan');
    }

    public function test_business_summary_and_narrative_render_for_each_run_type(): void
    {
        $cases = [
            'association' => ['Jumlah Transaksi', 'Kombinasi Menu yang Sering Dibeli'],
            'clustering' => ['Jumlah Menu', 'Pengelompokan Menu'],
            'clustering-bahan-baku' => ['Jumlah Bahan', 'Pengelompokan Bahan Baku'],
            'prediction' => ['Menu Diprediksi', 'Prakiraan Penjualan Menu'],
            'prediction-bahan-baku' => ['Bahan Diprediksi', 'Prakiraan Pemakaian Bahan Baku'],
        ];

        foreach ($cases as $type => [$metric, $title]) {
            $run = $this->createRun($type);

            $this->widget(DataminingBusinessSummaryWidget::class, ['runId' => $run->id])
                ->assertOk()
                ->assertSee($metric);

            $this->widget(DataminingBusinessNarrativeWidget::class, ['runId' => $run->id])
                ->assertOk()
                ->assertSee($title)
                ->assertSee('Apa artinya?');
        }
    }
}
