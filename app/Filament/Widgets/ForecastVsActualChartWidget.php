<?php

namespace App\Filament\Widgets;

use App\Filament\Support\DataminingChartSpec;
use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Filament\Widgets\Concerns\RendersDataminingChart;
use Filament\Widgets\LineChartWidget;

class ForecastVsActualChartWidget extends LineChartWidget
{
    use PollsActiveDataminingRun;
    use RendersDataminingChart;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function getHeading(): string
    {
        $selected = $this->filter ?? array_key_first($this->panels());

        return $selected === null
            ? 'Prediksi vs Aktual'
            : 'Prediksi vs Aktual: '.$selected;
    }

    public function mount(): void
    {
        parent::mount();

        $this->filter ??= array_key_first($this->panels());
    }

    protected function getFilters(): ?array
    {
        $panels = $this->panels();

        if ($panels === []) {
            return null;
        }

        return array_combine(array_keys($panels), array_keys($panels));
    }

    public function updatedFilter(): void
    {
        $this->cachedData = null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function dataminingChart(): ?array
    {
        $panels = $this->panels();

        if ($panels === []) {
            return null;
        }

        $selected = $this->filter;

        if (! is_string($selected) || ! array_key_exists($selected, $panels)) {
            $selected = array_key_first($panels);
        }

        return $panels[$selected];
    }

    /**
     * Panel prediksi vs aktual (`forecast_test`) dan panel split default
     * `all_items_1..N`; setiap panel tetap chart spec terpisah <=20 series.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function panels(): array
    {
        $charts = DataminingChartSpec::charts($this->dataminingRun());

        $panels = [];

        $forecastTest = DataminingChartSpec::find($charts, DataminingChartSpec::FORECAST_TEST);

        if ($forecastTest !== null) {
            $panels[DataminingChartSpec::FORECAST_TEST] = $forecastTest;
        }

        foreach (DataminingChartSpec::panels($charts, DataminingChartSpec::ALL_ITEMS) as $name => $spec) {
            $panels[$name] = $spec;
        }

        return $panels;
    }

    protected function dataminingChartKey(): string
    {
        return DataminingChartSpec::FORECAST_TEST;
    }

    protected function dataminingDefaultChartType(): string
    {
        return 'line';
    }
}
