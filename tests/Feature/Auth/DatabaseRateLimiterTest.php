<?php

namespace Tests\Feature\Auth;

use App\Support\DatabaseRateLimiter;
use Illuminate\Cache\RateLimiter as LaravelRateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Auth\Concerns\ReadsConfigFiles;
use Tests\TestCase;

/**
 * Kontrak P3-10b: RateLimiter Vercel memakai tabel rate_limits (bukan cache
 * array per-request), dengan increment/attempt/reset/availableIn yang atomik,
 * reset kedaluwarsa, dan pemisahan scope.
 */
class DatabaseRateLimiterTest extends TestCase
{
    use ReadsConfigFiles;
    use RefreshDatabase;

    private const SCOPE = 'p3-10b';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_increment_hit_and_attempts_use_rate_limits_and_never_touch_cache(): void
    {
        // Mock ketat: setiap panggilan cache akan melempar BadMethodCallException.
        $cache = Mockery::mock(Repository::class);
        $limiter = $this->limiter($cache);

        $key = 'owner@example.test|127.0.0.1';

        $this->assertSame(0, $limiter->attempts($key));
        $this->assertSame(1, $limiter->increment($key, 60));
        $this->assertSame(3, $limiter->increment($key, 60, 2));
        $this->assertSame(4, $limiter->hit($key, 60));
        $this->assertSame(4, $limiter->attempts($key));
        $this->assertSame(1, $limiter->remaining($key, 5));

        $row = $this->row($key);

        $this->assertNotNull($row);
        $this->assertSame(4, (int) $row->attempts);
        $this->assertSame(self::SCOPE, $row->scope);
        $this->assertTrue(Carbon::parse($row->expires_at)->isFuture());
        $this->assertSame(1, DB::table('rate_limits')->where('scope', self::SCOPE)->count());
    }

    public function test_too_many_attempts_available_in_and_expiry_reset(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $limiter = $this->limiter();
        $key = 'expiry@example.test|127.0.0.1';

        for ($i = 1; $i <= 5; $i++) {
            $this->assertSame($i, $limiter->hit($key, 60));
        }

        $this->assertTrue($limiter->tooManyAttempts($key, 5));
        $this->assertFalse($limiter->tooManyAttempts($key, 6));
        $this->assertSame(0, $limiter->remaining($key, 5));
        $this->assertSame(60, $limiter->availableIn($key));

        // Satu detik setelah jendela berakhir baris lama dibersihkan lazy.
        Carbon::setTestNow('2026-12-07 10:01:01');

        $this->assertSame(0, $limiter->attempts($key));
        $this->assertFalse($limiter->tooManyAttempts($key, 5));
        $this->assertSame(0, $limiter->availableIn($key));
        $this->assertNull($this->row($key));

        // Hit berikutnya membuka jendela baru dari nol.
        $this->assertSame(1, $limiter->hit($key, 30));
        $this->assertSame(1, (int) $this->row($key)->attempts);
    }

    public function test_reset_attempts_and_clear_remove_the_counter(): void
    {
        $limiter = $this->limiter();
        $key = 'reset@example.test|127.0.0.1';

        $limiter->hit($key, 60);
        $limiter->hit($key, 60);

        $this->assertTrue($limiter->resetAttempts($key));
        $this->assertSame(0, $limiter->attempts($key));
        $this->assertNull($this->row($key));
        $this->assertFalse($limiter->resetAttempts($key));

        $limiter->hit($key, 60);
        $limiter->clear($key);

        $this->assertSame(0, $limiter->attempts($key));
        $this->assertNull($this->row($key));
    }

    public function test_attempt_runs_the_callback_only_while_under_the_limit(): void
    {
        $limiter = $this->limiter();
        $key = 'attempt@example.test|127.0.0.1';
        $runs = 0;

        $callback = function () use (&$runs): string {
            $runs++;

            return 'executed';
        };

        $this->assertSame('executed', $limiter->attempt($key, 2, $callback, 60));
        $this->assertSame('executed', $limiter->attempt($key, 2, $callback, 60));
        $this->assertFalse($limiter->attempt($key, 2, $callback, 60));

        $this->assertSame(2, $runs);
        $this->assertSame(2, $limiter->attempts($key));
        $this->assertTrue($limiter->tooManyAttempts($key, 2));
    }

    public function test_expired_rows_are_reused_with_a_fresh_window_and_cleaned_up(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $limiter = $this->limiter();
        $key = 'stale@example.test|127.0.0.1';

        $this->insertCounter($key, 99, Carbon::now()->subMinute());

        $this->assertSame(0, $limiter->attempts($key));
        $this->assertNull($this->row($key));

        $this->insertCounter($key, 42, Carbon::now()->subMinute());

        $this->assertSame(1, $limiter->increment($key, 120));

        $row = $this->row($key);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(
            Carbon::now()->addSeconds(120)->getTimestamp(),
            Carbon::parse($row->expires_at)->getTimestamp(),
        );

        $staleKey = 'stale-other@example.test|127.0.0.1';
        $this->insertCounter($staleKey, 5, Carbon::now()->subHour());

        $this->assertGreaterThanOrEqual(1, $limiter->cleanupExpired());
        $this->assertNull($this->row($staleKey));
        $this->assertNotNull($this->row($key));
    }

