<?php

namespace App\Filament\Resources\ReceivableResource\Tables;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ReceivableResource;
use App\Models\Order;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReceivableTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where(function (Builder $q) {
                    $q->where('payment_method', PaymentMethod::PayLater->value)
                        ->orWhere('status', OrderStatus::Unpaid->value);
                })
                ->with('cashier', 'orderPayments')
            )
            ->searchPlaceholder('Cari ID pesanan')
            ->columns([
                TextColumn::make('order_code')
                    ->label('ID Pesanan')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('customer_name')
                    ->label('Pelanggan')
                    ->default('-')
                    ->searchable(),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->sortable(),
                TextColumn::make('paid_amount')
                    ->label('Dibayar')
                    ->getStateUsing(function (Order $record) {
                        return (float) $record->orderPayments->sum('amount');
                    })
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state)),
                TextColumn::make('remaining_amount')
                    ->label('Sisa')
                    ->getStateUsing(function (Order $record) {
                        return (float) $record->total_amount - (float) $record->orderPayments->sum('amount');
                    })
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'success'),
                TextColumn::make('status')
                    ->label('Status')
                    ->color(fn (OrderStatus $state): string => OrderResource::getStatusColor($state->value))
                    ->formatStateUsing(fn (OrderStatus $state): string => OrderResource::getStatusLabel($state->value)),
                TextColumn::make('cashier.name')
                    ->label('Kasir')
                    ->default('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        OrderStatus::Unpaid->value => 'Belum Lunas',
                        OrderStatus::Completed->value => 'Lunas',
                    ]),
                Filter::make('created_at')
                    ->label('Tanggal Pesanan')
                    ->form([
                        DatePicker::make('created_from')->label('Dari'),
                        DatePicker::make('created_until')->label('Sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['created_from'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['created_until'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date))
                    ),
                Filter::make('payment_date')
                    ->label('Tanggal Pembayaran')
                    ->form([
                        DatePicker::make('payment_from')->label('Dari'),
                        DatePicker::make('payment_to')->label('Sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        ($data['payment_from'] ?? null) || ($data['payment_to'] ?? null),
                        fn (Builder $query): Builder => $query->whereHas(
                            'orderPayments',
                            fn (Builder $payments): Builder => $payments
                                ->whereNull('voided_at')
                                ->when($data['payment_from'] ?? null, fn (Builder $payments, $date): Builder => $payments->whereDate('payment_date', '>=', $date))
                                ->when($data['payment_to'] ?? null, fn (Builder $payments, $date): Builder => $payments->whereDate('payment_date', '<=', $date))
                        )
                    )),
            ])
            ->recordUrl(fn (Order $record): string => ReceivableResource::getUrl('riwayat-bayar', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    Action::make('detail')
                        ->label('Detail')
                        ->icon(Heroicon::OutlinedEye)
                        ->infolist(OrderResource::getInfolistComponents())
                        ->modalAutofocus(false)
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Tutup'),
                    Action::make('riwayat_bayar')
                        ->label('Riwayat Bayar')
                        ->icon(Heroicon::OutlinedBanknotes)
                        ->url(fn (Order $record) => ReceivableResource::getUrl('riwayat-bayar', ['record' => $record])),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
