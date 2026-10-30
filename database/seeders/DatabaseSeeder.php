<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Data produksi harus disediakan secara eksplisit (user/setting lewat
        // seeder masing-masing). Seeder default hanya untuk demo karena
        // DemoCafeSeeder mengosongkan tabel bisnis.
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'DatabaseSeeder is demo-only and refuses to run outside local/testing. '
                .'Run a specific seeder with --class instead.'
            );
        }

        $this->call([
            UserSeeder::class,
            SettingSeeder::class,
            DemoCafeSeeder::class,
        ]);
    }
}
