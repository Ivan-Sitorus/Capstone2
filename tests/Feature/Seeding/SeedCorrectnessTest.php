<?php

namespace Tests\Feature\Seeding;

use App\Models\User;
use App\Support\ShortCode;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * P2-06: `migrate:fresh --seed` must produce a safe, reproducible demo dataset
 * whose batch codes, MinePOS settings, menu units, and users are correct.
 */
class SeedCorrectnessTest extends TestCase
{
    use InteractsWithTemporarySeedDatabase;

    private const DEMO_PASSWORD = 'SeedTest-Demo-Pass-2026!';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setDemoPasswordEnvironment(self::DEMO_PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->clearDemoPasswordEnvironment();

        $this->cleanupTemporarySeedDatabase();

        parent::tearDown();
    }

    public function test_migrate_fresh_seed_produces_correct_minepos_demo_data(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $batchCodes = DB::table('ingredient_batches')->pluck('batch_code');
        $this->assertGreaterThan(0, $batchCodes->count(), 'Seed harus membuat ingredient batch.');

        foreach ($batchCodes as $code) {
            $this->assertMatchesRegularExpression(
                '/^BAT-\d{6}-\d{3}$/',
                (string) $code,
                'Kode batch seed harus berformat BAT-DDMMYY-NNN.',
            );
        }

        $this->assertSame(
            0,
            DB::table('ingredient_batches')->where('batch_code', 'like', 'BCH-%')->count(),
            'Seed tidak boleh lagi menghasilkan prefiks BCH-.',
        );

        $this->assertSame('MinePOS', $this->setting('receipt_title'));
        $this->assertSame('MinePOS', $this->setting('qris_name'));
        $this->assertSame('qris/qris-minepos.png', $this->setting('qris_image'));
        $this->assertSame('MinePOS', $this->setting('cafe_name'));
        $this->assertStringContainsString('MinePOS', (string) $this->setting('receipt_whatsapp_template'));

        foreach (DB::table('app_settings')->pluck('value') as $value) {
            $this->assertStringNotContainsStringIgnoringCase(
                'posmine',
                (string) $value,
                'Setting seed tidak boleh memuat branding lama POSMine.',
            );
        }

        $this->assertGreaterThan(0, DB::table('menu_ingredients')->count(), 'Seed harus membuat resep menu.');
        $this->assertSame(
            0,
            DB::table('menu_ingredients')->whereNull('unit')->orWhere('unit', '')->count(),
            'Semua menu_ingredients.unit harus terisi.',
        );

        $unitMismatches = DB::table('menu_ingredients as mi')
            ->join('ingredients as i', 'i.id', '=', 'mi.ingredient_id')
            ->whereColumn('mi.unit', '!=', 'i.unit')
            ->count();

        $this->assertSame(0, $unitMismatches, 'Satuan resep harus sama dengan satuan penyimpanan bahan.');

        $this->assertSame(4, User::count(), 'Seed demo harus membuat tepat empat user.');
        $this->assertSame(1, User::where('role', 'admin')->count());
        $this->assertSame(3, User::where('role', 'cashier')->count());

        $admin = User::where('email', 'admin@minepos.com')->firstOrFail();
        $this->assertSame('Admin MinePOS', $admin->name);
        $this->assertTrue(Hash::check(self::DEMO_PASSWORD, $admin->password));
        $this->assertFalse(
            Hash::check('password', $admin->password),
            'Override DEMO_PASSWORD harus menang atas password default.',
        );
    }

