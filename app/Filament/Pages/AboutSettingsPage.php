<?php

namespace App\Filament\Pages;

use App\Services\AboutService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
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

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                EmbeddedSchema::make('form'),
                Grid::make(1)->schema([
                    Section::make('Pratinjau')
                        ->schema([
                            Html::make(fn (): HtmlString => new HtmlString(
                                '<div class="whitespace-pre-line text-sm leading-relaxed text-gray-700 dark:text-gray-200">'
                                .e((string) ($this->about['description'] ?? ''))
                                .'</div>'
                            )),
                        ]),
                    Section::make('Informasi Aplikasi')
                        ->description('Versi, pengembang, dan kontak bersifat hanya-baca (diatur lewat konfigurasi aplikasi).')
                        ->schema([
                            Grid::make(2)->schema([
                                TextEntry::make('app_name')
                                    ->label('Nama Aplikasi')
                                    ->state(fn (): string => (string) ($this->about['app_name'] ?? ''))
                                    ->weight('medium'),
                                TextEntry::make('version')
                                    ->label('Versi')
                                    ->state(fn (): string => (string) ($this->about['version'] ?? ''))
                                    ->weight('medium'),
                                TextEntry::make('developer')
                                    ->label('Pengembang')
                                    ->state(fn (): string => (string) ($this->about['developer'] ?? ''))
                                    ->weight('medium'),
                            ]),
                            RepeatableEntry::make('contacts')
                                ->label('Kontak')
                                ->state(fn (): array => $this->about['contacts'] ?? [])
                                ->placeholder('Tidak ada kontak yang dikonfigurasi.')
                                ->table([
                                    TableColumn::make('Jenis'),
                                    TableColumn::make('Nilai'),
                                ])
                                ->schema([
                                    TextEntry::make('label')
                                        ->label('Jenis'),
                                    TextEntry::make('value')
                                        ->label('Nilai'),
                                ])
                                ->columnSpanFull(),
                        ]),
                ]),
            ])->columnSpanFull(),
        ]);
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
