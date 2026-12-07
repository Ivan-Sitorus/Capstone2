<?php

namespace Tests\Feature\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P2-02: the archived data migrations are replaced by idempotent commands
 * that are safe on an empty database and support --dry-run.
 */
class DataFixCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMANDS = [
        'minepos:rebrand-files',
        'minepos:normalize-batch-codes',
        'minepos:backfill-menu-units',
    ];

    public function test_commands_are_registered_with_exact_signatures_and_dry_run(): void
    {
        $commands = Artisan::all();

        foreach (self::COMMANDS as $name) {
            $this->assertArrayHasKey($name, $commands, "Command {$name} is not registered");
            $this->assertSame($name, $commands[$name]->getName());
            $this->assertTrue(
                $commands[$name]->getDefinition()->hasOption('dry-run'),
                "Command {$name} must expose --dry-run",
            );

            $this->artisan('help', ['command_name' => $name])->assertExitCode(0);
        }
    }

    public function test_commands_are_safe_and_idempotent_on_an_empty_database(): void
    {
        Storage::fake('public');

        foreach (self::COMMANDS as $name) {
            $this->artisan($name, ['--dry-run' => true])->assertExitCode(0);
            $this->artisan($name)->assertExitCode(0);
            $this->artisan($name)->assertExitCode(0);
        }

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('app_settings')->count());
        $this->assertSame(0, DB::table('ingredient_batches')->count());
        $this->assertSame(0, DB::table('menu_ingredients')->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_normalize_batch_codes_is_dry_run_safe_and_idempotent(): void
    {
        $ingredientId = $this->createIngredient('kg');

        $canonical = $this->createBatch($ingredientId, 'BAT-010101-001');
        $legacyOne = $this->createBatch($ingredientId, 'BCH-010101-1');
        $legacyThree = $this->createBatch($ingredientId, 'BCH-010101-3');
        $unknown = $this->createBatch($ingredientId, 'KODE-LAIN');

        $this->artisan('minepos:normalize-batch-codes', ['--dry-run' => true])
            ->expectsOutputToContain('Batch codes normalized: 2, skipped: 1, dry-run: yes.')
            ->assertExitCode(0);

        $this->assertSame('BAT-010101-001', $this->batchCode($canonical));
        $this->assertSame('BCH-010101-1', $this->batchCode($legacyOne));
        $this->assertSame('BCH-010101-3', $this->batchCode($legacyThree));
        $this->assertSame('KODE-LAIN', $this->batchCode($unknown));

        $this->artisan('minepos:normalize-batch-codes')
            ->expectsOutputToContain('Batch codes normalized: 2, skipped: 1, dry-run: no.')
            ->assertExitCode(0);

        $this->assertSame('BAT-010101-001', $this->batchCode($canonical));
        $this->assertSame('BAT-010101-002', $this->batchCode($legacyOne));
        $this->assertSame('BAT-010101-003', $this->batchCode($legacyThree));
        $this->assertSame('KODE-LAIN', $this->batchCode($unknown));

        $this->artisan('minepos:normalize-batch-codes')
            ->expectsOutputToContain('Batch codes normalized: 0, skipped: 1, dry-run: no.')
            ->assertExitCode(0);
    }

    public function test_backfill_menu_units_is_dry_run_safe_and_idempotent(): void
    {
        $kg = $this->createIngredient('kg', 'Tepung');
        $sachet = $this->createIngredient('sachet', 'Gula Sachet');
        $liter = $this->createIngredient('liter', 'Susu');
        $kgOverride = $this->createIngredient('kg', 'Beras');

        $menuId = $this->createMenu('Americano');

        $fromIngredient = $this->createMenuIngredient($menuId, $kg, null);
        $crossType = $this->createMenuIngredient($menuId, $sachet, 'ml');
        $storedLiter = $this->createMenuIngredient($menuId, $liter, 'kg');
        $sameTypeOverride = $this->createMenuIngredient($menuId, $kgOverride, 'gram');

        $this->artisan('minepos:backfill-menu-units', ['--dry-run' => true])
            ->expectsOutputToContain('Menu ingredient units backfilled: 3, skipped: 1, dry-run: yes.')
            ->assertExitCode(0);

        $this->assertNull($this->menuUnit($fromIngredient));
        $this->assertSame('ml', $this->menuUnit($crossType));

        $this->artisan('minepos:backfill-menu-units')
            ->expectsOutputToContain('Menu ingredient units backfilled: 3, skipped: 1, dry-run: no.')
            ->assertExitCode(0);

        $this->assertSame('kg', $this->menuUnit($fromIngredient));
        $this->assertSame('sachet', $this->menuUnit($crossType));
        $this->assertSame('liter', $this->menuUnit($storedLiter));
        $this->assertSame('gram', $this->menuUnit($sameTypeOverride));

        $this->artisan('minepos:backfill-menu-units')
            ->expectsOutputToContain('Menu ingredient units backfilled: 0, skipped: 4, dry-run: no.')
            ->assertExitCode(0);
    }

    public function test_rebrand_files_is_dry_run_safe_and_idempotent(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('qris/qris-posmine.png', 'legacy-qris-bytes');

        $targetAdmin = $this->createUser('admin@minepos.com', 'Admin POSMine', 'admin');
        $otherEmail = $this->createUser('owner@example.com', 'Admin POSMine', 'admin');
        // P2-04 makes email uniqueness case-insensitive, so a case-variant
        // fixture can no longer exist in the same database. Use an unrelated
        // admin to prove the rebrand command does not touch other rows.
        $otherDomain = $this->createUser('admin@minepos.test', 'Admin POSMine', 'admin');

        $this->setSetting('qris_name', 'POSMine Cafe');
        $this->setSetting('qris_image', 'qris/qris-posmine.png');
        $this->setSetting('receipt_footer', 'Dibuat oleh POSMine');
        $this->setSetting('cafe_name', 'POSMine Cafe');

        Cache::put('qris_settings', 'old-qris', 3600);
        Cache::put('cafe_profile', 'old-profile', 3600);

        $this->artisan('minepos:rebrand-files', ['--dry-run' => true])
            ->expectsOutputToContain('Rebrand complete: admin=1, settings=3, qris=would-move, cache=untouched, dry-run: yes.')
            ->assertExitCode(0);

        $this->assertSame('Admin POSMine', $this->userName($targetAdmin));
        $this->assertSame('POSMine Cafe', $this->setting('qris_name'));
        $this->assertSame('qris/qris-posmine.png', $this->setting('qris_image'));
        $this->assertTrue(Storage::disk('public')->exists('qris/qris-posmine.png'));
        $this->assertFalse(Storage::disk('public')->exists('qris/qris-minepos.png'));
        $this->assertSame('old-qris', Cache::get('qris_settings'));

        $this->artisan('minepos:rebrand-files')
            ->expectsOutputToContain('Rebrand complete: admin=1, settings=3, qris=moved, cache=cleared, dry-run: no.')
            ->assertExitCode(0);

        $this->assertSame('Admin MinePOS', $this->userName($targetAdmin));
        $this->assertSame('Admin POSMine', $this->userName($otherEmail));
        $this->assertSame('Admin POSMine', $this->userName($otherDomain));
        $this->assertSame('MinePOS Cafe', $this->setting('qris_name'));
        $this->assertSame('qris/qris-minepos.png', $this->setting('qris_image'));
        $this->assertSame('Dibuat oleh MinePOS', $this->setting('receipt_footer'));
        $this->assertSame('POSMine Cafe', $this->setting('cafe_name'), 'Unrelated settings must stay untouched');
        $this->assertFalse(Storage::disk('public')->exists('qris/qris-posmine.png'));
        $this->assertSame('legacy-qris-bytes', Storage::disk('public')->get('qris/qris-minepos.png'));
        $this->assertNull(Cache::get('qris_settings'));
        $this->assertNull(Cache::get('cafe_profile'));

        $this->artisan('minepos:rebrand-files')
            ->expectsOutputToContain('Rebrand complete: admin=0, settings=0, qris=no-file, cache=cleared, dry-run: no.')
            ->assertExitCode(0);
    }

    private function createUser(string $email, string $name, string $role): int
    {
        return DB::table('users')->insertGetId([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'status' => 'active',
            'password' => 'not-a-real-password',
            'must_change_password' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function userName(int $id): string
    {
        return (string) DB::table('users')->where('id', $id)->value('name');
    }

    private function setSetting(string $key, string $value): void
    {
        DB::table('app_settings')->insert([
            'key' => $key,
            'value' => $value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setting(string $key): ?string
    {
        $value = DB::table('app_settings')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    private function createIngredient(string $unit, string $name = 'Bahan'): int
    {
        return DB::table('ingredients')->insertGetId([
            'name' => $name,
            'unit' => $unit,
            'batch_mode' => 'mandatory',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createBatch(int $ingredientId, string $batchCode): int
    {
        return DB::table('ingredient_batches')->insertGetId([
            'ingredient_id' => $ingredientId,
            'quantity' => 10,
            'received_at' => '2026-10-30 08:00:00',
            'batch_code' => $batchCode,
            'total_cost' => 1000,
            'payment_status' => 'paid',
            'created_at' => '2026-10-30 08:00:00',
            'updated_at' => '2026-10-30 08:00:00',
        ]);
    }

    private function batchCode(int $id): ?string
    {
        $code = DB::table('ingredient_batches')->where('id', $id)->value('batch_code');

        return $code === null ? null : (string) $code;
    }

    private function createMenu(string $name): int
    {
        $categoryId = DB::table('menu_categories')->insertGetId([
            'name' => 'Kopi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('menus')->insertGetId([
            'category_id' => $categoryId,
            'name' => $name,
            'price' => 10000,
            'cost_price' => 0,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createMenuIngredient(int $menuId, int $ingredientId, ?string $unit): int
    {
        return DB::table('menu_ingredients')->insertGetId([
            'menu_id' => $menuId,
            'ingredient_id' => $ingredientId,
            'quantity_used' => 1,
            'unit' => $unit,
        ]);
    }

    private function menuUnit(int $id): ?string
    {
        $unit = DB::table('menu_ingredients')->where('id', $id)->value('unit');

        return $unit === null ? null : (string) $unit;
    }
}
