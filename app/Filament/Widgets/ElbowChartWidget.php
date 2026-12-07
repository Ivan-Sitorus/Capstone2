<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use Filament\Widgets\LineChartWidget;

class ElbowChartWidget extends LineChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 1;

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Elbow Method (Inertia per K)';
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::ELBOW;
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'line';
    }
}
