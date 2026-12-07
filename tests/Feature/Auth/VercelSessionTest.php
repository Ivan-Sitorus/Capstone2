<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Auth\Concerns\ReadsConfigFiles;
use Tests\TestCase;

/**
 * Kontrak P3-10: session default per profil dan tidak ada session database
 * di Vercel. Test memuat config/session.php langsung dengan environment
 * terkontrol sehingga APP_PROFILE dan SESSION_DRIVER dari phpunit.xml tidak
 * menutupi nilai default yang sedang diuji.
 */
class VercelSessionTest extends TestCase
{
    use ReadsConfigFiles;
    use RefreshDatabase;

    public function test_vercel_defaults_to_encrypted_secure_cookie_sessions(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
        ]);

        $this->assertSame('cookie', $session['driver']);
        $this->assertSame(30, $session['lifetime']);
        $this->assertTrue($session['encrypt']);
        $this->assertTrue($session['secure']);
        $this->assertFalse($session['expire_on_close']);
        $this->assertNull($session['connection']);
    }

    public function test_vps_defaults_to_database_sessions(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vps',
        ]);

        $this->assertSame('database', $session['driver']);
        $this->assertSame(30, $session['lifetime']);
        $this->assertTrue($session['encrypt']);
        $this->assertTrue($session['secure']);
        $this->assertFalse($session['expire_on_close']);
        $this->assertSame('sessions', $session['table']);
    }

    public function test_android_defaults_to_long_lived_database_sessions(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
        ]);

        $this->assertSame('database', $session['driver']);
        $this->assertSame(720, $session['lifetime']);
        $this->assertTrue($session['encrypt']);
        $this->assertFalse($session['secure']);
        $this->assertFalse($session['expire_on_close']);
        $this->assertSame('sessions', $session['table']);
    }

    public function test_testing_defaults_to_array_sessions(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'testing',
        ]);

        $this->assertSame('array', $session['driver']);
        $this->assertSame(120, $session['lifetime']);
        $this->assertFalse($session['encrypt']);
        $this->assertFalse($session['secure']);
        $this->assertFalse($session['expire_on_close']);
    }

    public function test_explicit_env_overrides_win_over_profile_defaults(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
            'SESSION_DRIVER' => 'database',
            'SESSION_LIFETIME' => '45',
            'SESSION_ENCRYPT' => 'false',
            'SESSION_SECURE_COOKIE' => 'false',
            'SESSION_EXPIRE_ON_CLOSE' => 'true',
        ]);

        $this->assertSame('database', $session['driver']);
        $this->assertSame(45, $session['lifetime']);
        $this->assertFalse($session['encrypt']);
        $this->assertFalse($session['secure']);
        $this->assertTrue($session['expire_on_close']);
    }

    public function test_vercel_cookie_session_does_not_write_to_the_sessions_table(): void
    {
        config([
            'session.driver' => 'cookie',
            'session.lifetime' => 30,
            'session.expire_on_close' => false,
            'session.encrypt' => true,
            'session.secure' => true,
            'session.connection' => null,
        ]);

        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');

        Route::middleware('web')->get('/__p310/vercel-session', function (Request $request) {
            $request->session()->put('probe', 'ok');

            return response()->json([
                'driver' => config('session.driver'),
            ]);
        });

        $this->get('/__p310/vercel-session')
            ->assertOk()
            ->assertJson(['driver' => 'cookie']);

        $this->assertSame(0, DB::table('sessions')->count());
    }
}
