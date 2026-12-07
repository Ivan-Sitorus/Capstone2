<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\PollsActiveDataminingRun;
use App\Support\DataminingPayload;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Carbon;

class PredictionsPerDayWidget extends TableWidget
{
    use PollsActiveDataminingRun;

    protected int|string|array $columnSpan = 'full';

    public ?int $runId = null;

    protected function getTableHeading(): ?string
    {
        $run = DataminingPayload::run($this->runId);
        $days = DataminingPayload::summary($run)[DataminingPayload::HORIZON_KEY] ?? null;

        return is_int($days) && $days > 0
            ? "Prediksi {$days} Hari ke Depan"
            : 'Prediksi Harian';
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->records(function (): array {
                $run = DataminingPayload::run($this->runId);
                $rows = DataminingPayload::tables($run)['prediction_days'] ?? [];

                return collect($rows)
                    ->map(fn (array $row, int $i): array => ['__key' => $i] + $row)
                    ->all();
            })
            ->columns([
                TextColumn::make('nama')->label('Menu / Bahan Baku')->searchable(),
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->formatStateUsing(function (mixed $state): string {
                        if (blank($state) || $state === '-') {
                            return '-';
                        }

                        try {
                            return Carbon::parse($state)->translatedFormat('d M Y');
                        } catch (\Throwable) {
                            return (string) $state;
                        }
                    }),
                TextColumn::make('hari')->label('Hari'),
                TextColumn::make('prediksi')->label('Prediksi')->numeric(),
                TextColumn::make('batas_bawah')->label('Batas Bawah')->numeric(),
                TextColumn::make('batas_atas')->label('Batas Atas')->numeric(),
            ])
            ->paginated([5, 10, 25]);
    }
}
