<?php

namespace App\Filament\Resources\ReceivableResource\Pages;

use App\Enums\MenuStatus;
use App\Enums\UserRole;
use App\Filament\Forms\Components\NumericInput;
use App\Filament\Resources\ReceivableResource;
use App\Models\Menu;
use App\Models\User;
use App\Services\ReceivableService;
use App\Support\Formatter;
use App\Support\LimitGuard;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;

class ListReceivables extends ListRecords
{
    protected static string $resource = ReceivableResource::class;

    public function getTitle(): string
    {
        return 'Piutang';
    }

    public function getBreadcrumb(): ?string
    {
        return 'Piutang';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Buat Piutang')
                ->visible(fn (): bool => LimitGuard::allowsWrites())
                ->modalHeading('Buat Piutang Baru')
                ->form([
                    Select::make('cashier_id')
                        ->label('Kasir')
                        ->options(fn () => User::whereIn('role', [UserRole::Cashier->value, UserRole::Admin->value])->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => auth()->id())
                        ->searchable()
                        ->native(false)
                        ->required(),
                    TextInput::make('customer_name')
                        ->label('Nama Pelanggan')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone')
                        ->label('No. HP')
                        ->tel()
                        ->maxLength(20),
                    Repeater::make('items')
                        ->label('Item Pesanan')
                        ->schema([
                            Select::make('menu_id')
                                ->label('Menu')
                                ->options(fn () => Menu::where('status', MenuStatus::Active->value)->orderBy('name')->pluck('name', 'id'))
                                ->required()
                                ->searchable()
                                ->native(false)
                                ->live(),
                            NumericInput::apply('quantity', maxDigits: 5, precision: 0)
                                ->label('Jumlah')
                                ->required()
                                ->minValue(1)
                                ->default(1),
                            Select::make('price_type')
                                ->label('Jenis Harga')
                                ->options(function (Get $get): array {
                                    $menu = Menu::find($get('menu_id'));
                                    if ($menu && $menu->discounted_price) {
                                        return [
                                            'normal' => 'Normal ('.Formatter::rupiah($menu->price).')',
                                            'discount' => 'Diskon ('.Formatter::rupiah($menu->discounted_price).')',
                                        ];
                                    }

                                    return ['normal' => 'Normal'];
                                })
                                ->native(false)
                                ->default('normal')
                                ->live(),
                        ])
                        ->columns(3)
                        ->minItems(1)
                        ->required(),
                    NumericInput::money('paid_amount')
                        ->label('Sudah Dibayar')
                        ->minValue(0)
                        ->default(0)
                        ->prefix('Rp'),
                ])
                ->action(function (array $data) {
                    if (! LimitGuard::allowsWrites()) {
                        Notification::make()
                            ->danger()
                            ->title('Mode baca-saja')
                            ->body('Sistem sedang dalam mode '.LimitGuard::label().'. Piutang baru tidak dapat dibuat.')
                            ->send();

                        return;
                    }

                    try {
                        app(ReceivableService::class)->createReceivable([
                            'cashier_id' => $data['cashier_id'],
                            'customer_name' => $data['customer_name'],
                            'phone' => $data['phone'] ?? null,
                            'items' => $data['items'],
                            'paid_amount' => $data['paid_amount'] ?? 0,
                        ], auth()->user());
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->danger()
                            ->title('Piutang tidak valid')
                            ->body(collect($e->errors())->flatten()->first())
                            ->send();

                        return;
                    } catch (\RuntimeException $e) {
                        Notification::make()
                            ->danger()
                            ->title('Gagal membuat piutang')
                            ->body($e->getMessage())
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title('Piutang dibuat')
                        ->send();
                }),
        ];
    }
}
