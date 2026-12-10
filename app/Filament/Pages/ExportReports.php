<?php

namespace App\Filament\Pages;

use App\Enums\ReportExportStatus;
use App\Exports\ReportType;
use App\Services\ReportExportHistory;
use App\Services\ReportExportService;
use App\Support\BusinessTime;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\ReportRangeValidator;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use UnitEnum;

class ExportReports extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static ?string $navigationLabel = 'Ekspor Laporan';

    protected static ?string $title = 'Ekspor Laporan Excel';

    protected static ?string $slug = 'ekspor-laporan';

    protected static ?int $navigationSort = 10;

    /**
     * @var array<string, array{start: ?string, end: ?string}>
     */
    public array $ranges = [];

    /**
     * @var array<string, string>
     */
    private const REPORT_DESCRIPTIONS = [
        'sales' => 'Daftar pesanan beserta pelanggan, kasir, tipe pesanan, pembayaran, subtotal, diskon, dan total.',
        'profit' => 'Rekap harian pendapatan, HPP, dan laba kotor berdasarkan harga modal yang tersimpan pada item pesanan.',
        'ingredient_stock' => 'Snapshot stok bahan baku saat ini, ambang stok rendah, jumlah batch, tanggal kedaluwarsa terdekat, dan supplier.',
        'ingredient_usage' => 'Pemakaian bahan baku per tanggal, bahan, menu, jumlah, tipe pergerakan, dan referensi.',
    ];

    public function mount(): void
    {
        $today = BusinessTime::toDisplay(BusinessTime::now());
        $start = $today->startOfMonth()->toDateString();
        $end = $today->toDateString();

        $this->ranges = [];

        foreach (ReportType::cases() as $type) {
            $this->ranges[$type->value] = [
                'start' => $start,
                'end' => $end,
            ];
        }
    }

    /**
     * Halaman ekspor tidak boleh dirender saat kill switch deployment mati;
     * ini juga menyembunyikannya dari navigasi panel.
     */
    public static function canAccess(): bool
    {
        return Feature::enabled('exports');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            $this->historySection(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('ranges')
            ->components([
                Grid::make(['default' => 1, 'lg' => 2])
                    ->schema(array_map(
                        fn (ReportType $type): Section => $this->reportSection($type),
                        ReportType::cases(),
                    )),
            ]);
    }

    public function download(string $report): ?RedirectResponse
    {
        // Lapisan kedua selain canAccess(): pemanggilan Livewire langsung
        // (mis. setelah halaman sudah terbuka) tetap harus ditolak.
        if (! Feature::enabled('exports')) {
            Notification::make()
                ->title('Ekspor dinonaktifkan')
                ->body('Fitur ekspor dimatikan pada deployment ini.')
                ->danger()
                ->duration(6000)
                ->send();

            return null;
        }

        $type = ReportType::tryFrom($report);

        if ($type === null) {
            abort(404);
        }

        if (! $this->validateReportRange($type)) {
            return null;
        }

        $range = $this->ranges[$type->value];
        $startDate = Carbon::parse((string) $range['start'])->startOfDay();
        $endDate = Carbon::parse((string) $range['end'])->startOfDay();

        // Export adalah pekerjaan berat: hanya jalankan langsung pada mode
        // NORMAL. CONSERVE/READ_ONLY/MAINTENANCE menunda export agar sumber
        // daya tidak habis.
        if (! LimitGuard::allowsHeavyAnalytics()) {
            Notification::make()
                ->title('Ekspor ditunda')
                ->body('Server sedang dalam mode '.LimitGuard::label().'. Ekspor besar hanya berjalan pada mode Normal; coba lagi setelah mode pulih.')
                ->warning()
                ->duration(6000)
                ->send();

            return null;
        }

        $user = Filament::auth()->user();

        if ($user === null) {
            abort(403);
        }

        $service = app(ReportExportService::class);
        $export = $service->request(
            $type,
            $startDate->toDateString(),
            $endDate->toDateString(),
            $user,
        );

        Notification::make()
            ->title('Unduhan dimulai')
            ->body('Ekspor dialirkan langsung ke browser. Riwayat tetap disimpan dan dibersihkan otomatis setelah '.config('limits.export_retention_days').' hari.')
            ->success()
            ->duration(6000)
            ->send();

        // Livewire menangani RedirectResponse sebagai navigasi penuh; respons
        // route unduhan adalah streamed attachment sehingga browser mengunduh
        // berkas tanpa memuat ulang halaman panel.
        return redirect()->to($service->signedUrl($export));
    }

    private function reportSection(ReportType $type): Section
    {
        $key = $type->value;

        return Section::make($type->label())
            ->description(self::REPORT_DESCRIPTIONS[$key] ?? '')
            ->schema([
                DatePicker::make("{$key}.start")
                    ->label('Dari')
                    ->required()
                    ->live()
                    ->displayFormat('d M Y')
                    ->maxDate(fn (Get $get): CarbonInterface => $this->dateOrNow($get("{$key}.end")))
                    ->afterStateUpdated(fn (): bool => $this->refreshRangeValidation($type)),
                DatePicker::make("{$key}.end")
                    ->label('Sampai')
                    ->required()
                    ->live()
                    ->displayFormat('d M Y')
                    ->minDate(fn (Get $get): ?Carbon => $this->parseDate($get("{$key}.start")))
                    ->maxDate(BusinessTime::toDisplay(BusinessTime::now()))
                    ->afterStateUpdated(fn (): bool => $this->refreshRangeValidation($type)),
            ])
            ->columns(2)
            ->footerActions([
                Action::make("export_{$key}")
                    ->label('Download Excel')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->action(fn () => $this->download($key)),
            ]);
    }

    private function historySection(): Section
    {
        return Section::make('Riwayat Ekspor')
            ->description('Ekspor dialirkan langsung saat diunduh; riwayat disimpan dan dibersihkan otomatis setelah '.config('limits.export_retention_days').' hari.')
            ->schema([
                RepeatableEntry::make('export_history')
                    ->hiddenLabel()
                    ->state(fn (): array => app(ReportExportHistory::class)->forUser(Filament::auth()->id()))
                    ->placeholder('Belum ada ekspor.')
                    ->table([
                        TableColumn::make('Laporan'),
                        TableColumn::make('Rentang'),
                        TableColumn::make('Status'),
                        TableColumn::make('Progres'),
                        TableColumn::make('Unduh'),
                    ])
                    ->schema([
                        TextEntry::make('report')
                            ->label('Laporan')
                            ->weight('medium'),
                        TextEntry::make('range')
                            ->label('Rentang'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => ReportExportStatus::from($state)->label())
                            ->color(fn (string $state): string => ReportExportStatus::from($state)->color()),
                        TextEntry::make('progress')
                            ->label('Progres')
                            ->color(fn (string $state): string => str_starts_with($state, 'Gagal') ? 'danger' : 'gray'),
                        TextEntry::make('download')
                            ->label('Unduh')
                            ->formatStateUsing(fn (): string => 'Unduh')
                            ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)
                            ->visible(fn (?string $state): bool => filled($state))
                            ->color('primary')
                            ->weight('medium'),
                    ]),
            ])
            ->poll('5s');
    }

    /**
     * Validasi hanya rentang laporan yang dipilih agar kartu lain tidak ikut
     * menampilkan error. Dipanggil ulang saat tanggal diubah supaya error
     * inline langsung hilang setelah rentang diperbaiki.
     */
    private function refreshRangeValidation(ReportType $type): bool
    {
        $startKey = "ranges.{$type->value}.start";
        $endKey = "ranges.{$type->value}.end";

        if (! $this->getErrorBag()->has($startKey) && ! $this->getErrorBag()->has($endKey)) {
            return false;
        }

        return $this->validateReportRange($type);
    }

    private function validateReportRange(ReportType $type): bool
    {
        $key = $type->value;
        $startKey = "ranges.{$key}.start";
        $endKey = "ranges.{$key}.end";
        $range = $this->ranges[$key] ?? [];

        $this->resetValidation([$startKey, $endKey]);

        $errors = app(ReportRangeValidator::class)->errors(
            $range['start'] ?? null,
            $range['end'] ?? null,
            (int) config('limits.report_max_days'),
        );

        foreach ($errors as $field => $message) {
            $this->addError($field === 'start' ? $startKey : $endKey, $message);
        }

        return $errors === [];
    }

    private function parseDate(mixed $value): ?Carbon
    {
        return ReportRangeValidator::parse($value);
    }

    private function dateOrNow(mixed $value): CarbonInterface
    {
        return $this->parseDate($value) ?? BusinessTime::toDisplay(BusinessTime::now());
    }
}
