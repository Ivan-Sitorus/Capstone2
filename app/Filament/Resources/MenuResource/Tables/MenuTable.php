<?php

namespace App\Filament\Resources\MenuResource\Tables;

use App\Enums\MenuStatus;
use App\Filament\Tables\Components\ColumnInfoTooltip;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Services\Stock\MenuStockService;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class MenuTable
{
    public static function configure(Table $table): Table
    {
        $menuStock = app(MenuStockService::class);
        $lowStockServings = self::lowStockServings();

        // Availability is loaded once for the whole page. The first cell that
        // asks for servings resolves the current records, then every other row
        // (columns, disabled actions, tooltips) reads the same map.
        $availability = [];
        $loadedMenuIds = [];

        $servingsFor = function (Menu $record, $livewire = null) use ($menuStock, &$availability, &$loadedMenuIds): ?float {
            $id = (int) $record->getKey();

            if (! array_key_exists($id, $availability)) {
                if ($livewire !== null) {
                    $records = $livewire->getTableRecords();
                    $menus = ($records instanceof Paginator || $records instanceof CursorPaginator)
                        ? $records->getCollection()
                        : $records;
                    $menuIds = $menus->modelKeys();

                    if ($menuIds !== [] && $menuIds !== $loadedMenuIds) {
                        $availability = $menuStock->availableServingsForMenuRecords($menus);
                        $loadedMenuIds = $menuIds;
                    }
                }

                if (! array_key_exists($id, $availability)) {
                    $availability += $menuStock->availableServingsForMenuRecords([$id]);
                }
            }

            $servings = $availability[$id] ?? 0;

            return $servings === null ? null : (float) $servings;
        };

        // Filter counts are aggregate queries (one per dimension), not a query
        // per option, so the filter form stays O(1) regardless of table size.
        $statusCounts = Menu::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusOptions = collect(MenuStatus::cases())
            ->mapWithKeys(fn (MenuStatus $status): array => [
                $status->value => self::optionWithCount(
                    $status->label(),
                    (int) ($statusCounts[$status->value] ?? 0),
                ),
            ])
            ->all();

        $ingredientOptions = Ingredient::query()
            ->withCount('menus')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Ingredient $ingredient): array => [
                $ingredient->id => self::optionWithCount($ingredient->name, (int) $ingredient->menus_count),
            ])
            ->all();

        return $table
            ->searchPlaceholder('Cari Nama Menu')
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Menu')
                    ->searchable()
                    ->sortable()
                    ->limit(30),
                TextColumn::make('category.name')
                    ->label('Kategori Menu')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('price')
                    ->label('Harga')
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->sortable(),
                TextColumn::make('cost_price')
                    ->label('Biaya Modal')
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->sortable(),
                TextColumn::make('discounted_price')
                    ->label('Harga Diskon')
                    ->formatStateUsing(fn ($state) => $state ? Formatter::rupiah($state) : '-')
                    ->disabledClick()
                    ->sortable(),
                TextColumn::make('stock_status')
                    ->label(ColumnInfoTooltip::label('Ketersediaan', "Status jual dari sisa porsi stok.\nHabis: tidak bisa dipesan sampai stok bahan ditambah.\nStok menipis: sisa 1-{$lowStockServings} porsi.\nTersedia: stok aman atau menu tanpa resep."))
                    ->getStateUsing(fn (Menu $record, $livewire) => self::stockStatus($servingsFor($record, $livewire)))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Habis' => 'danger',
                        'Stok menipis' => 'warning',
                        default => 'success',
                    })
                    ->icon(fn (string $state) => match ($state) {
                        'Habis' => Heroicon::OutlinedExclamationTriangle,
                        'Stok menipis' => Heroicon::OutlinedExclamationCircle,
                        default => Heroicon::OutlinedCheckCircle,
                    }),
                TextColumn::make('available_servings')
                    ->label(ColumnInfoTooltip::label('Sisa Jual', "Sisa porsi yang bisa dibuat dari stok tersedia.\nMenu dengan bahan baku yang sama bisa saling mengurangi sisa jual."))
                    ->getStateUsing(fn (Menu $record, $livewire) => $servingsFor($record, $livewire))
                    ->disabledClick()
                    ->formatStateUsing(fn ($state) => $state === null ? '-' : number_format($state, 0, ',', '.'))
                    ->color(fn ($state) => match (true) {
                        $state === null || $state > $lowStockServings => 'success',
                        $state > 0 => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('status')
                    ->label(ColumnInfoTooltip::label('Status', "Aktif: Menu tampil di kasir dan pelanggan, bisa dipesan.\nNonaktif: Menu tidak tampil di kasir dan pelanggan, tidak bisa dipesan."))
                    ->badge()
                    ->formatStateUsing(fn (MenuStatus $state) => $state === MenuStatus::Active ? 'Aktif' : 'Nonaktif')
                    ->color(fn (MenuStatus $state) => $state === MenuStatus::Active ? 'success' : 'danger')
                    ->tooltip(fn (MenuStatus $state) => $state === MenuStatus::Active
                        ? 'Aktif: menu tampil di POS & aplikasi pelanggan'
                        : 'Nonaktif: menu disembunyikan, tidak bisa dipesan'),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->relationship(
                        'category',
                        'name',
                        modifyQueryUsing: fn (Builder $query) => $query->withCount('menus'),
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Category $record): string => self::optionWithCount($record->name, (int) $record->menus_count),
                    )
                    ->label('Kategori Menu')
                    ->placeholder('Semua'),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options($statusOptions),
                SelectFilter::make('ingredient')
                    ->label('Bahan Baku')
                    ->placeholder('Semua')
                    ->options($ingredientOptions)
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('menuIngredients', fn ($q) => $q->where('ingredient_id', $id)
                    )
                    )
                    ),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->modal()
                        ->before(function (EditAction $action, Menu $record, $livewire) use ($servingsFor) {
                            if (! $record->menuIngredients()->exists()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Belum ada bahan baku')
                                    ->body("Menu \"{$record->name}\" belum memiliki bahan baku. Tambahkan bahan baku terlebih dahulu agar stok dapat terdeduksi saat menu terjual.")
                                    ->send();
                            }

                            if ((float) $servingsFor($record, $livewire) === 0.0) {
                                Notification::make()
                                    ->warning()
                                    ->title('Stok menu habis')
                                    ->body("Menu \"{$record->name}\" tidak bisa dipesan sampai stok bahan ditambah.")
                                    ->send();
                            }
                        }),
                    Action::make('toggle_status')
                        ->label(fn (Menu $record) => $record->status === MenuStatus::Active ? 'Nonaktifkan' : 'Aktifkan')
                        ->icon(fn (Menu $record) => $record->status === MenuStatus::Active
                                ? Heroicon::OutlinedArchiveBox
                                : Heroicon::OutlinedCheckCircle)
                        ->color(fn (Menu $record) => $record->status === MenuStatus::Active ? 'warning' : 'success')
                        ->disabled(fn (Menu $record, $livewire) => $record->status === MenuStatus::Inactive
                            && (float) $servingsFor($record, $livewire) === 0.0)
                        ->tooltip(fn (Menu $record, $livewire) => $record->status === MenuStatus::Inactive
                            && (float) $servingsFor($record, $livewire) === 0.0
                                ? 'Stok habis. Tambah stok bahan sebelum mengaktifkan menu.'
                                : null)
                        ->requiresConfirmation()
                        ->modalHeading(fn (Menu $record) => $record->status === MenuStatus::Active ? 'Nonaktifkan Menu' : 'Aktifkan Menu')
                        ->modalDescription(fn (Menu $record) => $record->status === MenuStatus::Active
                                ? 'Menu akan dinonaktifkan dan tidak muncul di POS serta pelanggan. Data pesanan lama tetap aman.'
                                : 'Menu akan diaktifkan kembali dan muncul di POS serta pelanggan.')
                        ->action(function (Menu $record) {
                            $status = $record->status === MenuStatus::Active ? MenuStatus::Inactive : MenuStatus::Active;
                            $record->update(['status' => $status]);
                            Notification::make()
                                ->success()
                                ->title($status === MenuStatus::Active ? 'Menu diaktifkan' : 'Menu dinonaktifkan')
                                ->body("\"{$record->name}\" berhasil ".($status === MenuStatus::Active ? 'diaktifkan' : 'dinonaktifkan'))
                                ->send();
                        }),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ]);
    }

    private static function stockStatus(?float $servings): string
    {
        return match (true) {
            $servings === null => 'Tersedia',
            $servings <= 0 => 'Habis',
            $servings <= self::lowStockServings() => 'Stok menipis',
            default => 'Tersedia',
        };
    }

    private static function lowStockServings(): int
    {
        return max(0, (int) config('limits.menu_low_stock_servings', 10));
    }

    private static function optionWithCount(string $label, int $count): string
    {
        return "{$label} ({$count})";
    }
}
