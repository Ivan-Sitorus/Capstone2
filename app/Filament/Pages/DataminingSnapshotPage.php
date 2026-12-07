<?php

namespace App\Filament\Pages;

use App\Enums\DataminingRunStatus;
use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use App\Support\Formatter;
use BackedEnum;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Snapshot data mining read-only untuk perangkat Android (P4-12).
 *
 * Halaman ini hanya membaca payload v2 yang sudah diisi lewat CLI snapshot
 * (`offline:export`/`offline:import` dijalankan di luar aplikasi Android) dan
 * menampilkan `summary` + `tables` yang dibatasi. Tidak ada chart spec, gambar
 * chart, aksi run, queue, export, import, atau penulisan file.
 */
class DataminingSnapshotPage extends Page
{
    protected static bool $isDiscovered = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Analitik';

    protected static ?string $navigationLabel = 'Snapshot Data Mining';

    protected static ?string $title = 'Snapshot Data Mining';

    protected static ?string $slug = 'snapshot-data-mining';

    protected static ?int $navigationSort = 90;

    public const MAX_TABLES = 8;

    public const MAX_ROWS_PER_TABLE = 20;

    public const MAX_TOTAL_ROWS = 60;

    public const MAX_COLUMNS_PER_TABLE = 8;

    public const MAX_CELL_LENGTH = 160;

    /**
     * Label tipe run untuk header snapshot.
     *
     * @var array<string, string>
     */
    private const TYPE_LABELS = [
        'association' => 'Asosiasi Menu',
        'clustering' => 'Klasterisasi Menu',
        'clustering-bahan-baku' => 'Klasterisasi Bahan Baku',
        'prediction' => 'Prediksi Menu',
        'prediction-bahan-baku' => 'Prediksi Bahan Baku',
    ];

    /**
     * Enam key summary kanonis v2 + horizon, dengan label tampilan.
     *
     * @var array<string, string>
     */
    private const SUMMARY_FIELDS = [
        'total_menu' => 'Total Menu',
        'total_ingredients' => 'Total Bahan Baku',
        'best_k' => 'K Optimal',
        'silhouette_score' => 'Silhouette Score',
        'total_rules' => 'Total Aturan',
        'total_transactions' => 'Total Transaksi',
        'horizon_days' => 'Horizon Prediksi',
    ];

    /**
     * Snapshot yang dipilih lewat query string `?run=`; null berarti terbaru.
     */
    public ?int $runId = null;

    public bool $isSelectedSnapshot = false;

    public function mount(): void
    {
        $requested = $this->findRequestedRun(request()->query('run'));

        $this->isSelectedSnapshot = $requested !== null;
        $this->runId = ($requested ?? $this->latestCompletedRun())?->getKey();
    }

