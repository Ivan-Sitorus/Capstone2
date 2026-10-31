<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RebrandPersistedDataMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CACHE_KEYS = [
        'qris_settings',
        'setting_qris_name',
        'setting_qris_image',
        'setting_receipt_title',
        'setting_receipt_header',
        'setting_receipt_footer',
        'setting_receipt_whatsapp_template',
        'cafe_profile',
    ];

    private function runRebrandMigration(): void
    {
        $migration = require database_path('migrations/2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php');

        $migration->up();
    }

    private function insertUser(string $name, string $email, string $role = 'admin'): int
    {
        return DB::table('users')->insertGetId([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'status' => 'active',
            'password' => 'not-used-in-this-test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSetting(string $key, string $value): void
    {
        DB::table('app_settings')->insert([
            'key' => $key,
            'value' => $value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setting(string $key): string
    {
        return (string) DB::table('app_settings')->where('key', $key)->value('value');
    }

    public function test_migration_rebrands_only_the_seeded_admin_row(): void
    {
        $adminId = $this->insertUser('Admin POSMine', 'admin@minepos.com');
        $customId = $this->insertUser('Admin POSMine', 'custom-admin@example.com');
        $cashierId = $this->insertUser('Ahmad Kasir', 'kasir@minepos.com', 'cashier');

        $this->runRebrandMigration();

        $this->assertSame('Admin MinePOS', DB::table('users')->where('id', $adminId)->value('name'));
        $this->assertSame('Admin POSMine', DB::table('users')->where('id', $customId)->value('name'));
        $this->assertSame('Ahmad Kasir', DB::table('users')->where('id', $cashierId)->value('name'));
    }

    public function test_migration_rebrands_qris_and_receipt_settings_and_clears_derived_cache(): void
    {
        $this->insertSetting('qris_name', 'POSMine');
        $this->insertSetting('qris_image', 'qris/qris-posmine.png');
        $this->insertSetting('receipt_title', 'POSMine');
        $this->insertSetting('receipt_header', 'POSMine Cabang');
        $this->insertSetting('receipt_footer', 'Terima kasih dari POSMine');
        $this->insertSetting(
            'receipt_whatsapp_template',
            "Terima kasih telah berbelanja di POSMine.\nStruk: (link)",
        );
        $this->insertSetting('custom_note', 'POSMine should stay custom');

        foreach (self::CACHE_KEYS as $key) {
            Cache::put($key, 'stale', 3600);
        }

        $this->runRebrandMigration();

        $this->assertSame('MinePOS', $this->setting('qris_name'));
        $this->assertSame('qris/qris-minepos.png', $this->setting('qris_image'));
        $this->assertSame('MinePOS', $this->setting('receipt_title'));
        $this->assertSame('MinePOS Cabang', $this->setting('receipt_header'));
        $this->assertSame('Terima kasih dari MinePOS', $this->setting('receipt_footer'));
        $this->assertSame(
            "Terima kasih telah berbelanja di MinePOS.\nStruk: (link)",
            $this->setting('receipt_whatsapp_template'),
        );
        $this->assertSame('POSMine should stay custom', $this->setting('custom_note'));

        foreach (self::CACHE_KEYS as $key) {
            $this->assertTrue(Cache::missing($key), "Cache {$key} harus dibersihkan.");
        }
    }

    public function test_migration_renames_the_stored_qris_image_when_present(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('qris/qris-posmine.png', 'qris-image-bytes');
        $this->insertSetting('qris_image', 'qris/qris-posmine.png');

        $this->runRebrandMigration();

        Storage::disk('public')->assertMissing('qris/qris-posmine.png');
        Storage::disk('public')->assertExists('qris/qris-minepos.png');
        $this->assertSame('qris-image-bytes', Storage::disk('public')->get('qris/qris-minepos.png'));
        $this->assertSame('qris/qris-minepos.png', $this->setting('qris_image'));
    }

    public function test_migration_updates_qris_path_when_file_is_missing_and_is_idempotent(): void
    {
        Storage::fake('public');
        $this->insertUser('Admin POSMine', 'admin@minepos.com');
        $this->insertSetting('qris_image', 'qris/qris-posmine.png');
        $this->insertSetting('receipt_whatsapp_template', 'Belanja di POSMine');

        $this->runRebrandMigration();
        $this->runRebrandMigration();

        $this->assertSame('qris/qris-minepos.png', $this->setting('qris_image'));
        $this->assertSame('Belanja di MinePOS', $this->setting('receipt_whatsapp_template'));
        $this->assertSame('Admin MinePOS', DB::table('users')->value('name'));
        Storage::disk('public')->assertMissing('qris/qris-posmine.png');
        Storage::disk('public')->assertMissing('qris/qris-minepos.png');
    }
}
