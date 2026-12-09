<?php

namespace Tests\Feature\Vercel;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P6-07b: Vercel mengakhiri TLS di edge lalu meneruskan request ke container
 * lewat HTTP privat. Profil `vercel` harus tetap menghasilkan URL https tanpa
 * mempercayai proxy mana pun (TRUSTED_PROXIES kosong), karena wildcard proxy
 * membuat X-Forwarded-For dapat dipalsukan dan rate limit IP dapat dilewati.
 *
 * Probe berjalan di proses terpisah: pemaksaan skema terjadi saat service
 * provider boot, jadi aplikasi harus benar-benar boot dengan APP_PROFILE yang
 * diuji. Request probe sengaja http dan membawa X-Forwarded-* palsu.
 */
final class UrlSchemeTest extends TestCase
{
    public function test_vercel_profile_forces_https_route_without_trusted_proxies(): void
    {
        $result = $this->probe([
            'APP_PROFILE' => 'vercel',
            'APP_URL' => 'https://example.test',
            'ASSET_URL' => '',
            'TRUSTED_PROXIES' => '',
        ]);

        $this->assertSame('vercel', $result['profile']);
        $this->assertSame(200, $result['status']);
        $this->assertFalse($result['request_secure'], 'Probe request must arrive over http.');
        $this->assertSame('https://example.test/kasir/login', $result['login_route']);
    }

    public function test_vercel_profile_forces_https_assets_and_signed_urls(): void
    {
        $result = $this->probe([
            'APP_PROFILE' => 'vercel',
            'APP_URL' => 'https://example.test',
            // Asset URL sengaja kosong: skema aset harus ikut dipaksa, bukan
            // hanya benar karena ASSET_URL https.
            'ASSET_URL' => '',
            'TRUSTED_PROXIES' => '',
        ]);

        $this->assertSame('https://example.test/build/app.js', $result['asset']);
        $this->assertStringStartsWith('https://example.test/kasir/login?', $result['signed_url']);
    }

    public function test_empty_trusted_proxies_ignores_spoofed_forwarded_headers(): void
    {
        $result = $this->probe([
            'APP_PROFILE' => 'vercel',
            'APP_URL' => 'https://example.test',
            'ASSET_URL' => '',
            'TRUSTED_PROXIES' => '',
        ]);

        // Probe mengirim X-Forwarded-For: 203.0.113.9 dan
        // X-Forwarded-Proto: https. Dengan daftar proxy kosong keduanya harus
        // diabaikan: IP tetap peer langsung dan request tetap http, tetapi URL
        // yang dihasilkan tetap https karena dipaksa profil.
        $this->assertSame([], $result['trusted_proxies']);
        $this->assertSame('127.0.0.1', $result['request_ip']);
        $this->assertSame('http', $result['request_scheme']);
        $this->assertStringStartsWith('https://', $result['login_route']);
    }

    public function test_vps_profile_keeps_http_urls_when_app_url_is_http(): void
    {
        $result = $this->probe([
            'APP_PROFILE' => 'vps',
            'APP_URL' => 'http://localhost:8080',
            'ASSET_URL' => '',
            'TRUSTED_PROXIES' => '',
        ]);

        $this->assertSame('vps', $result['profile']);
        $this->assertSame('http://localhost:8080/kasir/login', $result['login_route']);
        $this->assertSame('http://localhost:8080/build/app.js', $result['asset']);
        $this->assertStringStartsWith('http://localhost:8080/kasir/login?', $result['signed_url']);
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{
     *     profile: mixed,
     *     status: int,
     *     request_scheme: string,
     *     request_secure: bool,
     *     request_ip: string|null,
     *     trusted_proxies: list<string>|null,
     *     login_route: string,
     *     asset: string,
     *     signed_url: string
     * }
     */
    private function probe(array $environment): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Vercel/fixtures/url_scheme_probe.php'],
            base_path(),
            $this->cleanEnvironment($environment),
            null,
            120,
        );

        $process->run();

        $output = trim($process->getOutput());
        $error = trim($process->getErrorOutput());

        $this->assertSame(0, $process->getExitCode(), $error.PHP_EOL.$output);

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);

        foreach ([
            'profile',
            'status',
            'request_scheme',
            'request_secure',
            'request_ip',
            'trusted_proxies',
            'login_route',
            'asset',
            'signed_url',
        ] as $key) {
            $this->assertArrayHasKey($key, $result);
        }

        return $result;
    }

    /**
     * Start from a controlled environment so `.env`, `.env.testing`, or the
     * parent PHPUnit process cannot leak a different profile/proxy value into
     * the probe. False removes a variable for Symfony Process.
     *
     * @param  array<string, string>  $environment
     * @return array<string, string|false>
     */
    private function cleanEnvironment(array $environment): array
    {
        return array_merge([
            'APP_ENV' => 'testing',
            'APP_PROFILE' => false,
            'APP_URL' => false,
            'ASSET_URL' => false,
            'TRUSTED_PROXIES' => false,
        ], $environment);
    }
}