    public function test_migrate_fresh_seed_uses_constant_demo_password_without_env_override(): void
    {
        $this->clearDemoPasswordEnvironment();

        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $this->assertSame(4, User::count());
        $this->assertSame('password', UserSeeder::DEFAULT_PASSWORD);

        foreach ([
            'admin@minepos.com',
            'kasir@minepos.com',
            'siti@minepos.com',
            'budi@minepos.com',
        ] as $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->assertTrue(
                Hash::check(UserSeeder::DEFAULT_PASSWORD, $user->password),
                "Seed demo tanpa DEMO_PASSWORD harus memakai password konstan untuk {$email}.",
            );
            $this->assertTrue(Hash::check('password', $user->password));
        }

        $hashesBefore = DB::table('users')->orderBy('email')->pluck('password', 'email')->all();

        $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(4, User::count());
        $this->assertSame(
            $hashesBefore,
            DB::table('users')->orderBy('email')->pluck('password', 'email')->all(),
            'Seed ulang dengan password konstan tidak boleh mengganti hash.',
        );

        $admin = User::where('email', 'admin@minepos.com')->firstOrFail();
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_demo_seeder_generates_random_table_short_codes(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $codes = DB::table('cafe_tables')->orderBy('id')->pluck('short_code')->all();

        $this->assertCount(10, $codes, 'Seed demo harus membuat sepuluh meja.');

        $pattern = '/^['.preg_quote(ShortCode::ALPHABET, '/').']{'.ShortCode::LENGTH.'}$/';

        foreach ($codes as $code) {
            $this->assertIsString($code);
            $this->assertSame(ShortCode::LENGTH, strlen($code));
            $this->assertMatchesRegularExpression($pattern, $code);
            $this->assertDoesNotMatchRegularExpression(
                '/^MEJA\d+$/',
                $code,
                'Short code seed tidak boleh berurutan seperti MEJA0001.',
            );
        }
    }

    public function test_two_seeded_tables_have_different_short_codes(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $codes = DB::table('cafe_tables')->orderBy('id')->pluck('short_code')->all();

        $this->assertGreaterThanOrEqual(2, count($codes));
        $this->assertNotSame($codes[0], $codes[1]);
        $this->assertCount(count($codes), array_unique($codes), 'Semua short code meja hasil seed harus unik.');
    }

    public function test_database_seeder_is_idempotent_and_reproducible(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $countsBefore = $this->businessCounts();
        $batchCodesBefore = DB::table('ingredient_batches')->orderBy('id')->pluck('batch_code')->all();
        $publicIdsBefore = DB::table('orders')->orderBy('id')->pluck('public_id')->all();
        $shortCodesBefore = DB::table('cafe_tables')->orderBy('id')->pluck('short_code')->all();

        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);

        $this->assertSame($countsBefore, $this->businessCounts(), 'Seed kedua tidak boleh menambah/mengurangi baris.');
        $this->assertSame(
            $batchCodesBefore,
            DB::table('ingredient_batches')->orderBy('id')->pluck('batch_code')->all(),
            'Kode batch harus reproducible.',
        );
        $this->assertSame(
            $publicIdsBefore,
            DB::table('orders')->orderBy('id')->pluck('public_id')->all(),
            'Public ID seed harus reproducible.',
        );
        $this->assertSame(
            count($shortCodesBefore),
            DB::table('cafe_tables')->count(),
            'Jumlah meja seed harus tetap sama setelah seed ulang.',
        );

        $this->assertSame(4, DB::table('users')->count());
        $this->assertSame(4, DB::table('users')->distinct()->count('email'));
        $this->assertSame(
            DB::table('app_settings')->count(),
            DB::table('app_settings')->distinct()->count('key'),
        );
    }

    /**
     * @return array<string, int>
     */
    private function businessCounts(): array
    {
        $counts = [];

        foreach ([
            'users', 'app_settings', 'menu_categories', 'menus', 'menu_ingredients',
            'ingredients', 'ingredient_batches', 'cafe_tables', 'orders', 'order_items',
            'stock_movements', 'cashier_histories', 'batch_payments', 'order_payments',
            'stock_adjustments',
        ] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private function setting(string $key): ?string
    {
        $value = DB::table('app_settings')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    private function setDemoPasswordEnvironment(string $value): void
    {
        $_SERVER['DEMO_PASSWORD'] = $value;
        $_ENV['DEMO_PASSWORD'] = $value;
        putenv('DEMO_PASSWORD='.$value);
    }

    private function clearDemoPasswordEnvironment(): void
    {
        unset($_SERVER['DEMO_PASSWORD'], $_ENV['DEMO_PASSWORD']);
        putenv('DEMO_PASSWORD');
    }
}
