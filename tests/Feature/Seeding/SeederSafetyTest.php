<?php

namespace Tests\Feature\Seeding;

use App\Models\Setting;
use App\Models\User;
use App\Profiles\ProfileManager;
use Database\Seeders\AndroidSeeder;
use Database\Seeders\DemoCafeSeeder;
use Database\Seeders\ProductionSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P2-06: demo seeders must refuse production and production accounts must
 * never fall back to a known password.
 */
class SeederSafetyTest extends TestCase
{
    use InteractsWithTemporarySeedDatabase;

    protected function tearDown(): void
    {
        $this->clearSeederEnvironment();

        $this->cleanupTemporarySeedDatabase();

        parent::tearDown();
    }

    public function test_demo_seeders_refuse_to_run_outside_local_and_testing(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $previousEnvironment = app()->environment();

        try {
            $this->app->detectEnvironment(fn () => 'production');

            $this->assertSeederFails(
                fn () => $this->artisan('db:seed', ['--class' => DemoCafeSeeder::class, '--force' => true]),
                'only allowed in the local/testing',
            );
            $this->assertSeederFails(
                fn () => $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true]),
                'refuses to run outside local/testing',
            );
            $this->assertSeederFails(
                fn () => $this->artisan('db:seed', ['--force' => true]),
                'DatabaseSeeder is demo-only',
            );
        } finally {
            $this->app->detectEnvironment(fn () => $previousEnvironment);
        }

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('app_settings')->count());
        $this->assertSame(0, DB::table('menus')->count());
    }

    public function test_production_seeder_requires_a_secret_and_is_idempotent(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $password = 'Prod-Owner-Pass-2026!';

        $this->setSeederEnvironment([
            'MINE_OWNER_NAME' => 'Owner Example',
            'MINE_OWNER_EMAIL' => 'owner@example.com',
            'MINE_OWNER_PASSWORD' => $password,
        ]);

        try {
            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner = User::where('email', 'owner@example.com')->firstOrFail();
            $this->assertSame('Owner Example', $owner->name);
            $this->assertSame('admin', $owner->role->value);
            $this->assertFalse($owner->must_change_password);
            $this->assertTrue(Hash::check($password, $owner->password));
            $this->assertFalse(
                Hash::check('password', $owner->password),
                'ProductionSeeder tidak boleh memakai password default.',
            );

            $this->assertSame('MinePOS', $this->setting('receipt_title'));
            $this->assertSame('MinePOS', $this->setting('qris_name'));
            $this->assertSame('MinePOS', $this->setting('cafe_name'));
            $this->assertSame(0, DB::table('menus')->count(), 'Produksi tidak boleh mendapat data demo.');
            $this->assertSame(0, DB::table('orders')->count());
            $this->assertSame(0, DB::table('ingredient_batches')->count());

            $hashBefore = (string) $owner->getRawOriginal('password');

            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $this->assertSame(1, DB::table('users')->count());
            $this->assertSame(6, DB::table('app_settings')->count());
            $this->assertSame(
                $hashBefore,
                (string) DB::table('users')->where('email', 'owner@example.com')->value('password'),
                'Password owner yang sama tidak boleh menghasilkan hash baru.',
            );
        } finally {
            $this->clearSeederEnvironment();
        }
    }

    public function test_production_seeder_refuses_to_create_a_default_password(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $this->clearSeederEnvironment();

        $this->assertSeederFails(
            fn () => $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true]),
            'ProductionSeeder requires MINE_OWNER_PASSWORD',
        );

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('app_settings')->count());
    }

    public function test_production_seeder_preserves_customized_settings_and_owner_on_rerun(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $password = 'Prod-Owner-Pass-2026!';

        $this->setSeederEnvironment([
            'MINE_OWNER_NAME' => 'Owner Example',
            'MINE_OWNER_EMAIL' => 'owner@example.com',
            'MINE_OWNER_PASSWORD' => $password,
        ]);

        try {
            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner = User::where('email', 'owner@example.com')->firstOrFail();
            $hashBefore = (string) $owner->getRawOriginal('password');

            Setting::set('cafe_name', 'Kafe Kustom');
            Setting::set('receipt_header', 'Header Kustom');

            DB::table('users')->where('id', $owner->getKey())->update([
                'name' => 'Nama Kustom',
                'role' => 'cashier',
                'status' => 'inactive',
                'must_change_password' => true,
            ]);

            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);
            $this->artisan('db:seed', ['--class' => SettingSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner->refresh();

            $this->assertSame('Nama Kustom', $owner->name);
            $this->assertSame('cashier', $owner->role->value);
            $this->assertSame('inactive', $owner->status->value);
            $this->assertTrue($owner->must_change_password);
            $this->assertSame($hashBefore, (string) $owner->getRawOriginal('password'));
            $this->assertSame('Kafe Kustom', $this->setting('cafe_name'));
            $this->assertSame('Header Kustom', $this->setting('receipt_header'));
            $this->assertSame(6, DB::table('app_settings')->count());
        } finally {
            $this->clearSeederEnvironment();
        }
    }

    public function test_production_seeder_updates_password_only_when_explicitly_changed(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $firstPassword = 'Prod-Owner-Pass-2026!';
        $secondPassword = 'Prod-Owner-Pass-2027!';

        $this->setSeederEnvironment([
            'MINE_OWNER_NAME' => 'Owner Example',
            'MINE_OWNER_EMAIL' => 'owner@example.com',
            'MINE_OWNER_PASSWORD' => $firstPassword,
        ]);

        try {
            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner = User::where('email', 'owner@example.com')->firstOrFail();
            $hashBefore = (string) $owner->getRawOriginal('password');

            DB::table('users')->where('id', $owner->getKey())->update([
                'name' => 'Nama Kustom',
                'role' => 'cashier',
                'status' => 'inactive',
            ]);

            $this->clearSeederEnvironmentKeys(['MINE_OWNER_PASSWORD', 'OWNER_PASSWORD', 'ADMIN_PASSWORD']);

            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner->refresh();
            $this->assertSame($hashBefore, (string) $owner->getRawOriginal('password'));
            $this->assertSame('Nama Kustom', $owner->name);
            $this->assertSame('cashier', $owner->role->value);
            $this->assertSame('inactive', $owner->status->value);

            $this->setSeederEnvironment(['MINE_OWNER_PASSWORD' => $secondPassword]);

            $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner->refresh();
            $this->assertNotSame($hashBefore, (string) $owner->getRawOriginal('password'));
            $this->assertTrue(Hash::check($secondPassword, $owner->password));
            $this->assertSame('Nama Kustom', $owner->name);
            $this->assertSame('cashier', $owner->role->value);
            $this->assertSame('inactive', $owner->status->value);
        } finally {
            $this->clearSeederEnvironment();
        }
    }

    public function test_setting_seeder_only_fills_missing_or_empty_keys(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $this->artisan('db:seed', ['--class' => SettingSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame('MinePOS', $this->setting('cafe_name'));

        Setting::set('cafe_name', 'Kafe Kustom');
        Setting::set('receipt_title', '');
        DB::table('app_settings')->where('key', 'qris_name')->delete();

        $this->artisan('db:seed', ['--class' => SettingSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame('Kafe Kustom', $this->setting('cafe_name'));
        $this->assertSame('MinePOS', $this->setting('receipt_title'));
        $this->assertSame('MinePOS', $this->setting('qris_name'));
        $this->assertSame(count(SettingSeeder::DEFAULTS), DB::table('app_settings')->count());
    }

    #[DataProvider('serverProfiles')]
    public function test_android_seeder_refuses_to_run_on_non_android_profiles(string $profile): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();
        $this->useProfile($profile);

        $this->assertSeederFails(
            fn () => $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true]),
            'AndroidSeeder is restricted to the android profile',
        );

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('app_settings')->count());
    }

    public function test_android_seeder_creates_one_auto_login_owner_without_demo_data(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();
        $this->useProfile('android');

        $this->setSeederEnvironment([
            'ANDROID_OWNER_NAME' => 'Tablet Owner',
            'ANDROID_OWNER_EMAIL' => 'tablet@example.com',
        ]);

        try {
            $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner = User::where('email', 'tablet@example.com')->firstOrFail();
            $this->assertSame('Tablet Owner', $owner->name);
            $this->assertSame('admin', $owner->role->value);
            $this->assertFalse($owner->must_change_password);
            $this->assertFalse(
                Hash::check('password', $owner->password),
                'AndroidSeeder tidak boleh memakai password default.',
            );

            $this->assertSame('MinePOS', $this->setting('receipt_title'));
            $this->assertSame(0, DB::table('menus')->count());
            $this->assertSame(0, DB::table('orders')->count());
            $this->assertSame(0, DB::table('ingredients')->count());
            $this->assertSame(0, DB::table('ingredient_batches')->count());

            $hashBefore = (string) $owner->getRawOriginal('password');

            $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $this->assertSame(1, DB::table('users')->count());
            $this->assertSame(6, DB::table('app_settings')->count());
            $this->assertSame(
                $hashBefore,
                (string) DB::table('users')->where('email', 'tablet@example.com')->value('password'),
            );
        } finally {
            $this->clearSeederEnvironment();
        }
    }

    public function test_android_seeder_preserves_existing_owner_and_settings_on_rerun(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();
        $this->useProfile('android');

        $this->setSeederEnvironment([
            'ANDROID_OWNER_NAME' => 'Tablet Owner',
            'ANDROID_OWNER_EMAIL' => 'tablet@example.com',
        ]);

        try {
            $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner = User::where('email', 'tablet@example.com')->firstOrFail();
            $hashBefore = (string) $owner->getRawOriginal('password');

            Setting::set('cafe_name', 'Kafe Kustom');

            DB::table('users')->where('id', $owner->getKey())->update([
                'name' => 'Nama Kustom',
                'role' => 'cashier',
                'status' => 'inactive',
                'must_change_password' => true,
            ]);

            $this->setSeederEnvironment(['ANDROID_OWNER_NAME' => 'Nama Baru Dari Env']);

            $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner->refresh();

            $this->assertSame('Nama Kustom', $owner->name);
            $this->assertSame('cashier', $owner->role->value);
            $this->assertSame('inactive', $owner->status->value);
            $this->assertTrue($owner->must_change_password);
            $this->assertSame($hashBefore, (string) $owner->getRawOriginal('password'));
            $this->assertSame('Kafe Kustom', $this->setting('cafe_name'));
            $this->assertSame(1, DB::table('users')->count());
            $this->assertSame(6, DB::table('app_settings')->count());

            $newPassword = 'Android-Owner-Pass-2026!';
            $this->setSeederEnvironment(['ANDROID_OWNER_PASSWORD' => $newPassword]);

            $this->artisan('db:seed', ['--class' => AndroidSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $owner->refresh();
            $this->assertTrue(Hash::check($newPassword, $owner->password));
            $this->assertSame('Nama Kustom', $owner->name);
        } finally {
            $this->clearSeederEnvironment();
        }
    }

    public function test_user_seeder_uses_constant_demo_password_and_is_idempotent(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();
        $this->clearSeederEnvironment();

        $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame('password', UserSeeder::DEFAULT_PASSWORD);
        $this->assertSame(4, User::count());

        $demoEmails = [
            'admin@minepos.com',
            'kasir@minepos.com',
            'siti@minepos.com',
            'budi@minepos.com',
        ];

        foreach ($demoEmails as $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->assertTrue(
                Hash::check(UserSeeder::DEFAULT_PASSWORD, $user->password),
                "Akun demo {$email} harus bisa login dengan password konstan.",
            );
            $this->assertSame('active', $user->status->value);
            $this->assertFalse($user->must_change_password);
        }

        $hashesBefore = DB::table('users')
            ->whereIn('email', $demoEmails)
            ->orderBy('email')
            ->pluck('password', 'email')
            ->all();

        $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(4, User::count());
        $this->assertSame(
            $hashesBefore,
            DB::table('users')
                ->whereIn('email', $demoEmails)
                ->orderBy('email')
                ->pluck('password', 'email')
                ->all(),
            'UserSeeder yang dijalankan ulang tidak boleh menghasilkan hash baru untuk password yang sama.',
        );

        // Akun demo lama dengan hash acak harus direset ke password konstan
        // saat UserSeeder dijalankan ulang.
        DB::table('users')
            ->where('email', 'admin@minepos.com')
            ->update(['password' => Hash::make('Old-Random-Demo-Pass-2026!')]);

        $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $admin = User::where('email', 'admin@minepos.com')->firstOrFail();
        $this->assertTrue(Hash::check(UserSeeder::DEFAULT_PASSWORD, $admin->password));
        $this->assertFalse(Hash::check('Old-Random-Demo-Pass-2026!', $admin->password));
        $this->assertSame(4, User::count());
    }

    public function test_user_seeder_uses_explicit_demo_password_override(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $firstOverride = 'SeedTest-Override-Pass-2026!';
        $secondOverride = 'SeedTest-Override-Pass-2027!';

        $this->setSeederEnvironment(['DEMO_PASSWORD' => $firstOverride]);

        try {
            $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $this->assertSame(4, User::count());

            foreach (User::all() as $user) {
                $this->assertTrue(Hash::check($firstOverride, $user->password));
                $this->assertFalse(Hash::check(UserSeeder::DEFAULT_PASSWORD, $user->password));
            }

            $hashesBefore = DB::table('users')->orderBy('email')->pluck('password', 'email')->all();

            $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $this->assertSame(
                $hashesBefore,
                DB::table('users')->orderBy('email')->pluck('password', 'email')->all(),
                'Override DEMO_PASSWORD yang sama tidak boleh menghasilkan hash baru.',
            );

            $this->setSeederEnvironment(['DEMO_PASSWORD' => $secondOverride]);

            $this->artisan('db:seed', ['--class' => UserSeeder::class, '--force' => true])
                ->assertExitCode(0);

            foreach (User::all() as $user) {
                $this->assertTrue(Hash::check($secondOverride, $user->password));
                $this->assertFalse(Hash::check($firstOverride, $user->password));
                $this->assertFalse(Hash::check(UserSeeder::DEFAULT_PASSWORD, $user->password));
            }
        } finally {
            $this->clearSeederEnvironmentKeys(['DEMO_PASSWORD']);
        }
    }

    public function test_demo_cafe_seeder_standalone_fallback_users_use_constant_demo_password(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();
        $this->clearSeederEnvironment();

        $this->artisan('db:seed', ['--class' => DemoCafeSeeder::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(2, User::count());

        $admin = User::where('email', 'admin@minepos.com')->firstOrFail();
        $this->assertSame('admin', $admin->role->value);
        $this->assertSame('active', $admin->status->value);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check(UserSeeder::DEFAULT_PASSWORD, $admin->password));
        $this->assertTrue(Hash::check('password', $admin->password));

        $kasir = User::where('email', 'kasir@minepos.com')->firstOrFail();
        $this->assertSame('cashier', $kasir->role->value);
        $this->assertSame('active', $kasir->status->value);
        $this->assertFalse($kasir->must_change_password);
        $this->assertTrue(Hash::check(UserSeeder::DEFAULT_PASSWORD, $kasir->password));
        $this->assertTrue(Hash::check('password', $kasir->password));

        $this->assertGreaterThan(0, DB::table('orders')->count());
    }

    public function test_demo_cafe_seeder_standalone_fallback_users_respect_demo_password_override(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $override = 'SeedTest-Fallback-Override-2026!';
        $this->setSeederEnvironment(['DEMO_PASSWORD' => $override]);

        try {
            $this->artisan('db:seed', ['--class' => DemoCafeSeeder::class, '--force' => true])
                ->assertExitCode(0);

            $this->assertSame(2, User::count());

            foreach ([
                'admin@minepos.com' => 'admin',
                'kasir@minepos.com' => 'cashier',
            ] as $email => $role) {
                $user = User::where('email', $email)->firstOrFail();
                $this->assertSame($role, $user->role->value);
                $this->assertSame('active', $user->status->value);
                $this->assertFalse($user->must_change_password);
                $this->assertTrue(Hash::check($override, $user->password));
                $this->assertFalse(Hash::check(UserSeeder::DEFAULT_PASSWORD, $user->password));
            }

            $this->assertGreaterThan(0, DB::table('orders')->count());
        } finally {
            $this->clearSeederEnvironmentKeys(['DEMO_PASSWORD']);
        }
    }

    public function test_seeders_do_not_inline_default_password_hashes_or_foreign_key_toggles(): void
    {
        // Demo password constants are centralized in UserSeeder::DEFAULT_PASSWORD;
        // seeders must never inline a hardcoded hash/credential pair or toggle
        // foreign keys, and production seeding never falls back to the demo default.
        $files = glob(database_path('seeders/*.php')) ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            foreach ([
                "Hash::make('password')",
                'Hash::make("password")',
                "'password' => 'password'",
                '"password" => "password"',
            ] as $needle) {
                $this->assertStringNotContainsString($needle, $source, basename($file));
            }
        }

        $demo = (string) file_get_contents(database_path('seeders/DemoCafeSeeder.php'));
        $this->assertStringNotContainsString('BCH-', $demo);
        $this->assertStringNotContainsString('disableForeignKeyConstraints', $demo);
        $this->assertStringNotContainsString('Str::password', $demo);

        $user = (string) file_get_contents(database_path('seeders/UserSeeder.php'));
        $this->assertStringNotContainsString('Str::password', $user);
    }

    private function setting(string $key): ?string
    {
        $value = DB::table('app_settings')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    private function assertSeederFails(callable $callback, string $expectedMessage): void
    {
        try {
            $callback();
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());

            return;
        }

        $this->fail('Seeder seharusnya menolak dijalankan pada kondisi ini.');
    }

    /**
     * @param  array<string, string>  $values
     */
    private function setSeederEnvironment(array $values): void
    {
        foreach ($values as $key => $value) {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    private function clearSeederEnvironment(): void
    {
        $this->clearSeederEnvironmentKeys([
            'MINE_OWNER_NAME', 'MINE_OWNER_EMAIL', 'MINE_OWNER_PASSWORD',
            'OWNER_NAME', 'OWNER_EMAIL', 'OWNER_PASSWORD', 'ADMIN_PASSWORD',
            'ANDROID_OWNER_NAME', 'ANDROID_OWNER_EMAIL', 'ANDROID_OWNER_PASSWORD',
            'DEMO_PASSWORD',
        ]);
    }

    /**
     * @param  list<string>  $keys
     */
    private function clearSeederEnvironmentKeys(array $keys): void
    {
        foreach ($keys as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serverProfiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
        ];
    }
}
