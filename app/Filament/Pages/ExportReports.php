<?php

namespace App\Filament\Pages;

use App\Exceptions\QueryTooLargeException;
use App\Exports\ReportType;
use App\Models\ReportExport;
use App\Services\ReportExportService;
use App\Support\LimitGuard;
use App\Support\QueryGuard;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use UnitEnum;

class ExportReports extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static ?string $navigationLabel = 'Ekspor Laporan';

    protected static ?string $title = 'Ekspor Laporan Excel';

    protected static ?string $slug = 'ekspor-laporan';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.export-reports';

    /**
     * @var array<string, array{start: string, end: string}>
     */
    public array $ranges = [];

    public function mount(): void
    {
        $start = now()->startOfMonth()->toDateString();
        $end = now()->toDateString();

        foreach (ReportType::cases() as $type) {
            $this->ranges[$type->value] = [
                'start' => $start,
                'end' => $end,
            ];
        }
    }

    public function download(string $report): mixed
    {
        $type = ReportType::tryFrom($report);

        if ($type === null) {
            abort(404);
        }

        $this->validate([
            "ranges.{$report}.start" => ['required', 'date'],
            "ranges.{$report}.end" => ['required', 'date', "after_or_equal:ranges.{$report}.start"],
        ], [
            "ranges.{$report}.start.required" => 'Tanggal mulai wajib diisi.',
            "ranges.{$report}.start.date" => 'Tanggal mulai tidak valid.',
            "ranges.{$report}.end.required" => 'Tanggal akhir wajib diisi.',
            "ranges.{$report}.end.date" => 'Tanggal akhir tidak valid.',
            "ranges.{$report}.end.after_or_equal" => 'Tanggal akhir harus sama atau setelah tanggal mulai.',
        ]);

        $startDate = Carbon::parse($this->ranges[$report]['start'])->startOfDay();
        $endDate = Carbon::parse($this->ranges[$report]['end'])->startOfDay();

        // Batas rentang dibaca dari config/limits.php agar profil deployment
        // bisa menurunkannya tanpa mengubah kode.
        try {
            QueryGuard::assertDateRange(
                $startDate->toDateString(),
                $endDate->toDateString(),
                (int) config('limits.report_max_days'),
            );
        } catch (QueryTooLargeException $e) {
            $this->addError("ranges.{$report}.end", $e->getMessage());

            return null;
        }

        // Export adalah pekerjaan berat: hanya jalankan langsung pada mode
        // NORMAL. CONSERVE/READ_ONLY/MAINTENANCE menunda export agar sumber
        // daya tidak habis.
        if (! LimitGuard::allowsHeavyAnalytics()) {
            Notification::make()
                ->title('Ekspor ditunda')
                ->body('Server sedang dalam mode '.LimitGuard::label().'. Ekspor besar hanya berjalan pada mode Normal; coba lagi setelah mode pulih.')
                ->warning()
                ->send();

            return null;
        }

        $user = Filament::auth()->user();

        if ($user === null) {
            abort(403);
        }

        app(ReportExportService::class)->request(
            $type,
            $startDate->toDateString(),
            $endDate->toDateString(),
            $user,
        );

        Notification::make()
            ->title('Laporan sedang diproses')
            ->body('File akan tersedia di riwayat ekspor dan dihapus otomatis setelah '.config('limits.export_retention_days').' hari.')
            ->success()
            ->send();

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $userId = Filament::auth()->id();

        $exports = $userId === null
            ? collect()
            : ReportExport::query()
                ->where('user_id', $userId)
                ->latest('id')
                ->limit(10)
                ->get();

        return [
            'exports' => $exports
                ->map(fn (ReportExport $export): array => [
                    'id' => $export->getKey(),
                    'report' => ReportType::tryFrom($export->report_type)?->label() ?? $export->report_type,
                    'range' => $export->date_from->toDateString().' s/d '.$export->date_to->toDateString(),
                    'status' => $export->status->label(),
                    'color' => $export->status->color(),
                    'rows' => $export->rows,
                    'error' => $export->error,
                    'downloadUrl' => $export->isDownloadable()
                        ? URL::temporarySignedRoute(
                            'filament.admin.exports.download',
                            now()->addMinutes(30),
                            ['reportExport' => $export->getKey()],
                        )
                        : null,
                ])
                ->all(),
        ];
    }
}