    public function content(Schema $schema): Schema
    {
        $run = $this->resolvedRun();

        return $schema->components([
            Section::make('Snapshot Data Mining')
                ->description('Tampilan hanya-baca untuk snapshot data mining yang disediakan lewat CLI di luar aplikasi Android.')
                ->schema($this->snapshotComponents($run)),
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    private function snapshotComponents(?DataminingRun $run): array
    {
        if (! $run instanceof DataminingRun) {
            return [
                EmptyState::make('Belum ada snapshot data mining')
                    ->description('Snapshot disediakan lewat CLI snapshot di luar aplikasi Android. Halaman ini tidak menjalankan analisis dan tidak menulis file.')
                    ->icon(Heroicon::OutlinedCircleStack),
                Text::make('Versi skema: belum tersedia · Tanggal snapshot: belum tersedia'),
            ];
        }

        $summary = DataminingPayload::summary($run);
        $isSupported = $summary !== [];

        $components = [
            Grid::make(['default' => 1, 'md' => 2, 'lg' => 4])->schema([
                TextEntry::make('snapshot_type')
                    ->label('Tipe Snapshot')
                    ->state(fn (): string => self::TYPE_LABELS[$run->type] ?? Str::headline($run->type)),
                TextEntry::make('snapshot_schema')
                    ->label('Versi Skema')
                    ->state(fn (): string => $isSupported ? 'v'.DataminingPayload::SCHEMA_VERSION : 'Tidak didukung'),
                TextEntry::make('snapshot_date')
                    ->label('Tanggal Snapshot')
                    ->state(fn (): string => $run->created_at?->translatedFormat('d M Y H:i') ?? 'Tidak tersedia'),
                TextEntry::make('snapshot_source')
                    ->label('Sumber')
                    ->state(fn (): string => $this->isSelectedSnapshot ? 'Snapshot dipilih' : 'Snapshot terbaru'),
            ]),
        ];

        if (! $isSupported) {
            $components[] = Section::make('Payload Tidak Didukung')
                ->description('Payload snapshot ini bukan kontrak v2 (summary/tables kanonis).')
                ->schema([
                    Text::make('Halaman ini tidak menampilkan payload lama, key legacy, gambar chart, atau fallback apa pun. Sediakan ulang snapshot dengan kontrak v2 untuk melihat ringkasan dan tabel.'),
                ]);

            return $components;
        }

        $components[] = Section::make('Ringkasan')
            ->description('Enam metrik summary kanonis v2. Nilai yang tidak berlaku ditampilkan apa adanya, bukan 0.')
            ->schema([
                Grid::make(['default' => 1, 'sm' => 2, 'lg' => 3])->schema(
                    $this->summaryComponents($summary),
                ),
            ]);

        $components[] = Section::make('Tabel Snapshot')
            ->description('Pratinjau tabel dibatasi agar tetap ringan di perangkat Android.')
            ->schema($this->tableComponents(DataminingPayload::tables($run)));

        return $components;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<int, TextEntry>
     */
    private function summaryComponents(array $summary): array
    {
        $components = [];

        foreach (self::SUMMARY_FIELDS as $key => $label) {
            $components[] = TextEntry::make('summary_'.$key)
                ->label($label)
                ->state(fn (): string => $this->summaryValue($key, $summary));
        }

        return $components;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function summaryValue(string $key, array $summary): string
    {
        $value = $summary[$key] ?? null;

        if ($value === null) {
            return 'Tidak berlaku';
        }

        return match ($key) {
            'silhouette_score' => number_format((float) $value, 4, ',', '.'),
            'horizon_days' => Formatter::number((int) $value).' hari',
            default => Formatter::number((int) $value),
        };
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     * @return array<int, mixed>
     */
    private function tableComponents(array $tables): array
    {
        if ($tables === []) {
            return [
                Text::make('Snapshot ini tidak memiliki tabel data.'),
            ];
        }

        $components = [];
        $tableNames = array_keys($tables);
        $shownTables = 0;
        $shownRows = 0;
        $hitRowLimit = false;

        foreach (array_slice($tableNames, 0, self::MAX_TABLES) as $tableName) {
            $rows = array_values(array_filter($tables[$tableName] ?? [], 'is_array'));
            $totalRows = count($rows);
            $totalColumns = $this->columnNames($rows);

            $components[] = Text::make($this->tableLabel($tableName))
                ->weight('medium');

            if ($totalRows === 0) {
                $components[] = Text::make('Tabel ini tidak memiliki baris.');
                $shownTables++;

                continue;
            }

            $remainingRows = self::MAX_TOTAL_ROWS - $shownRows;

            if ($remainingRows <= 0) {
                $hitRowLimit = true;

                break;
            }

            $visibleRows = array_slice($rows, 0, min(self::MAX_ROWS_PER_TABLE, $remainingRows));
            $visibleColumns = array_slice($totalColumns, 0, self::MAX_COLUMNS_PER_TABLE);

            $components[] = RepeatableEntry::make('table_'.$tableName)
                ->hiddenLabel()
                ->state($this->normalizedRows($visibleRows, $visibleColumns))
                ->table(array_map(
                    fn (string $column): TableColumn => TableColumn::make($this->columnLabel($column)),
                    $visibleColumns,
                ))
                ->schema(array_map(
                    fn (int $index): TextEntry => TextEntry::make('kolom_'.$index)
                        ->hiddenLabel(),
                    array_keys($visibleColumns),
                ))
                ->placeholder('Tabel ini tidak memiliki baris.');

            if (count($visibleRows) < $totalRows) {
                $components[] = Text::make(
                    'Menampilkan '.Formatter::number(count($visibleRows)).' dari '
                    .Formatter::number($totalRows).' baris; '
                    .Formatter::number($totalRows - count($visibleRows)).' baris lainnya tidak ditampilkan.',
                );
            }

            if (count($visibleColumns) < count($totalColumns)) {
                $components[] = Text::make(
                    'Menampilkan '.Formatter::number(count($visibleColumns)).' dari '
                    .Formatter::number(count($totalColumns)).' kolom; '
                    .Formatter::number(count($totalColumns) - count($visibleColumns)).' kolom lainnya tidak ditampilkan.',
                );
            }

            $shownRows += count($visibleRows);
            $shownTables++;
        }

        if (count($tableNames) > $shownTables) {
            $components[] = Text::make(
                'Menampilkan '.Formatter::number($shownTables).' dari '
                .Formatter::number(count($tableNames)).' tabel; '
                .Formatter::number(count($tableNames) - $shownTables).' tabel lainnya tidak ditampilkan.',
            );
        }

        if ($hitRowLimit) {
            $components[] = Text::make('Batas total '.Formatter::number(self::MAX_TOTAL_ROWS).' baris pratinjau tercapai.');
        }

        return $components;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @return array<int, array<string, string>>
     */
    private function normalizedRows(array $rows, array $columns): array
    {
        return array_map(
            function (array $row) use ($columns): array {
                $normalized = [];

                foreach ($columns as $index => $column) {
                    $normalized['kolom_'.$index] = $this->cellValue($row[$column] ?? null);
                }

                return $normalized;
            },
            $rows,
        );
    }

    private function cellValue(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'Ya' : 'Tidak';
        }

        if (is_int($value)) {
            return Formatter::number($value);
        }

        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 4, ',', '.'), '0'), ',');
        }

        return Str::limit((string) $value, self::MAX_CELL_LENGTH, '…');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function columnNames(array $rows): array
    {
        $columns = [];

        foreach ($rows as $row) {
            foreach (array_keys($row) as $column) {
                if (! is_string($column) || $column === '' || in_array($column, $columns, true)) {
                    continue;
                }

                $columns[] = $column;
            }
        }

        return $columns;
    }

    private function tableLabel(string $name): string
    {
        return Str::headline(str_replace('_', ' ', $name));
    }

    private function columnLabel(string $column): string
    {
        return str_replace('_', ' ', $column);
    }

    private function resolvedRun(): ?DataminingRun
    {
        if ($this->runId !== null) {
            $run = DataminingPayload::run($this->runId);

            if ($run instanceof DataminingRun && $run->status === DataminingRunStatus::Completed->value) {
                return $run;
            }
        }

        return $this->latestCompletedRun();
    }

    private function findRequestedRun(mixed $requested): ?DataminingRun
    {
        if (! is_string($requested) || $requested === '') {
            return null;
        }

        $query = $this->completedRunsQuery();

        if (ctype_digit($requested)) {
            return $query->whereKey((int) $requested)->first();
        }

        return $query->where('public_id', $requested)->first();
    }

    private function latestCompletedRun(): ?DataminingRun
    {
        return $this->completedRunsQuery()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Builder<DataminingRun>
     */
    private function completedRunsQuery(): Builder
    {
        return DataminingRun::query()
            ->where('status', DataminingRunStatus::Completed->value);
    }
}
