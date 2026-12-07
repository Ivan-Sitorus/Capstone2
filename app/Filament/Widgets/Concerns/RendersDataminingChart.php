<?php

namespace App\Filament\Widgets\Concerns;

use App\Filament\Support\ChartPalette;
use App\Filament\Support\DataminingChartSpec;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Filament\Support\RawJs;

/**
 * Renderer chart data mining dari chart spec kanonis v2.
 *
 * Callback RawJs (format angka id-ID dan tooltip) tetap dibangun di renderer
 * widget; options payload disisipkan sebagai objek JSON, bukan JavaScript.
 */
trait RendersDataminingChart
{
    abstract protected function dataminingChartKey(): string;

    protected function dataminingDefaultChartType(): string
    {
        return 'line';
    }

    protected function dataminingRunType(): ?string
    {
        return null;
    }

    protected function dataminingRun(): ?DataminingRun
    {
        $run = DataminingPayload::run($this->runId);

        if ($run !== null) {
            return $run;
        }

        $type = $this->dataminingRunType();

        return $type === null ? null : DataminingRun::latestCompleted($type);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function dataminingChart(): ?array
    {
        return DataminingChartSpec::forRun($this->dataminingRun(), $this->dataminingChartKey());
    }

    /**
     * @return array{datasets: list<array<string, mixed>>, labels: list<string|int|float>}
     */
    protected function getData(): array
    {
        return DataminingChartSpec::data($this->dataminingChart());
    }

    protected function getType(): string
    {
        return DataminingChartSpec::renderType(
            $this->dataminingChart(),
            $this->dataminingDefaultChartType(),
        );
    }

    protected function getOptions(): array|RawJs|null
    {
        $nf = ChartPalette::idNumberFormat();
        $options = DataminingChartSpec::optionsJson($this->dataminingChart());

        return RawJs::make(<<<JS
            {
                interaction: { mode: 'index', intersect: false },
                hover: { mode: 'index', intersect: false },
                scales: {
                    y: {
                        ticks: {
                            callback: (value) => {$nf}.format(value),
                        },
                    },
                },
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ctx.dataset.label + ': ' + {$nf}.format(ctx.parsed.y ?? ctx.parsed),
                        },
                    },
                },
                ...{$options},
            }
        JS);
    }
}
