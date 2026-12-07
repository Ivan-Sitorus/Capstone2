<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use App\Support\DataminingPayload;
use Filament\Widgets\BarChartWidget;

class PredictionBahanBakuChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        $horizon = DataminingPayload::summary($this->dataminingRun())[DataminingPayload::HORIZON_KEY] ?? null;

        return is_int($horizon)
            ? "Total Prediksi Penggunaan Bahan Baku ({$horizon} hari ke depan)"
            : 'Total Prediksi Penggunaan Bahan Baku';
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::FORECAST_INGREDIENTS;
    }

    protected function dataminingRunType(): ?string
    {
        return 'prediction-bahan-baku';
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'bar';
    }
}
