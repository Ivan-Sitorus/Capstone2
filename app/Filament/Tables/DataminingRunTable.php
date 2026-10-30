<?php

namespace App\Filament\Tables;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use App\Services\DataMiningRunner;
use App\Support\DataminingParameters;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Throwable;

class DataminingRunTable
{
    public static function configure(
        Table $table,
        string $resource,
        string $countLabel,
        string $countKey,
    ): Table {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu Run')
                    ->dateTime('d M Y, H:i:s')
                    ->sortable(),
                TextColumn::make('rentang')
                    ->label('Rentang Data')
                    ->state(fn (DataminingRun $record): string => self::range($record)),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state): string => DataminingRunStatus::tryFrom($state)?->color() ?? 'gray')
                    ->formatStateUsing(fn (?string $state): string => DataminingRunStatus::tryFrom($state)?->label() ?? (string) $state),
                TextColumn::make('jumlah')
                    ->label($countLabel)
                    ->state(fn (DataminingRun $record): string => Formatter::number(count($record->payload[$countKey] ?? []))),
                TextColumn::make('pilihan')
                    ->label('Item Dipilih')
                    ->state(fn (DataminingRun $record): string => DataminingParameters::selectionLabel($record->parameters ?? [])),
                ...self::horizonColumn($resource),
                TextColumn::make('duration')
                    ->label('Durasi')
                    ->state(fn (DataminingRun $record): string => self::duration($record)),
                TextColumn::make('error')
                    ->label('Error')
                    ->state(fn (DataminingRun $record): string => $record->error ?? '-')
                    ->limit(40)
                    ->tooltip(fn (DataminingRun $record): ?string => $record->error)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('detail')
                    ->label('Detail')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (DataminingRun $record): string => $resource::getUrl('view', ['record' => $record])),
                DeleteAction::make()->label('Hapus'),
            ])
            ->poll(function () use ($table): ?string {
                $query = $table->getQuery();

                if (! $query) {
                    return null;
                }

                $hasRunning = (clone $query)
                    ->where('status', DataminingRunStatus::Running->value)
                    ->exists();

                return $hasRunning ? '5s' : null;
            })
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Kolom horizon hanya relevan untuk pipeline Prophet; pipeline clustering
     * dan asosiasi tidak memakai horizon sehingga kolomnya tidak ditampilkan.
     *
     * @param  class-string  $resource
     * @return list<TextColumn>
     */
    private static function horizonColumn(string $resource): array
    {
        if (! in_array($resource::TYPE, DataMiningRunner::PROPHET_TYPES, true)) {
            return [];
        }

        return [
            TextColumn::make('horizon')
                ->label('Horizon')
                ->state(fn (DataminingRun $record): string => DataminingParameters::horizonLabel($record->parameters ?? [])),
        ];
    }

    private static function range(DataminingRun $record): string
    {
        $from = self::formatDate($record->parameters['date_from'] ?? null);
        $to = self::formatDate($record->parameters['date_to'] ?? null);

        if (! $from && ! $to) {
            return '-';
        }

        return ($from ?? '-').' s/d '.($to ?? '-');
    }

    private static function formatDate(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (Throwable) {
            return (string) $value;
        }

        return $date->translatedFormat('d M Y');
    }

    private static function duration(DataminingRun $record): string
    {
        if ($record->status === DataminingRunStatus::Running->value || ! $record->updated_at) {
            return '-';
        }

        $seconds = $record->created_at->diffInSeconds($record->updated_at);

        if ($seconds < 0 || $seconds > 21600) {
            return '-';
        }

        return (int) $seconds.' detik';
    }
}
