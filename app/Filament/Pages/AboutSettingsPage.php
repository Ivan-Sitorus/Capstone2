<?php

namespace App\Filament\Pages;

use App\Services\AboutService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class AboutSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInformationCircle;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Tentang Aplikasi';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Tentang Aplikasi';

    protected static ?string $slug = 'tentang-aplikasi';

    public ?array $data = [];

    /** @var array<string, mixed> */
    public array $about = [];

    public function getView(): string
    {
        return 'filament.pages.about-settings';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Tentang Aplikasi',
        ];
    }

    public function mount(): void
    {
        $service = app(AboutService::class);

        $this->form->fill([
            'about_description' => $service->description(),
        ]);

        $this->about = $service->content();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('about_description')
                    ->label('Deskripsi Aplikasi')
                    ->rows(14)
                    ->required()
                    ->maxLength(5000)
                    ->helperText('Satu-satunya konten yang dapat diedit. Baris baru (Enter) dipertahankan dan tampil sama di halaman kasir serta pelanggan.'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $service = app(AboutService::class);

        $service->saveDescription((string) ($state['about_description'] ?? ''));
        $this->about = $service->content();

        Notification::make()
            ->title('Tentang aplikasi berhasil disimpan')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Simpan Deskripsi')
                ->icon(Heroicon::OutlinedCheck)
                ->action(fn () => $this->save()),
        ];
    }
}