    public function test_available_in_is_zero_for_missing_and_expired_keys(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $limiter = $this->limiter();
        $key = 'missing@example.test|127.0.0.1';

        $this->assertSame(0, $limiter->availableIn($key));

        $this->insertCounter($key, 3, Carbon::now()->subSecond());

        $this->assertSame(0, $limiter->availableIn($key));
    }

    public function test_scopes_keep_identically_keyed_counters_isolated(): void
    {
        $auth = $this->limiter(scope: 'login');
        $recovery = $this->limiter(scope: 'recovery');
        $key = 'owner@example.test|127.0.0.1';

        $this->assertSame(1, $auth->hit($key, 60));
        $this->assertSame(1, $auth->attempts($key));
        $this->assertSame(0, $recovery->attempts($key));

        $this->assertSame(1, $recovery->hit($key, 60));
        $this->assertSame(2, DB::table('rate_limits')->where('key', $key)->count());
    }

    public function test_vercel_configuration_binds_the_database_rate_limiter_on_rate_limits(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
        ]);

        $this->assertSame('database', $auth['rate_limiter']['store']);
        $this->assertSame('rate_limits', $auth['rate_limiter']['table']);

        config(['auth.rate_limiter' => $auth['rate_limiter']]);
        app()->forgetInstance(LaravelRateLimiter::class);

        $limiter = app(LaravelRateLimiter::class);

        $this->assertInstanceOf(DatabaseRateLimiter::class, $limiter);

        $key = 'vercel@example.test|203.0.113.10';

        $this->assertSame(1, $limiter->hit($key, 60));
        $this->assertDatabaseHas('rate_limits', [
            'key' => $key,
            'scope' => 'default',
            'attempts' => 1,
        ]);
        $this->assertSame(0, DB::table('cache')->count());
    }

    #[DataProvider('productionProfiles')]
    public function test_production_profiles_are_database_backed_and_never_array(
        string $profile,
        bool $usesRateLimitsTable,
    ): void {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => $profile,
        ]);

        $this->assertSame('database', $auth['rate_limiter']['store']);
        $this->assertNotSame('array', $auth['rate_limiter']['store']);
        $this->assertSame($usesRateLimitsTable ? 'rate_limits' : 'cache', $auth['rate_limiter']['table']);

        config(['auth.rate_limiter' => $auth['rate_limiter']]);
        app()->forgetInstance(LaravelRateLimiter::class);

        $limiter = app(LaravelRateLimiter::class);
        $key = 'profile-'.$profile.'@example.test|198.51.100.7';

        if ($usesRateLimitsTable) {
            $this->assertInstanceOf(DatabaseRateLimiter::class, $limiter);
            $limiter->hit($key, 60);
            $this->assertDatabaseHas('rate_limits', ['key' => $key]);

            return;
        }

        // VPS/Android memakai cache database (tabel cache), bukan tabel
        // rate_limits dan bukan array per-request.
        $this->assertInstanceOf(LaravelRateLimiter::class, $limiter);
        $this->assertNotInstanceOf(DatabaseRateLimiter::class, $limiter);

        $limiter->hit($key, 60);

        $this->assertTrue(Cache::store('database')->has($key));
        $this->assertDatabaseMissing('rate_limits', ['key' => $key]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function productionProfiles(): array
    {
        return [
            'vps uses database cache' => ['vps', false],
            'vercel uses rate_limits' => ['vercel', true],
            'android uses database cache' => ['android', false],
        ];
    }

    private function limiter(?Repository $cache = null, string $scope = self::SCOPE): DatabaseRateLimiter
    {
        return new DatabaseRateLimiter(
            cache: $cache ?? Cache::store('array'),
            connection: DB::connection(),
            table: 'rate_limits',
            scope: $scope,
        );
    }

    private function row(string $key): ?object
    {
        return DB::table('rate_limits')
            ->where('key', $key)
            ->where('scope', self::SCOPE)
            ->first();
    }

    private function insertCounter(string $key, int $attempts, Carbon $expiresAt): void
    {
        DB::table('rate_limits')->insert([
            'key' => $key,
            'scope' => self::SCOPE,
            'attempts' => $attempts,
            'expires_at' => $expiresAt,
            'created_at' => Carbon::now()->subHour(),
            'updated_at' => Carbon::now()->subHour(),
        ]);
    }
}
