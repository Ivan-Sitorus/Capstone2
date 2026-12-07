<?php

namespace Tests\Feature\Auth;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Tests\Feature\Auth\Concerns\ReadsConfigFiles;
use Tests\TestCase;

/**
 * Kontrak P9-03: cookie/session produksi harus secure + encrypted, lifetime
 * mengikuti profil, dan rotasi APP_KEY memutus payload lama.
 *
 * Test ini memuat config/session.php dengan environment terkontrol, sehingga
 * nilai default profil tidak tertutup oleh SESSION_DRIVER=array dari
 * phpunit.xml atau oleh .env lokal.
 */
class SessionSecurityTest extends TestCase
{
    use ReadsConfigFiles;

    public function test_vps_and_vercel_sessions_are_secure_encrypted_and_short_lived(): void
    {
        foreach (['vps', 'vercel'] as $profile) {
            $session = $this->loadConfigFile('session.php', [
                'APP_ENV' => 'production',
                'APP_PROFILE' => $profile,
            ]);

            $this->assertTrue($session['secure'], "Profil {$profile} wajib memakai cookie secure.");
            $this->assertTrue($session['encrypt'], "Profil {$profile} wajib mengenkripsi session.");
            $this->assertSame(30, $session['lifetime'], "Profil {$profile} wajib memakai lifetime 30 menit.");
            $this->assertTrue($session['http_only'], "Profil {$profile} wajib HttpOnly.");
            $this->assertSame('lax', $session['same_site'], "Profil {$profile} wajib SameSite=lax.");
            $this->assertFalse($session['expire_on_close'], "Profil {$profile} tidak boleh expire_on_close.");
            $this->assertFalse($session['partitioned'], "Profil {$profile} tidak memakai partitioned cookie.");
        }
    }

    public function test_android_keeps_encrypted_sessions_without_secure_transport(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'android',
        ]);

        // Android dilayani lewat HTTP lokal; D8 menerima risiko transport ini.
        $this->assertFalse($session['secure']);
        $this->assertTrue($session['encrypt'], 'Payload session Android tetap wajib terenkripsi.');
        $this->assertSame(720, $session['lifetime']);
        $this->assertTrue($session['http_only']);
        $this->assertSame('lax', $session['same_site']);
        $this->assertFalse($session['expire_on_close']);
    }

    public function test_testing_is_the_only_profile_without_encryption_or_secure_cookie(): void
    {
        $session = $this->loadConfigFile('session.php', [
            'APP_ENV' => 'testing',
        ]);

        $this->assertSame('array', $session['driver']);
        $this->assertSame(120, $session['lifetime']);
        $this->assertFalse($session['secure']);
        $this->assertFalse($session['encrypt']);
        $this->assertTrue($session['http_only']);
        $this->assertSame('lax', $session['same_site']);
        $this->assertFalse($session['expire_on_close']);
    }

    public function test_session_lifetime_matrix_matches_the_plan(): void
    {
        $expected = [
            'vps' => 30,
            'vercel' => 30,
            'android' => 720,
        ];

        foreach ($expected as $profile => $minutes) {
            $session = $this->loadConfigFile('session.php', [
                'APP_ENV' => 'production',
                'APP_PROFILE' => $profile,
            ]);

            $this->assertSame($minutes, $session['lifetime'], "Lifetime profil {$profile} tidak sesuai plan.");
        }
    }

    public function test_app_key_rotation_makes_old_encrypted_payloads_unreadable(): void
    {
        $oldKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $payload = $oldKey->encryptString(json_encode(['user_id' => 1, 'session' => 'lama'], JSON_THROW_ON_ERROR));

        $newKey = new Encrypter(random_bytes(32), 'AES-256-CBC');

        $this->expectException(DecryptException::class);

        $newKey->decryptString($payload);
    }

    public function test_trusted_proxies_are_explicit_and_never_a_wildcard(): void
    {
        $source = file_get_contents(base_path('bootstrap/app.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("env('TRUSTED_PROXIES'", $source);
        $this->assertStringNotContainsString("trustProxies(at: '*')", $source);
        $this->assertStringNotContainsString('trustProxies(at: "*")', $source);
    }
}
