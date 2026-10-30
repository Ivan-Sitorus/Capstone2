<?php

namespace App\Filament\Support;

use Closure;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\HtmlString;

/**
 * Komponen pratinjau identitas cafe. Dipisahkan dari halaman pengaturan agar
 * konten halaman tetap berupa schema Filament tanpa Blade halaman khusus.
 */
final class CafeProfilePreview
{
    /**
     * @param  Closure(): ?string  $logoUrl
     * @param  Closure(): ?string  $heroUrl
     * @param  Closure(): string  $name
     */
    public function __construct(
        private readonly Closure $logoUrl,
        private readonly Closure $heroUrl,
        private readonly Closure $name,
    ) {}

    /**
     * @return array<int, Component>
     */
    public function components(): array
    {
        return [
            Section::make('Pratinjau Logo')
                ->schema([
                    ImageEntry::make('logo_preview')
                        ->hiddenLabel()
                        ->state($this->logoUrl)
                        ->imageSize('6rem')
                        ->square()
                        ->visible(fn (): bool => filled(($this->logoUrl)())),
                    TextEntry::make('logo_fallback')
                        ->hiddenLabel()
                        ->state('Default')
                        ->visible(fn (): bool => blank(($this->logoUrl)())),
                ]),
            Section::make('Pratinjau Hero')
                ->schema([
                    ImageEntry::make('hero_preview')
                        ->hiddenLabel()
                        ->state($this->heroUrl)
                        ->imageWidth('100%')
                        ->imageHeight('12rem')
                        ->visible(fn (): bool => filled(($this->heroUrl)())),
                    TextEntry::make('hero_fallback')
                        ->hiddenLabel()
                        ->state('Belum ada gambar hero (16:9)')
                        ->visible(fn (): bool => blank(($this->heroUrl)())),
                ]),
            Section::make('Pratinjau Tampilan')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Section::make('Mobile')
                            ->compact()
                            ->schema($this->previewSchema('mobile')),
                        Section::make('Desktop')
                            ->compact()
                            ->schema($this->previewSchema('desktop')),
                    ]),
                ]),
            Html::make(fn (): HtmlString => new HtmlString(
                '<p class="text-xs text-gray-500 dark:text-gray-400">'
                .'Gambar disimpan di disk <code>public</code> pada folder <code>cafe/</code> dengan nama ber-hash untuk cache busting. Reset akan menghapus file dan memakai tampilan default.'
                .'</p>'
            )),
        ];
    }

    /**
     * Pratinjau kecil logo + nama pada kartu tampilan mobile/desktop.
     *
     * @return array<int, Component>
     */
    private function previewSchema(string $prefix): array
    {
        $logoUrl = ($this->logoUrl)();
        $heroUrl = ($this->heroUrl)();

        return [
            ImageEntry::make("{$prefix}_hero_preview")
                ->hiddenLabel()
                ->state($heroUrl)
                ->imageWidth('100%')
                ->imageHeight('5rem')
                ->visible(filled($heroUrl)),
            Flex::make([
                ImageEntry::make("{$prefix}_logo_preview")
                    ->hiddenLabel()
                    ->state($logoUrl)
                    ->imageSize('2rem')
                    ->square()
                    ->visible(filled($logoUrl)),
                Text::make($this->name)
                    ->size(TextSize::Small)
                    ->weight('semibold'),
            ])
                ->alignCenter()
                ->verticallyAlignCenter(),
        ];
    }
}
