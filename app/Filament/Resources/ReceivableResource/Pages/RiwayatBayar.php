<?php

namespace App\Filament\Resources\ReceivableResource\Pages;

use App\Enums\PaymentMethod;
use App\Filament\Forms\Components\NumericInput;
use App\Filament\Resources\ReceivableResource;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\ReceivableService;
use App\Support\Formatter;
use App\Support\LimitGuard;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class RiwayatBayar extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = ReceivableResource::class;

    protected static ?string $breadcrumb = 'Riwayat Bayar';

    public Order $order;

    public function mount(Order $record): void
    {
        $this->order = $record;
    }

    public function getTitle(): string
    {
        return "Riwayat Bayar: {$this->order->order_code}";
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ringkasan Pembayaran')
                ->schema([
                    TextEntry::make('total')
                        ->label('Total Pesanan')
                        ->state(fn (): string => Formatter::rupiah((float) $this->order->total_amount)),
                    TextEntry::make('dibayar')
                        ->label('Total Dibayar')
                        ->state(fn (): string => Formatter::rupiah((float) $this->order->paid_amount))
                        ->color('success'),
                    TextEntry::make('sisa')
                        ->label('Sisa')
                        ->state(fn (): string => Formatter::rupiah((float) $this->order->remaining_amount))
                        ->color(fn (): string => $this->order->remaining_amount > 0 ? 'danger' : 'success'),
                    TextEntry::make('status')
                        ->label('Status')
                        ->state(fn (): string => $this->order->is_paid ? 'Lunas' : 'Belum Lunas')
                        ->badge()
                        ->color(fn (): string => $this->order->is_paid ? 'success' : 'warning'),
                ])->columns(4),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(OrderPayment::where('order_id', $this->order->id)->with('cashier'))
            ->columns([
                TextColumn::make('payment_date')
                    ->label('Waktu')
                    ->dateTime('d M Y, H:i:s')
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Jumlah')
                    ->formatStateUsing(fn ($state) => Formatter::rupiah($state))
                    ->sortable(),
                TextColumn::make('payment_method')
                    ->label('Metode')
                    ->badge()
                    ->formatStateUsing(fn (?PaymentMethod $state): string => $state?->label() ?? '-'),
                TextColumn::make('cashier.name')
                    ->label('Kasir')
                    ->default('-'),
                TextColumn::make('note')
                    ->label('Catatan')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('voided_at')
                    ->label('Dibatalkan')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('-')
                    ->color('danger'),
            ])
            ->defaultSort('payment_date', 'desc')
            ->recordActions([
                Action::make('void_payment')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan Pembayaran')
                    ->modalDescription('Baris pembayaran tidak dihapus; status pembatalan disimpan agar jejak audit tetap ada.')
                    ->visible(fn (OrderPayment $record): bool => $record->voided_at === null && LimitGuard::allowsWrites())
                    ->form([
                        TextInput::make('reason')
                            ->label('Alasan')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(function (OrderPayment $record, array $data): void {
                        if (! LimitGuard::allowsWrites()) {
                            Notification::make()
                                ->danger()
                                ->title('Mode baca-saja')
                                ->body('Sistem sedang dalam mode '.LimitGuard::label().'. Pembatalan pembayaran ditunda sementara.')
                                ->send();

                            return;
                        }

                        try {
                            app(ReceivableService::class)->voidPayment($record, auth()->user(), $data['reason']);
                            $this->order->refresh();

                            Notification::make()
                                ->success()
                                ->title('Pembayaran dibatalkan')
                                ->send();
                        } catch (AuthorizationException $e) {
                            Notification::make()
                                ->danger()
                                ->title('Tidak berhak')
                                ->body($e->getMessage())
                                ->send();
                        }
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('catat_pembayaran')
                ->label('Catat Pembayaran')
                ->visible(fn (): bool => LimitGuard::allowsWrites())
                ->modalHeading('Catat Pembayaran Baru')
                ->form([
                    NumericInput::money('amount')
                        ->label('Jumlah')
                        ->required()
                        ->minValue(1)
                        ->prefix('Rp'),
                    Select::make('payment_method')
                        ->label('Metode')
                        ->options([
                            PaymentMethod::Cash->value => 'Tunai',
                            'transfer' => 'Transfer',
                            PaymentMethod::Qris->value => 'QRIS',
                        ])
                        ->native(false)
                        ->default(PaymentMethod::Cash->value)
                        ->required(),
                    DateTimePicker::make('payment_date')
                        ->label('Tanggal')
                        ->required()
                        ->default(now()),
                    TextInput::make('note')
                        ->label('Catatan')
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    if (! LimitGuard::allowsWrites()) {
                        Notification::make()
                            ->danger()
                            ->title('Mode baca-saja')
                            ->body('Sistem sedang dalam mode '.LimitGuard::label().'. Pembayaran tidak dapat dicatat.')
                            ->send();

                        return;
                    }

                    try {
                        app(ReceivableService::class)->recordPayment($this->order, $data, auth()->user());
                        $this->order->refresh();

                        Notification::make()
                            ->success()
                            ->title('Pembayaran tercatat')
                            ->send();
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->danger()
                            ->title('Pembayaran tidak valid')
                            ->body(collect($e->errors())->flatten()->first())
                            ->send();
                    }
                }),
        ];
    }
}
