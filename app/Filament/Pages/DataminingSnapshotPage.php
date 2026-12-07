<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Placeholder read-only untuk snapshot data mining Android (P3-06).
 *
 * Halaman ini sengaja tidak terdaftar lewat auto-discovery server: snapshot
 * hanya bagian whitelist Android. Implementasi summary/tabel dari payload v2
 * dikerjakan di P4-12; versi ini tidak memuat aksi run, export, atau import.
 */
class DataminingSnapshotPage extends Page
{
    protected static bool $isDiscovered = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Analitik';

    protected static ?string $navigationLabel = 'Snapshot Data Mining';

    protected static ?string $title = 'Snapshot Data Mining';

    protected static ?string $slug = 'snapshot-data-mining';

    protected static ?int $navigationSort = 90;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Snapshot Data Mining')
                ->description('Tampilan read-only untuk snapshot data mining yang tersedia di perangkat Android.')
                ->schema([
                    Text::make('Belum ada snapshot data mining yang tersedia. Snapshot disediakan di luar aplikasi Android (CLI/manual) dan hanya ditampilkan tanpa aksi run, export, atau import.'),
                ]),
        ]);
    }
}
