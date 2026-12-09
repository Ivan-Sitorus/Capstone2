<?php

namespace App\Filament\Actions;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Services\DataMiningRunner;
use App\Support\DataminingSelection;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use RuntimeException;

/**
 * Membangun action "Buat ..." yang sama untuk semua halaman data mining.
 *
 * Menu/bahan baku dan horizon hanya ditampilkan untuk pipeline yang memang
 * memakainya (T16): prediction dan clustering menerima filter item, sedangkan
 * horizon hanya untuk pipeline Prophet.
 *
 * Side effects: action yang dijalankan membuat satu baris `datamining_runs`.
 */
final class DataminingRunAction
{
    public const SELECTION_MENU = 'menu';

    public const SELECTION_INGREDIENT = 'ingredient';

    public static function make(
        string $type,
        string $label,
        ?string $selection = null,
        bool $withHorizon = false,
    ): Action {
        $fields = [
            DatePicker::make('date_from')
                ->label('Dari Tanggal')
                ->required()
                ->displayFormat('d M Y')
                ->maxDate(now()),
            DatePicker::make('date_to')
                ->label('Sampai Tanggal')
                ->required()
                ->displayFormat('d M Y')
                ->after('date_from')
                ->maxDate(now()),
        ];

        if ($selection !== null) {
            $fields[] = self::selectionField($selection);
        }

        if ($withHorizon) {
            $fields[] = Select::make('horizon_days')
                ->label('Horizon Prediksi')
                ->options(self::horizonOptions())
                ->default(DataminingSelection::DEFAULT_HORIZON_DAYS)
                ->required()
                ->native(false)
                ->rules(['in:1,2,3,4,5,6,7'])
                ->validationMessages([
                    'in' => 'Horizon harus antara 1 dan 7 hari.',
                ])
                ->helperText(
                    '1-7 hari ke depan. Angka adalah perkiraan dari pola historis, bukan jaminan penjualan.',
                );
        }

        return Action::make('jalankan')
            ->label($label)
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->modalHeading($label)
            ->modalDescription(
                'Pipeline dijalankan saat ini juga. Biasanya selesai dalam 2–4 detik; '
                .'jangan tutup halaman sampai hasil muncul.',
            )
            ->modalContentFooter(fn (): HtmlString => new HtmlString(
                '<div wire:loading.delay class="mt-3 flex items-center gap-2 rounded-lg '
                .'bg-primary-50 px-3 py-2 text-sm font-medium text-primary-700 '
                .'dark:bg-primary-500/10 dark:text-primary-300">'
                .\Filament\Support\generate_loading_indicator_html()->toHtml()
                .'<span>Data mining sedang berjalan… hasil biasanya muncul dalam 2–4 detik.</span>'
                .'</div>',
            ))
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label('Jalankan')
                ->extraAttributes([
                    'wire:loading.attr' => 'disabled',
                    'wire:loading.class' => 'opacity-70',
                ]))
            ->form($fields)
            ->action(function (array $data) use ($type, $selection, $withHorizon): void {
                try {
                    $choice = DataminingSelection::fromInput(
                        $selection === self::SELECTION_MENU ? ($data['menu_ids'] ?? null) : null,
                        $selection === self::SELECTION_INGREDIENT ? ($data['ingredient_ids'] ?? null) : null,
                        $withHorizon ? ($data['horizon_days'] ?? null) : null,
                    );

                    $run = app(DataMiningRunner::class)->dispatch(
                        $type,
                        $data['date_from'],
                        $data['date_to'],
                        $choice,
                    );

                    if ($run->status === DataminingRunStatus::Failed->value) {
                        Notification::make()
                            ->title('Data mining gagal')
                            ->body($run->error ?: 'Pipeline data mining gagal tanpa pesan error.')
                            ->danger()
                            ->send();

                        throw new Halt;
                    }
                } catch (QueryTooLargeException|InvalidArgumentException $e) {
                    // Batas rentang/mode/flag/pilihan ditolak sebelum run
                    // diproses; tampilkan pesan dan jangan kirim notifikasi sukses.
                    Notification::make()
                        ->title('Data mining tidak dapat dijalankan')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    throw new Halt;
                } catch (RuntimeException $e) {
                    // Jaring pengaman: kegagalan runtime apa pun (termasuk
                    // service tidak terjangkau) tampil sebagai notifikasi,
                    // bukan halaman 500.
                    Notification::make()
                        ->title('Data mining gagal')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    throw new Halt;
                }
            })
            ->successNotificationTitle('Data mining selesai — hasil sudah diperbarui.');
    }

    private static function selectionField(string $selection): Select
    {
        $isMenu = $selection === self::SELECTION_MENU;

        return Select::make($isMenu ? 'menu_ids' : 'ingredient_ids')
            ->label($isMenu ? 'Menu (opsional)' : 'Bahan Baku (opsional)')
            ->multiple()
            ->options(fn (): array => $isMenu
                ? Menu::query()->orderBy('name')->pluck('name', 'id')->all()
                : Ingredient::query()->orderBy('name')->pluck('name', 'id')->all())
            ->searchable()
            ->preload()
            ->native(false)
            ->maxItems(DataminingSelection::MAX_ITEMS)
            ->maxItemsMessage(
                'Maksimal '.DataminingSelection::MAX_ITEMS.' item dapat dipilih sekaligus.',
            )
            ->validationMessages([
                'max' => 'Maksimal '.DataminingSelection::MAX_ITEMS.' item dapat dipilih sekaligus.',
            ])
            ->helperText(
                'Kosongkan untuk memakai semua '.($isMenu ? 'menu' : 'bahan baku')
                .'; maksimal '.DataminingSelection::MAX_ITEMS.' item.',
            );
    }

    /**
     * @return array<int, string>
     */
    private static function horizonOptions(): array
    {
        $options = [];

        for ($days = DataminingSelection::MIN_HORIZON_DAYS; $days <= DataminingSelection::MAX_HORIZON_DAYS; $days++) {
            $options[$days] = $days.' hari';
        }

        return $options;
    }
}
