<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use App\Support\DataminingSummary;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Widgets\StatsOverviewWidget;

/**
 * Ringkasan bisnis data-mining memakai komponen schema Filament agar tidak
 * perlu Blade widget sendiri. StatsOverviewWidget dipakai sebagai host karena
 * menyediakan view widget generik yang merender `$this->content`.
 */
class DataminingBusinessNarrativeWidget extends StatsOverviewWidget
{
    use PollsActiveDataminingRun;

    protected int|array|null $columns = 1;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    public function content(Schema $schema): Schema
    {
        $summary = DataminingSummary::for(DataminingPayload::run($this->runId));

        return $schema->components([
            Section::make($summary['title'])
                ->schema($this->narrativeComponents($summary)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<int, mixed>
     */
    private function narrativeComponents(array $summary): array
    {
        $components = [
            TextEntry::make('narrative_headline')
                ->hiddenLabel()
                ->state($summary['headline'])
                ->weight(FontWeight::SemiBold)
                ->size(TextSize::Medium),
        ];

        if (! empty($summary['meaning'])) {
            $components[] = Section::make('Apa artinya?')
                ->compact()
                ->schema([
                    TextEntry::make('narrative_meaning')
                        ->hiddenLabel()
                        ->state($summary['meaning'])
                        ->bulleted(),
                ]);
        }

        if (! empty($summary['confidence']['level'])) {
            $components[] = Section::make('Tingkat keyakinan: '.$summary['confidence']['level'])
                ->compact()
                ->schema([
                    TextEntry::make('narrative_confidence')
                        ->hiddenLabel()
                        ->state($summary['confidence']['note']),
                ]);
        }

        if (! empty($summary['caveats'])) {
            $components[] = Section::make('Perlu diingat')
                ->compact()
                ->schema([
                    TextEntry::make('narrative_caveats')
                        ->hiddenLabel()
                        ->state($summary['caveats'])
                        ->bulleted(),
                ]);
        }

        foreach (array_values($summary['details'] ?? []) as $index => $detail) {
            if (empty($detail['rows'])) {
                continue;
            }

            $rows = [];

            foreach ($detail['rows'] as $row) {
                $rows[$row['label']] = $row['value'];
            }

            $components[] = Section::make($detail['title'])
                ->compact()
                ->schema([
                    KeyValueEntry::make('narrative_detail_'.$index)
                        ->hiddenLabel()
                        ->state($rows),
                ]);
        }

        return $components;
    }
}
