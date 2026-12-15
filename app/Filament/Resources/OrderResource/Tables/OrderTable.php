<?php

namespace App\Filament\Resources\OrderResource\Tables;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrderTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('order_code')
                    ->label('Kode Pesanan')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('customer_name')
                    ->label('Nama Pelanggan')
                    ->searchable()
                    ->default('-'),
                TextColumn::make('cashier.name')
                    ->label('Kasir')
                    ->searchable()
                    ->default('-'),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->sortable(),
                TextColumn::make('payment_method')
                    ->label('Metode Bayar')
                    ->formatStateUsing(fn (?PaymentMethod $state): string => $state?->label() ?? '-'),
                TextColumn::make('status')
                    ->label('Status')
                    ->color(fn (OrderStatus $state): string => OrderResource::getStatusColor($state->value))
                    ->formatStateUsing(fn (OrderStatus $state): string => OrderResource::getStatusLabel($state->value)),
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y, H:i:s')
                    ->sortable(),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['items.menu', 'cashier'])
                ->where('status', '!=', OrderStatus::Draft->value))
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        OrderStatus::Draft->value => OrderStatus::Draft->label(),
                        OrderStatus::Submitted->value => OrderStatus::Submitted->label(),
                        OrderStatus::Pending->value => OrderStatus::Pending->label(),
                        OrderStatus::Processing->value => OrderStatus::Processing->label(),
                        OrderStatus::Completed->value => OrderStatus::Completed->label(),
                    ]),
                SelectFilter::make('payment_method')
                    ->label('Metode Bayar')
                    ->options([
                        PaymentMethod::Cash->value => 'Tunai',
                        PaymentMethod::Qris->value => 'QRIS',
                        PaymentMethod::PayLater->value => 'Bayar Nanti',
                    ]),
                Filter::make('created_range')
                    ->label('Rentang Tanggal')
                    ->form([
                        DatePicker::make('created_from')->label('Dari'),
                        DatePicker::make('created_until')->label('Sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['created_from'], fn (Builder $q, $date): Builder => $q->whereDate('created_at', '>=', $date))
                        ->when($data['created_until'], fn (Builder $q, $date): Builder => $q->whereDate('created_at', '<=', $date))
                    ),
                Filter::make('today')
                    ->label('Hari Ini')
                    ->query(fn (Builder $query): Builder => $query->whereDate('created_at', today()))
                    ->toggle(),
                Filter::make('this_week')
                    ->label('Minggu Ini')
                    ->query(fn (Builder $query): Builder => $query->whereBetween('created_at', [
                        now()->startOfWeek(),
                        now()->endOfWeek(),
                    ]))
                    ->toggle(),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Detail')
                    ->icon(Heroicon::OutlinedEye)
                    ->record(fn (Order $record): Order => $record->loadMissing('items.menu'))
                    ->infolist(static::getInfolistComponents())
                    ->modalAutofocus(false)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
            ])
            ->toolbarActions([])
            ->defaultSort('created_at', 'desc');
    }

    private static function getInfolistComponents(): array
    {
        return OrderResource::getInfolistComponents();
    }
}
