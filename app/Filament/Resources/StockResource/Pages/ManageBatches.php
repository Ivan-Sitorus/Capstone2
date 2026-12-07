<?php

namespace App\Filament\Resources\StockResource\Pages;

use App\Enums\BatchMode;
use App\Enums\PaymentStatus;
use App\Filament\Forms\Components\NumericInput;
use App\Filament\Resources\StockResource;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Services\Stock\BatchLifecycleService;
use App\Services\Stock\Exceptions\BatchConcurrentModificationException;
use App\Services\Stock\Exceptions\BatchDeleteBlockedException;
use App\Services\Stock\Exceptions\BatchUpdateBlockedException;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

class ManageBatches extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = StockResource::class;

    public Ingredient $record;

    public function mount(Ingredient $record): void
    {
        $this->record = $record;
    }

    public function getTitle(): string|Htmlable
    {
        return "Batch Stok: {$this->record->name}";
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $unit = $this->record->unit?->value ?? '';

        return $table
            ->query(fn () => IngredientBatch::where('ingredient_id', $this->record->id)
                ->with('batchPayments'))
            ->columns([
                TextColumn::make('batch_code')
                    ->label('Kode Batch')
                    ->copyable()
                    ->default('-'),
                TextColumn::make('received_at')
                    ->label('Waktu Diterima')
                    ->dateTime('d M Y, H:i:s')
                    ->sortable(),
                TextColumn::make('initial_quantity')
                    ->label('Jumlah')
                    ->state(fn (IngredientBatch $record) => $record->initial_quantity ?? $record->quantity)
                    ->formatStateUsing(fn ($state) => number_format((float) $state, (float) $state != (int) $state ? 2 : 0, ',', '.').' '.$unit)
                    ->sortable(),
                TextColumn::make('quantity')
                    ->label('Sisa')
                    ->formatStateUsing(fn ($state) => number_format((float) $state, (float) $state != (int) $state ? 2 : 0, ',', '.').' '.$unit)
                    ->sortable(),
                TextColumn::make('expiry_date')
                    ->label('Tanggal Kedaluwarsa')
                    ->date('d M Y')
                    ->sortable()
                    ->color(fn ($record) => $record->expiry_date && $record->expiry_date->isPast() ? 'danger' : null),
                TextColumn::make('total_cost')
                    ->label('Harga Total')
                    ->formatStateUsing(function ($state, IngredientBatch $record) use ($unit) {
                        $qty = (float) ($record->initial_quantity ?? $record->quantity ?? 0);
                        $fmtQty = number_format($qty, (float) $qty != (int) $qty ? 2 : 0, ',', '.');

                        return Formatter::rupiah((float) $state).' / '.$fmtQty.' '.$unit;
                    })
                    ->sortable(),
                TextColumn::make('supplier_name')
                    ->label('Supplier')
                    ->default('-')
                    ->searchable(),
                TextColumn::make('utang')
                    ->label('Sisa Utang')
                    ->state(function (IngredientBatch $record): float {
                        $totalCost = (float) ($record->total_cost ?? 0);
                        $paid = (float) $record->batchPayments->sum('amount');

                        return max(0, $totalCost - $paid);
                    })
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->color(fn ($state) => $state > 0 ? 'warning' : 'success'),
                TextColumn::make('payment_status')
                    ->label('Status Utang')
                    ->badge()
                    ->formatStateUsing(fn (?PaymentStatus $state): string => $state === PaymentStatus::Paid ? 'Lunas' : 'Belum Lunas')
                    ->color(fn (?PaymentStatus $state): string => $state === PaymentStatus::Paid ? 'success' : 'warning'),
                TextColumn::make('allow_expired_usage')
                    ->label('')
                    ->default('')
                    ->state(fn ($record) => $record->allow_expired_usage && $record->expiry_date && $record->expiry_date->isPast() ? '⚠️ Abaikan Kedaluwarsa' : '')
                    ->color('warning'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Buat Batch Stok')
                    ->model(IngredientBatch::class)
                    // Filament 5.12 changed Page::getDefaultActionAuthorizationResponse()
                    // to run Gate::inspect('create', <custom model>) when a create
                    // action targets a model other than the resource model. Stock
                    // batches are a child resource of Ingredient, so keep the
                    // pre-5.12 behaviour and authorize through the resource.
                    ->authorize(fn (): bool => StockResource::getCreateAuthorizationResponse()->allowed())
                    ->form($this->batchFormFields(isCreate: true))
                    ->using(fn (array $data): IngredientBatch => app(BatchLifecycleService::class)
                        ->createBatch($this->record, $data)),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('riwayat_bayar_batch')
                        ->label('Riwayat Bayar')
                        ->icon(Heroicon::OutlinedBanknotes)
                        ->color('info')
                        ->url(fn (IngredientBatch $record) => StockResource::getUrl('riwayat-bayar-batch', ['record' => $record])),
                    EditAction::make()
                        ->mutateRecordDataUsing(function (array $data, IngredientBatch $record): array {
                            $data['total_harga'] = (float) ($record->total_cost ?? 0);

                            return $data;
                        })
                        ->form($this->batchFormFields())
                        ->using(function (array $data, EditAction $action, IngredientBatch $record): void {
                            try {
                                $result = app(BatchLifecycleService::class)
                                    ->updateBatch($record, $data, Auth::id());
                            } catch (BatchUpdateBlockedException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title('Total harga tidak boleh kurang dari total dibayar')
                                    ->body('Total sudah dibayar: '.Formatter::rupiah($e->totalPaid).'. Naikkan total harga atau hapus pembayaran di Riwayat Bayar.')
                                    ->send();
                                $action->cancel();

                                return;
                            } catch (BatchConcurrentModificationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title('Batch sudah berubah')
                                    ->body($e->getMessage())
                                    ->send();
                                $action->cancel();

                                return;
                            }

                            if ($result->adjustment !== null) {
                                Notification::make()
                                    ->success()
                                    ->title('Penyesuaian stok otomatis tercatat')
                                    ->body($result->quantityNote)
                                    ->send();
                            }
                        }),
                    DeleteAction::make()
                        ->using(function (DeleteAction $action, IngredientBatch $record): bool {
                            try {
                                app(BatchLifecycleService::class)->deleteBatch($record, Auth::id());
                            } catch (BatchDeleteBlockedException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title('Batch tidak dapat dihapus')
                                    ->body('Batch ini sudah memiliki '.implode(' dan ', $e->blockers).'. Riwayat harus tetap tersimpan agar audit stok dan utang tetap utuh.')
                                    ->send();

                                $action->halt();
                            } catch (BatchConcurrentModificationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title('Batch sudah berubah')
                                    ->body($e->getMessage())
                                    ->send();

                                $action->halt();
                            }

                            return true;
                        }),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->toolbarActions([])
            ->defaultSort('expiry_date', 'asc');
    }

    private function batchFormFields(bool $isCreate = false): array
    {
        $fields = [
            NumericInput::quantity('quantity')
                ->label('Jumlah')
                ->required()
                ->minValue(0)
                ->maxValue(999999)
                ->step(fn () => in_array($this->record->unit?->value, ['gram', 'ml']) ? 1 : 0.001)
                ->suffix(fn () => ' '.($this->record->unit?->value ?? '')),
            DatePicker::make('expiry_date')
                ->label('Tanggal Kedaluwarsa')
                ->required(fn () => $this->record->batch_mode === BatchMode::Fefo)
                ->helperText(fn () => $this->record->batch_mode === BatchMode::Fefo
                    ? 'Wajib untuk mode FEFO'
                    : null),
            DateTimePicker::make('received_at')
                ->label('Waktu Diterima')
                ->required()
                ->default(now()),
            TextInput::make('supplier_name')
                ->label('Supplier')
                ->maxLength(255)
                ->placeholder('Nama supplier...'),
            NumericInput::money('total_harga')
                ->label('Total Harga')
                ->required()
                ->minValue(0)
                ->maxValue(999999999)
                ->live()
                ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                    if ($get('sudah_lunas')) {
                        $set('total_dibayar', $state ?? 0);
                    }
                })
                ->prefix('Rp'),
        ];

        if ($isCreate) {
            $fields[] = NumericInput::money('total_dibayar')
                ->label('Total Dibayar')
                ->minValue(0)
                ->default(0)
                ->prefix('Rp')
                ->disabled(fn (Get $get): bool => (bool) $get('sudah_lunas'))
                ->dehydrated()
                ->rules([
                    fn (Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get): void {
                        $totalHarga = (float) str_replace('.', '', (string) ($get('total_harga') ?? 0));
                        if ((float) $value > $totalHarga) {
                            $fail('Total dibayar tidak boleh melebihi total harga ('.Formatter::rupiah($totalHarga).').');
                        }
                    },
                ]);
            $fields[] = Toggle::make('sudah_lunas')
                ->label('Sudah Lunas')
                ->helperText('Centang jika utang langsung lunas: Total Dibayar otomatis terisi total harga')
                ->live()
                ->default(false)
                ->afterStateUpdated(function (Set $set, Get $get, bool $state): void {
                    if ($state) {
                        $set('total_dibayar', $get('total_harga') ?? 0);
                    } else {
                        $set('total_dibayar', 0);
                    }
                });
        }

        $fields[] = Toggle::make('allow_expired_usage')
            ->label('Bisa dipakai meskipun kedaluwarsa')
            ->helperText('Jika tidak diaktifkan, batch ini otomatis tidak bisa dipakai jika sudah kedaluwarsa')
            ->visible(fn () => $this->record->batch_mode === BatchMode::Fefo)
            ->default(false);

        return $fields;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Kembali')
                ->color('gray')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->url(static::$resource::getUrl('index')),
        ];
    }
}
