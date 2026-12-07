<?php

namespace App\Filament\Pages;

use App\Enums\Capability;
use App\Filament\Support\CafeProfilePreview;
use App\Models\Setting;
use App\Profiles\ProfileManager;
use App\Services\CafeProfileService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class CafeProfileSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Identitas Cafe';

    protected static ?int $navigationSort = 91;

    protected static ?string $title = 'Identitas Cafe';

    protected static ?string $slug = 'identitas-cafe';

    public ?array $data = [];

    public function content(Schema $schema): Schema
    {
        $showImages = self::canUploadImages();

        $components = [
            EmbeddedSchema::make('form'),
        ];

        if ($showImages) {
            $preview = new CafeProfilePreview(
                logoUrl: fn (): ?string => $this->previewUrl($this->data['logo_path'] ?? null),
                heroUrl: fn (): ?string => $this->previewUrl($this->data['hero_path'] ?? null),
                name: fn (): string => ((string) ($this->data['name'] ?? '')) ?: CafeProfileService::DEFAULT_NAME,
            );

            $components[] = Grid::make(1)->schema($preview->components());
        }

        return $schema->components([
            Grid::make(['default' => 1, 'xl' => $showImages ? 2 : 1])->schema($components)->columnSpanFull(),
        ]);
    }

    public function mount(): void
    {
        $this->form->fill($this->currentState());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nama Cafe')
                    ->maxLength(100)
                    ->placeholder(CafeProfileService::DEFAULT_NAME)
                    ->helperText('Kosongkan untuk memakai nama default '.CafeProfileService::DEFAULT_NAME.'.'),
                FileUpload::make('logo_path')
                    ->label('Logo (1:1)')
                    ->image()
                    ->imageEditor()
                    ->imageAspectRatio('1:1')
                    ->imageCropAspectRatio('1:1')
                    ->imagePreviewHeight('140')
                    ->disk('public')
                    ->directory('cafe')
                    ->maxSize(2048)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->helperText('Maksimal 2 MB. Disimpan sebagai WebP dan otomatis di-crop 1:1.')
                    ->visible(fn (): bool => self::canUploadImages())
                    ->saveUploadedFileUsing(fn ($file) => app(CafeProfileService::class)->storeImage($file, 'logo'))
                    ->hintAction(
                        Action::make('reset_logo')
                            ->label('Reset ke default')
                            ->color('danger')
                            ->link()
                            ->action(function (Set $set): void {
                                $set('logo_path', null);
                                $set('reset_logo', true);
                            })
                    ),
                FileUpload::make('hero_path')
                    ->label('Gambar Hero (16:9)')
                    ->image()
                    ->imageEditor()
                    ->imageAspectRatio('16:9')
                    ->imageCropAspectRatio('16:9')
                    ->imagePreviewHeight('140')
                    ->disk('public')
                    ->directory('cafe')
                    ->maxSize(2048)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->helperText('Maksimal 2 MB. Disimpan sebagai WebP dan otomatis di-crop 16:9.')
                    ->visible(fn (): bool => self::canUploadImages())
                    ->saveUploadedFileUsing(fn ($file) => app(CafeProfileService::class)->storeImage($file, 'hero'))
                    ->hintAction(
                        Action::make('reset_hero')
                            ->label('Reset ke default')
                            ->color('danger')
                            ->link()
                            ->action(function (Set $set): void {
                                $set('hero_path', null);
                                $set('reset_hero', true);
                            })
                    ),
                Textarea::make('address')
                    ->label('Alamat')
                    ->rows(3)
                    ->maxLength(255),
                TextInput::make('phone')
                    ->label('Telepon')
                    ->tel()
                    ->maxLength(30),
                TextInput::make('whatsapp')
                    ->label('WhatsApp')
                    ->tel()
                    ->maxLength(30)
                    ->helperText('Digunakan untuk tombol WhatsApp pada struk. Nomor 08... otomatis dinormalisasi ke 62...'),
                TextInput::make('instagram')
                    ->label('Instagram')
                    ->maxLength(100)
                    ->placeholder('@namacafe'),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->maxLength(150),
                Hidden::make('reset_logo')->default(false),
                Hidden::make('reset_hero')->default(false),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $service = app(CafeProfileService::class);

        $data = [
            'name' => $state['name'] ?? '',
            'address' => $state['address'] ?? '',
            'phone' => $state['phone'] ?? '',
            'instagram' => $state['instagram'] ?? '',
            'whatsapp' => $state['whatsapp'] ?? '',
            'email' => $state['email'] ?? '',
        ];

        $reset = [
            'logo' => false,
            'hero' => false,
        ];

        if (self::canUploadImages()) {
            $data['logo_path'] = $this->firstPath($state['logo_path'] ?? null);
            $data['hero_path'] = $this->firstPath($state['hero_path'] ?? null);

            $reset = [
                'logo' => (bool) ($state['reset_logo'] ?? false),
                'hero' => (bool) ($state['reset_hero'] ?? false),
            ];
        }

        $service->saveIdentity($data, $reset);

        $this->form->fill($this->currentState());

        Notification::make()
            ->title('Identitas cafe berhasil disimpan')
            ->success()
            ->send();
    }

    public function previewUrl(mixed $path): ?string
    {
        return app(CafeProfileService::class)->imageUrl($this->firstPath($path));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Simpan Identitas')
                ->icon(Heroicon::OutlinedCheck)
                ->action(fn () => $this->save()),
        ];
    }

    /**
     * Upload gambar hanya tersedia bila capability profil mengizinkannya.
     * Android text-only: field dan pratinjau logo/hero tidak dirender.
     */
    private static function canUploadImages(): bool
    {
        return app(ProfileManager::class)->can(Capability::ImageUpload);
    }

    /**
     * State FileUpload bisa berupa satu path atau daftar path. Normalkan
     * menjadi satu path sebelum disimpan atau dipratinjau.
     */
    private function firstPath(mixed $path): ?string
    {
        if (is_array($path)) {
            $path = $path[0] ?? null;
        }

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function currentState(): array
    {
        return [
            'name' => (string) Setting::get('cafe_name', ''),
            'address' => (string) Setting::get('cafe_address', ''),
            'phone' => (string) Setting::get('cafe_phone', ''),
            'instagram' => (string) Setting::get('cafe_instagram', ''),
            'whatsapp' => (string) Setting::get('cafe_whatsapp', ''),
            'email' => (string) Setting::get('cafe_email', ''),
            'logo_path' => Setting::get('cafe_logo_path') ?: null,
            'hero_path' => Setting::get('cafe_hero_path') ?: null,
            'reset_logo' => false,
            'reset_hero' => false,
        ];
    }
}
