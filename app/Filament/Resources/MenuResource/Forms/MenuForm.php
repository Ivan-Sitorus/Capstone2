<?php

namespace App\Filament\Resources\MenuResource\Forms;

use App\Enums\Capability;
use App\Enums\MenuStatus;
use App\Enums\Unit;
use App\Filament\Forms\Components\NumericInput;
use App\Models\Ingredient;
use App\Models\MenuIngredient;
use App\Profiles\ProfileManager;
use App\Services\MenuImageService;
use App\Support\Formatter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rule;

class MenuForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Nama Menu')
                ->required()
                ->maxLength(255)
                ->live(onBlur: true),
            Select::make('category_id')
                ->label('Kategori Menu')
                ->relationship('category', 'name')
                ->required()
                ->searchable()
                ->preload()
                ->native(false)
                ->placeholder('Pilih Kategori Menu')
                ->createOptionForm([
                    TextInput::make('name')
                        ->label('Kategori Menu')
                        ->required()
                        ->maxLength(255),
                ])
                ->createOptionAction(fn (Action $action) => $action->label('+ Kategori Baru')),
            FileUpload::make('image')
                ->label('Gambar Menu')
                ->directory('menus/')
                ->disk('public')
                ->imagePreviewHeight('200')
                ->placeholder('Pilih gambar...')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(5120)
                ->nullable()
                ->visible(fn (): bool => app(ProfileManager::class)->can(Capability::ImageUpload))
                ->saveUploadedFileUsing(function ($file) {
                    return app(MenuImageService::class)->convertAndStore($file);
                }),
            NumericInput::money('price')
                ->label('Harga')
                ->required()
                ->minValue(1)
                ->prefix('Rp'),
            NumericInput::money('cost_price')
                ->label('Biaya Modal')
                ->required()
                ->minValue(0)
                ->prefix('Rp'),
            Select::make('status')
                ->label('Status')
                ->options([
                    MenuStatus::Active->value => 'Aktif',
                    MenuStatus::Inactive->value => 'Nonaktif',
                ])
                ->default(MenuStatus::Active->value)
                ->native(false)
                ->required(),
            NumericInput::money('discounted_price')
                ->label('Harga Diskon')
                ->minValue(0)
                ->rules([
                    fn (Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get) {
                        if ($value === null || $value === '') {
                            return;
                        }

                        $price = (int) str_replace('.', '', (string) ($get('price') ?? 0));
                        $discountedPrice = (int) str_replace('.', '', (string) $value);
                        if ($discountedPrice <= 0 || $discountedPrice >= $price) {
                            $fail('Harga diskon harus lebih dari 0 dan lebih kecil dari harga menu ('.Formatter::rupiah($price).').');
                        }
                    },
                ])
                ->prefix('Rp')
                ->placeholder('Kosongkan jika tidak ada'),
            Repeater::make('menuIngredients')
                ->relationship('menuIngredients')
                ->label('Resep Menu')
                ->addActionLabel('+ Tambah Bahan')
                ->columnSpanFull()
                ->minItems(1)
                ->required()
                ->schema([
                    Select::make('ingredient_id')
                        ->label('Bahan Baku')
                        ->relationship('ingredient', 'name')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->live()
                        ->distinct()
                        ->placeholder('Pilih bahan baku...')
                        ->getOptionLabelFromRecordUsing(fn ($record) => $record->name.' ('.($record->unit?->value ?? '').')')
                        ->suffix(fn (Get $get) => Ingredient::find($get('ingredient_id'))?->unit?->value ?? '')
                        ->afterStateUpdated(function (Set $set, Get $get): void {
                            $ingredientId = $get('ingredient_id');
                            if (! $ingredientId) {
                                $set('unit', null);

                                return;
                            }
                            $ingredient = Ingredient::find($ingredientId);
                            $unit = $ingredient?->unit;

                            // Auto-fill hanya untuk tipe count (pcs/buah/sachet, satu-satunya opsi).
                            // Weight/volume (gram/kg/ml/liter) dibiarkan kosong agar user memilih sendiri.
                            $set('unit', $unit && $unit->unitType() === 'count' ? $unit->value : null);
                        }),
                    Select::make('unit')
                        ->label('Satuan')
                        ->required()
                        ->native(false)
                        ->live()
                        ->dehydrated()
                        ->options(fn (Get $get): array => self::unitOptionsFor($get('ingredient_id')))
                        ->rules(function (Get $get): array {
                            $units = array_keys(self::unitOptionsFor($get('ingredient_id')));

                            return $units === [] ? [] : [Rule::in($units)];
                        })
                        ->afterStateHydrated(function (?string $state, Set $set, Get $get): void {
                            if (filled($state)) {
                                return;
                            }

                            $unit = Ingredient::find($get('ingredient_id'))?->unit;

                            if ($unit) {
                                $set('unit', $unit->value);
                            }
                        })
                        ->disabled(function (Get $get): bool {
                            $ingredientId = $get('ingredient_id');
                            if (! $ingredientId) {
                                return false;
                            }
                            $ingredient = Ingredient::find($ingredientId);

                            return $ingredient?->unit?->unitType() === 'count';
                        })
                        ->default(function (Get $get, ?MenuIngredient $record): ?string {
                            if ($record?->unit) {
                                return $record->unit->value;
                            }

                            $ingredientId = $get('ingredient_id');
                            if (! $ingredientId) {
                                return null;
                            }

                            $unit = Ingredient::find($ingredientId)?->unit;

                            // Auto-pilih hanya untuk count; weight/volume biarkan kosong.
                            return $unit && $unit->unitType() === 'count' ? $unit->value : null;
                        }),
                    TextInput::make('quantity_used')
                        ->label('Jumlah per Porsi')
                        ->required()
                        ->type('text')
                        ->inputMode('decimal')
                        ->mask(fn (Get $get) => NumericInput::mask(
                            NumericInput::precisionForUnit($get('unit')),
                        ))
                        ->formatStateUsing(fn ($state, Get $get) => NumericInput::formatState(
                            $state,
                            NumericInput::precisionForUnit($get('unit')),
                        ))
                        ->extraInputAttributes(fn (Get $get) => [
                            'maxlength' => NumericInput::maxLengthFor(
                                maxDigits: 6,
                                precision: NumericInput::precisionForUnit($get('unit')),
                            ),
                        ])
                        ->rules(fn (Get $get) => NumericInput::rulesFor(
                            maxDigits: 6,
                            precision: NumericInput::precisionForUnit($get('unit')),
                        ))
                        ->mutateStateForValidationUsing(fn ($state) => NumericInput::normalizeState($state))
                        ->dehydrateStateUsing(fn ($state) => NumericInput::normalizeState($state))
                        ->disabled(fn (Get $get): bool => blank($get('ingredient_id')))
                        ->minValue(fn (Get $get): float => in_array($get('unit'), [Unit::Gram->value, Unit::Milliliter->value], true) ? 1 : 0.001)
                        ->step(fn (Get $get): float => in_array($get('unit'), [Unit::Gram->value, Unit::Milliliter->value], true) ? 1 : 0.001)
                        ->suffix(fn (Get $get) => $get('unit') ?? ''),
                ]),
        ]);
    }

    /**
     * Satuan yang kompatibel dengan tipe satuan penyimpanan bahan.
     *
     * Dipakai bersama oleh opsi Select dan aturan Rule::in agar nilai yang
     * dipilih selalu berasal dari daftar yang sama, termasuk saat field
     * disabled (count) yang dapat dimanipulasi lewat request.
     *
     * @return array<string, string>
     */
    private static function unitOptionsFor(mixed $ingredientId): array
    {
        if (blank($ingredientId)) {
            return [];
        }

        $unit = Ingredient::find($ingredientId)?->unit;

        if (! $unit) {
            return [];
        }

        $unitType = $unit->unitType();

        return collect(Unit::cases())
            ->filter(fn (Unit $case): bool => $case->unitType() === $unitType)
            ->mapWithKeys(fn (Unit $case): array => [$case->value => $case->label()])
            ->all();
    }
}
