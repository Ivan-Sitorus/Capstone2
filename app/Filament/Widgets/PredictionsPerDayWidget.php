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
        $payload = DataminingPayload::payload($this->runId);
        $days = (int) ($payload['horizon_days'] ?? 0);

        if ($days < 1) {
            $first = $payload['predictions'][0]['forecast'] ?? [];

            $days = is_array($first) ? count($first) : 0;
        }

        return $days > 0 ? "Prediksi {$days} Hari ke Depan" : 'Prediksi Harian';
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll(fn (): ?string => $this->dataminingPollingInterval())
            ->records(function (): array {
                $run = DataminingPayload::run($this->runId);
                $predictions = $run?->payload['predictions'] ?? [];

                $rows = [];
                $key = 0;

                foreach ($predictions as $prediction) {
                    $name = $prediction['nama_menu'] ?? $prediction['nama_bahan_baku'] ?? $prediction['bahan'] ?? '-';

                    foreach (($prediction['forecast'] ?? []) as $day) {
                        $rows[] = [
                            '__key' => $key++,
                            'nama' => $name,
                            'tanggal' => $day['tanggal'] ?? '-',
                            'hari' => $day['hari'] ?? ($day['day_type'] ?? '-'),
                            'prediksi' => $day['prediksi'] ?? 0,
                            'batas_bawah' => $day['batas_bawah'] ?? 0,
                            'batas_atas' => $day['batas_atas'] ?? 0,
                        ];
                    }
                }

                return $rows;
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
