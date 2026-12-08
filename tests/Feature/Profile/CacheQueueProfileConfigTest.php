<?php

namespace Tests\Feature\Profile;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P1-13: cache/queue defaults must follow the active deployment profile while
 * `config/session.php` stays untouched.
 *
 * The probe boots no framework: it loads the config files directly with a
 * controlled environment, so the repository `.env` cannot mask the profile
 * defaults. The runtime assertions at the end pin the still-SQLite default
 * connection after the libsql factory scoping fix (94c3845).
 */
final class CacheQueueProfileConfigTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function profileDefaults(): array
    {
        return [
            'vps' => ['vps', 'database', 'database', 'sqlite'],
            'vercel' => ['vercel', 'array', 'database', 'sqlite'],
            'android' => ['android', 'database', 'sync', 'sqlite'],
        ];
    }

    /**
     * @return array<string, array{string, string, int, bool, bool, bool}>
     */
    public static function sessionDefaults(): array
    {
        return [
            // profile, driver, lifetime, expire_on_close, encrypt, secure
            'vps' => ['vps', 'database', 30, false, true, true],
            'vercel' => ['vercel', 'cookie', 30, false, true, true],
            'android' => ['android', 'database', 720, false, true, false],
        ];
    }

    #[DataProvider('profileDefaults')]
    public function test_profile_defaults_resolve_without_env_overrides(
        string $profile,
        string $cacheStore,
        string $queueConnection,
        string $queueDatabase,
    ): void {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => $profile,
        ]);

        $this->assertSame($profile, $resolved['profile']);
        $this->assertSame($cacheStore, $resolved['cache']['default']);
        $this->assertSame($cacheStore, $resolved['cache']['driver']);
        $this->assertSame($queueConnection, $resolved['queue']['default']);
        $this->assertSame($queueConnection, $resolved['queue']['driver']);
        $this->assertSame($queueDatabase, $resolved['queue']['database_connection']);

        // The libsql connection name must exist for every profile without
        // changing the default SQLite connection.
        $this->assertContains('sqlite', $resolved['database_connections']);
        $this->assertContains('libsql', $resolved['database_connections']);
        $this->assertSame('sqlite', $resolved['database_default']);
    }

    #[DataProvider('sessionDefaults')]
    public function test_session_config_is_unchanged_per_profile(
        string $profile,
        string $driver,
        int $lifetime,
        bool $expireOnClose,
        bool $encrypt,
        bool $secure,
    ): void {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => $profile,
        ]);

        $this->assertSame([
            'driver' => $driver,
            'lifetime' => $lifetime,
            'expire_on_close' => $expireOnClose,
            'encrypt' => $encrypt,
            'secure' => $secure,
            'connection' => null,
            'table' => 'sessions',
        ], $resolved['session']);
    }

    public function test_testing_environment_has_array_cache_and_sync_queue_defaults(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'testing',
        ]);

        $this->assertSame('vps', $resolved['profile']);
        $this->assertSame('array', $resolved['cache']['default']);
        $this->assertSame('array', $resolved['cache']['driver']);
        $this->assertSame('sync', $resolved['queue']['default']);
        $this->assertSame('sync', $resolved['queue']['driver']);
        $this->assertSame([
            'driver' => 'array',
            'lifetime' => 120,
            'expire_on_close' => false,
            'encrypt' => false,
            'secure' => false,
            'connection' => null,
            'table' => 'sessions',
        ], $resolved['session']);
    }

    public function test_vps_env_overrides_stay_driven_by_env(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vps',
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'sync',
            'DB_CACHE_CONNECTION' => 'libsql',
            'DB_QUEUE_CONNECTION' => 'libsql',
        ]);

        $this->assertSame('file', $resolved['cache']['default']);
        $this->assertSame('file', $resolved['cache']['driver']);
        $this->assertSame('sync', $resolved['queue']['default']);
        $this->assertSame('sync', $resolved['queue']['driver']);
        $this->assertSame('libsql', $resolved['cache']['database_connection']);
        $this->assertSame('libsql', $resolved['queue']['database_connection']);
    }

    public function test_vercel_never_resolves_database_cache_even_if_env_requests_it(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
            'CACHE_STORE' => 'database',
            'DB_CACHE_CONNECTION' => 'sqlite',
        ]);

        $this->assertNotSame('database', $resolved['cache']['default']);
        $this->assertSame('array', $resolved['cache']['default']);
        $this->assertSame('array', $resolved['cache']['driver']);
    }

    public function test_vercel_keeps_database_queue_and_accepts_libsql_connection_override(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
            'QUEUE_CONNECTION' => 'database',
            'DB_QUEUE_CONNECTION' => 'libsql',
        ]);

        $this->assertSame('database', $resolved['queue']['default']);
        $this->assertSame('database', $resolved['queue']['driver']);
        $this->assertSame('libsql', $resolved['queue']['database_connection']);
    }

    public function test_android_queue_is_always_sync_even_if_env_requests_database(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
            'QUEUE_CONNECTION' => 'database',
        ]);

        $this->assertSame('sync', $resolved['queue']['default']);
        $this->assertSame('sync', $resolved['queue']['driver']);
    }

    public function test_android_cache_env_override_uses_file_store_offline(): void
    {
        $resolved = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
            'CACHE_STORE' => 'file',
        ]);

        $this->assertSame('file', $resolved['cache']['default']);
        $this->assertSame('file', $resolved['cache']['driver']);
    }

    public function test_session_config_does_not_depend_on_cache_or_queue_env(): void
    {
        $baseline = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
        ]);

        $withCacheAndQueueOverrides = $this->probe([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'database',
            'DB_CACHE_CONNECTION' => 'libsql',
            'DB_QUEUE_CONNECTION' => 'libsql',
        ]);

        $this->assertSame($baseline['session'], $withCacheAndQueueOverrides['session']);
    }

    public function test_runtime_libsql_connection_is_scoped_and_sqlite_stays_default(): void
    {
        $this->assertSame('libsql', config('database.connections.libsql.driver'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame('sqlite', DB::connection('sqlite')->getDriverName());
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{
     *     profile: string,
     *     database_default: string,
     *     database_connections: list<string>,
     *     cache: array{default: mixed, driver: mixed, database_connection: mixed},
     *     queue: array{default: mixed, driver: mixed, database_connection: mixed},
     *     session: array{driver: mixed, lifetime: mixed, expire_on_close: mixed, encrypt: mixed, secure: mixed, connection: mixed, table: mixed}
     * }
     */
    private function probe(array $environment): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/cache_queue_config_probe.php'],
            base_path(),
            $this->cleanEnvironment($environment),
            null,
            60,
        );

        $process->run();

        $output = trim($process->getOutput());
        $error = trim($process->getErrorOutput());

        $this->assertSame(0, $process->getExitCode(), $error.PHP_EOL.$output);

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);

        foreach (['profile', 'database_default', 'database_connections', 'cache', 'queue', 'session'] as $key) {
            $this->assertArrayHasKey($key, $result);
        }

        return $result;
    }

    /**
     * Start from a clean environment so local `.env` values or the PHPUnit
     * bootstrap cannot leak into the probe. False removes a variable for
     * Symfony Process.
     *
     * @param  array<string, string>  $environment
     * @return array<string, string|false>
     */
    private function cleanEnvironment(array $environment): array
    {
        return array_merge([
            'APP_ENV' => false,
            'APP_PROFILE' => false,
            'CACHE_STORE' => false,
            'QUEUE_CONNECTION' => false,
            'DB_CACHE_CONNECTION' => false,
            'DB_QUEUE_CONNECTION' => false,
            'DB_CONNECTION' => false,
            'DB_DATABASE' => false,
            'SESSION_DRIVER' => false,
            'SESSION_LIFETIME' => false,
            'SESSION_EXPIRE_ON_CLOSE' => false,
            'SESSION_ENCRYPT' => false,
            'SESSION_SECURE_COOKIE' => false,
            'SESSION_CONNECTION' => false,
            'SESSION_TABLE' => false,
        ], $environment);
    }
}
