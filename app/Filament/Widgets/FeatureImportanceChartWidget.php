<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use Filament\Widgets\BarChartWidget;

class FeatureImportanceChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Rata-rata Weekday vs Weekend';
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::FEATURE_IMPORTANCE;
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'bar';
    }
}
