<?php

namespace App\Filament\Resources\StockResource\Pages;

use App\Enums\AdjustmentType;
use App\Enums\BatchMode;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SourceType;
use App\Filament\Forms\Components\NumericInput;
use App\Filament\Resources\StockResource;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Services\StockReconciliationService;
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

    public bool $showDepleted = false;

    public function mount(Ingredient $record): void
    {
        $this->record = $record;
    }

    public function getTitle(): string|Htmlable
    {
        return "Batch Stok - {$this->record->name}";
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
                ->with('batchPayments')
                ->when(! $this->showDepleted, fn ($q) => $q->where('quantity', '>', 0)))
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
                Action::make('toggle_depleted')
                    ->label(fn () => $this->showDepleted ? 'Sembunyikan Batch Habis' : 'Tampilkan Batch Habis')
                    ->color(fn () => $this->showDepleted ? 'gray' : 'info')
                    ->action(fn () => $this->showDepleted = ! $this->showDepleted),
                CreateAction::make()
                    ->model(IngredientBatch::class)
                    ->form($this->batchFormFields(isCreate: true))
                    ->using(function (array $data): IngredientBatch {
                        $totalCost = (float) ($data['total_harga'] ?? 0);
                        $totalDibayar = (float) ($data['total_dibayar'] ?? 0);

                        $data['total_cost'] = $totalCost;
                        $data['initial_quantity'] = $data['quantity'];
                        unset($data['total_harga'], $data['sudah_lunas'], $data['total_dibayar']);

                        $batch = $this->record->batches()->create($data);

                        // Auto-record purchase stock movement
                        StockMovement::create([
                            'ingredient_id' => $batch->ingredient_id,
                            'ingredient_batch_id' => $batch->id,
                            'movement_type' => MovementType::Purchase->value,
                            'source_type' => SourceType::BatchAddition->value,
                            'quantity_before' => 0,
                            'quantity_change' => $batch->quantity,
                            'quantity_after' => $batch->quantity,
                            'reference' => $batch->batch_code,
                        ]);

                        // Record initial supplier payment if any: observer auto-sets payment_status
                        if ($totalDibayar > 0) {
                            $batch->batchPayments()->create([
                                'amount' => $totalDibayar,
                                'payment_date' => now(),
                                'payment_method' => PaymentMethod::Cash->value,
                            ]);
                        }

                        return $batch;
                    }),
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
                        ->before(function (EditAction $action, IngredientBatch $record) {
                            $data = $action->getData();

                            // Penjaga: total harga tidak boleh di bawah jumlah yang sudah dibayar
                            $newTotal = (float) str_replace(',', '.', $data['total_harga'] ?? $record->total_cost ?? 0);
                            $totalPaid = (float) $record->batchPayments()->sum('amount');
                            if ($totalPaid > $newTotal) {
                                Notification::make()
                                    ->danger()
                                    ->title('Total harga tidak boleh kurang dari total dibayar')
                                    ->body('Total sudah dibayar: '.Formatter::rupiah($totalPaid).'. Naikkan total harga atau hapus pembayaran di Riwayat Bayar.')
                                    ->send();
                                $action->cancel();

                                return;
                            }

                            $rawQty = $data['quantity'] ?? null;
                            if ($rawQty === null) {
                                return;
                            }
                            $newQty = (float) str_replace(',', '.', $rawQty);
                            $oldQty = (float) $record->quantity;
                            if (abs($oldQty - $newQty) < 0.001) {
                                return;
                            }

                            $diff = $newQty - $oldQty;
                            $unit = $record->ingredient?->unit?->value ?? '';
                            $batchCode = $record->batch_code ?? '#'.$record->id;
                            $adjType = $diff > 0 ? AdjustmentType::Increase->value : AdjustmentType::Decrease->value;
                            $note = "Batch {$batchCode}: qty {$oldQty} → {$newQty} {$unit}";

                            StockAdjustment::create([
                                'code' => StockReconciliationService::generateAdjustmentCode(),
                                'ingredient_id' => $record->ingredient_id,
                                'adjustment_type' => $adjType,
                                'quantity' => abs($diff),
                                'quantity_before' => $oldQty,
                                'quantity_after' => $newQty,
                                'reason' => $note,
                                'reported_by' => Auth::id(),
                                'adjusted_at' => now(),
                            ]);

                            Notification::make()
                                ->success()
                                ->title('Penyesuaian stok otomatis tercatat')
                                ->body($note)
                                ->send();
                        })
                        ->using(function (array $data, $livewire, IngredientBatch $record, $table): void {
                            $totalCost = (float) ($data['total_harga'] ?? 0);

                            $data['total_cost'] = $totalCost;
                            unset($data['total_harga'], $data['sudah_lunas'], $data['total_dibayar']);

                            $record->update($data);
                            $record->recalculatePaymentStatus();
                        }),
                    DeleteAction::make()
                        ->before(function (DeleteAction $action, IngredientBatch $record) {
                            $hasMovements = $record->stockMovements()->exists();
                            $hasPayments = $record->batchPayments()->exists();

                            if ($hasMovements || $hasPayments) {
                                $blockers = array_values(array_filter([
                                    $hasMovements ? 'riwayat pemakaian stok' : null,
                                    $hasPayments ? 'riwayat pembayaran supplier' : null,
                                ]));

                                Notification::make()
                                    ->danger()
                                    ->title('Batch tidak dapat dihapus')
                                    ->body('Batch ini sudah memiliki '.implode(' dan ', $blockers).'. Riwayat harus tetap tersimpan agar audit stok dan utang tetap utuh.')
                                    ->send();

                                $action->halt();

                                return;
                            }

                            if ((float) $record->quantity > 0) {
                                $unit = $record->ingredient?->unit?->value ?? '';
                                $batchCode = $record->batch_code ?? '#'.$record->id;
                                $note = "Hapus batch {$batchCode}: sisa {$record->quantity} {$unit}";

                                StockAdjustment::create([
                                    'code' => StockReconciliationService::generateAdjustmentCode(),
                                    'ingredient_id' => $record->ingredient_id,
                                    'adjustment_type' => AdjustmentType::Decrease->value,
                                    'quantity' => (float) $record->quantity,
                                    'quantity_before' => (float) $record->quantity,
                                    'quantity_after' => 0,
                                    'reason' => $note,
                                    'reported_by' => Auth::id(),
                                    'adjusted_at' => now(),
                                ]);
                            }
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
