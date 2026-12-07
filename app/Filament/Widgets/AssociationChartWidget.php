<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use Filament\Widgets\BarChartWidget;

class AssociationChartWidget extends BarChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        return 'Frekuensi Item Association';
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::ASSOCIATION_RULES;
    }

    protected function dataminingRunType(): ?string
    {
        return 'association';
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'bar';
    }
}
