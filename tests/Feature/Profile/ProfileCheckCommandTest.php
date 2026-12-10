<?php

namespace Tests\Feature\Profile;

use App\Profiles\ProfileManager;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileCheckCommandTest extends TestCase
{
    #[DataProvider('consistentProfiles')]
    public function test_consistent_profile_exits_zero(string $profile): void
    {
        $this->activateProfile($profile);
        $this->configureRuntime($profile);

        $exitCode = Artisan::call('profile:check', ['--profile' => $profile]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Profil target: '.$profile, $output);
        $this->assertStringContainsString('Hasil: KONSISTEN', $output);

        if ($profile === 'android') {
            $this->assertStringContainsString('Route cut Android: 0 dari 17 nama route', $output);
            $this->assertStringContainsString('0 URI /pelanggan, /struk-pesanan, atau /api/pesanan', $output);
            $this->assertStringContainsString('Scheduler: capability false', $output);
        }

        if ($profile === 'vercel') {
            $this->assertStringContainsString('Session: [cookie]', $output);
            $this->assertStringContainsString('Cache: [array]', $output);
            $this->assertStringContainsString('Database: connection [libsql]', $output);
            $this->assertStringContainsString('Queue: [database]', $output);
            $this->assertStringContainsString('Scheduler: capability false', $output);
        }

        if ($profile === 'vps') {
            $this->assertStringContainsString('Database: connection [sqlite]', $output);
            $this->assertStringContainsString('Queue: [database]', $output);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function consistentProfiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
            'android' => ['android'],
        ];
    }

    public function test_profile_override_evaluates_routes_with_the_target_profile(): void
    {
        // Runtime aktif vps, tetapi pemeriksaan target android. Route harus
        // dimuat di proses terpisah dengan APP_PROFILE=android.
        $this->activateProfile('vps');
        $this->configureRuntime('android');

        $exitCode = Artisan::call('profile:check', ['--profile' => 'android']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Profil aktif : vps', $output);
        $this->assertStringContainsString('Profil target: android (override --profile)', $output);
        $this->assertStringContainsString('Route cut Android: 0 dari 17 nama route', $output);
        $this->assertStringContainsString('Route android:', $output);
    }

    public function test_invalid_profile_override_is_rejected(): void
    {
        $exitCode = Artisan::call('profile:check', ['--profile' => 'invalid']);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Nilai --profile [invalid] tidak valid', $output);
        $this->assertStringContainsString('--profile=vps', $output);
    }

    public function test_invalid_active_profile_is_rejected(): void
    {
        config(['profiles.active' => 'VPS']);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Nilai APP_PROFILE [VPS] tidak valid', $output);
        $this->assertStringContainsString('vps, vercel, android', $output);
    }

    public function test_missing_profile_defaults_to_vps_in_testing(): void
    {
        config(['profiles.active' => null]);
        $this->configureRuntime('vps');

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('default vps hanya berlaku di local/testing', $output);
        $this->assertStringContainsString('Profil target: vps', $output);
    }

    public function test_missing_app_profile_in_production_is_rejected(): void
    {
        $this->app['env'] = 'production';
        config(['profiles.active' => null]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('APP_PROFILE wajib diisi', $output);
    }

    public function test_config_and_env_profile_disagreement_is_rejected(): void
    {
        $previous = getenv('APP_PROFILE');

        putenv('APP_PROFILE=vercel');
        $_ENV['APP_PROFILE'] = 'vercel';
        $_SERVER['APP_PROFILE'] = 'vercel';

        try {
            $this->activateProfile('vps');
            $this->configureRuntime('vps');

            $exitCode = Artisan::call('profile:check');
            $output = Artisan::output();
        } finally {
            if ($previous === false) {
                putenv('APP_PROFILE');
                unset($_ENV['APP_PROFILE'], $_SERVER['APP_PROFILE']);
            } else {
                putenv('APP_PROFILE='.$previous);
                $_ENV['APP_PROFILE'] = $previous;
                $_SERVER['APP_PROFILE'] = $previous;
            }
        }

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('APP_PROFILE [vercel] tidak sama dengan config(profiles.active) [vps]', $output);
    }

    public function test_missing_capability_key_is_rejected(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');

        $matrix = config('profiles.profiles');
        unset($matrix['vps']['capabilities']['receipt']);
        config(['profiles.profiles' => $matrix]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('missing: [receipt]', $output);
        $this->assertStringContainsString('ProfileManager gagal boot', $output);
    }

    public function test_unknown_capability_key_is_rejected(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');

        $matrix = config('profiles.profiles');
        $matrix['vps']['capabilities']['prophet'] = true;
        config(['profiles.profiles' => $matrix]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Unknown: [prophet]', $output);
    }

    public function test_non_boolean_capability_is_rejected(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');

        $matrix = config('profiles.profiles');
        $matrix['vps']['capabilities']['receipt'] = 'true';
        config(['profiles.profiles' => $matrix]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Capability [vps.receipt] must be a boolean', $output);
    }

    public function test_android_with_customer_capability_is_rejected(): void
    {
        $this->activateProfile('android');
        $this->configureRuntime('android');

        $matrix = config('profiles.profiles');
        $matrix['android']['capabilities']['customer_web'] = true;
        $matrix['android']['capabilities']['customer_api'] = true;
        $matrix['android']['capabilities']['receipt'] = true;
        config(['profiles.profiles' => $matrix]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Capability [android.customer_web] = true, seharusnya false', $output);
        $this->assertStringContainsString('Capability [android.customer_api] = true, seharusnya false', $output);
        $this->assertStringContainsString('Capability [android.receipt] = true, seharusnya false', $output);
    }

    public function test_vercel_session_and_cache_mismatch_is_rejected(): void
    {
        $this->activateProfile('vercel');
        $this->configureRuntime('vercel');
        config([
            'session.driver' => 'database',
            'cache.default' => 'database',
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Session = [database], seharusnya [cookie]', $output);
        $this->assertStringContainsString('Cache = [database], seharusnya [array]', $output);
        $this->assertStringContainsString('SESSION_DRIVER=cookie', $output);
        $this->assertStringContainsString('CACHE_STORE=array', $output);
    }

    public function test_vercel_without_turso_credentials_is_rejected(): void
    {
        $this->activateProfile('vercel');
        $this->configureRuntime('vercel');
        config([
            'database.connections.libsql.url' => null,
            'database.connections.libsql.authToken' => null,
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Vercel/Turso tanpa TURSO_DATABASE_URL', $output);
        $this->assertStringContainsString('Vercel/Turso tanpa TURSO_AUTH_TOKEN', $output);
    }

    public function test_vps_without_sqlite_path_is_rejected(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');
        config(['database.connections.sqlite.database' => '']);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('tanpa path SQLite (DB_DATABASE kosong)', $output);
    }

    public function test_datamining_disk_is_rejected(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');
        config([
            'filesystems.disks.datamining' => [
                'driver' => 'local',
                'root' => storage_path('app/datamining'),
            ],
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Disk [datamining] tidak boleh ada', $output);
    }

    public function test_missing_p4_01_logical_disks_are_reported_without_failing(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');

        $disks = config('filesystems.disks');
        unset($disks['media'], $disks['private']);
        config([
            'filesystems.disks' => $disks,
            'filesystems.logical_disks.vps' => null,
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('[WARN] Storage:', $output);
        $this->assertStringContainsString('P4-01', $output);
    }

    public function test_storage_logical_mapping_must_have_only_the_three_logical_disks(): void
    {
        $this->activateProfile('vps');
        $this->configureRuntime('vps');
        config([
            'filesystems.logical_disks.vps' => [
                'media' => 'media',
                'private' => 'private',
                'exports' => 'exports',
                'charts' => 'exports',
            ],
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Storage logical_disks [vps] harus tepat media/private/exports', $output);
        $this->assertStringContainsString('unknown: [charts]', $output);
    }

    public function test_android_queue_driver_mismatch_is_rejected(): void
    {
        $this->activateProfile('android');
        $this->configureRuntime('android');
        config([
            'queue.default' => 'database',
            'queue.connections.database.driver' => 'database',
        ]);

        $exitCode = Artisan::call('profile:check');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Queue = [database], seharusnya [sync]', $output);
        $this->assertStringContainsString('Driver queue [database] = [database], seharusnya [sync]', $output);
    }

    private function activateProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }

    private function configureRuntime(string $profile): void
    {
        $values = match ($profile) {
            'vps' => [
                'database.default' => 'sqlite',
                'database.connections.sqlite.driver' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'session.driver' => 'database',
                'cache.default' => 'database',
                'cache.stores.database.driver' => 'database',
                'queue.default' => 'database',
                'queue.connections.database.driver' => 'database',
                'filesystems.default' => 'local',
                'filesystems.export_disk' => 'exports',
            ],
            'vercel' => [
                'database.default' => 'libsql',
                'database.connections.libsql.driver' => 'libsql',
                'database.connections.libsql.url' => 'libsql://profile-check.turso.io',
                'database.connections.libsql.authToken' => 'profile-check-token',
                'session.driver' => 'cookie',
                'cache.default' => 'array',
                'cache.stores.array.driver' => 'array',
                'queue.default' => 'database',
                'queue.connections.database.driver' => 'database',
                'filesystems.default' => 's3',
                'filesystems.export_disk' => 's3',
            ],
            'android' => [
                'database.default' => 'sqlite',
                'database.connections.sqlite.driver' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'session.driver' => 'database',
                'cache.default' => 'database',
                'cache.stores.database.driver' => 'database',
                'queue.default' => 'sync',
                'queue.connections.sync.driver' => 'sync',
                'filesystems.default' => 'local',
                'filesystems.export_disk' => 'exports',
            ],
        };

        config($values);
    }
}
