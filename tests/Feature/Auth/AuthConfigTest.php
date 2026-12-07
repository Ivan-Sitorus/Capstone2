<?php

namespace Tests\Feature\Auth;

use App\Listeners\InvalidateSessionsOnPasswordReset;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Auth\Concerns\ReadsConfigFiles;
use Tests\TestCase;

/**
 * Kontrak P3-10 untuk config/auth.php: android_owner tetap ada, throttle
 * password broker dapat di-override, rate limiter Vercel menunjuk ke store
 * database + tabel rate_limits (bukan cache array), dan hook invalidasi sesi
 * tetap terdaftar.
 */
class AuthConfigTest extends TestCase
{
    use ReadsConfigFiles;
    use RefreshDatabase;

    public function test_android_owner_config_is_preserved(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
        ]);

        $this->assertSame([
            'name' => 'Pemilik MinePOS',
            'email' => 'owner@minepos.local',
        ], $auth['android_owner']);
    }

    public function test_android_owner_env_overrides_are_preserved(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
            'ANDROID_OWNER_NAME' => 'Tablet Owner',
            'ANDROID_OWNER_EMAIL' => 'tablet-owner@example.test',
        ]);

        $this->assertSame('Tablet Owner', $auth['android_owner']['name']);
        $this->assertSame('tablet-owner@example.test', $auth['android_owner']['email']);
    }

    public function test_password_broker_throttle_defaults_and_env_overrides(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'testing',
        ]);

        $this->assertSame(60, $auth['passwords']['users']['throttle']);
        $this->assertSame(60, $auth['passwords']['users']['expire']);
        $this->assertSame('password_reset_tokens', $auth['passwords']['users']['table']);
        $this->assertSame(200000, $auth['timebox_duration']);

        $overridden = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vps',
            'AUTH_PASSWORD_THROTTLE' => '120',
            'AUTH_PASSWORD_EXPIRE' => '90',
            'AUTH_TIMEBOX_DURATION' => '150000',
        ]);

        $this->assertSame(120, $overridden['passwords']['users']['throttle']);
        $this->assertSame(90, $overridden['passwords']['users']['expire']);
        $this->assertSame(150000, $overridden['timebox_duration']);
    }

    public function test_vercel_rate_limiter_contract_uses_database_and_rate_limits_table(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
        ]);

        $this->assertSame('database', $auth['rate_limiter']['store']);
        $this->assertSame('rate_limits', $auth['rate_limiter']['table']);
        $this->assertNotSame('array', $auth['rate_limiter']['store']);
        $this->assertTrue(Schema::hasTable('rate_limits'));
    }

    public function test_rate_limiter_env_override_can_select_an_explicit_store(): void
    {
        $auth = $this->loadConfigFile('auth.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
            'RATE_LIMIT_STORE' => 'file',
            'RATE_LIMIT_TABLE' => 'custom_rate_limits',
        ]);

        $this->assertSame('file', $auth['rate_limiter']['store']);
        $this->assertSame('custom_rate_limits', $auth['rate_limiter']['table']);
    }

    public function test_password_reset_session_invalidation_hook_is_registered(): void
    {
        $listeners = Event::getRawListeners()[PasswordReset::class] ?? [];

        $this->assertContains(InvalidateSessionsOnPasswordReset::class, $listeners);
    }
}
