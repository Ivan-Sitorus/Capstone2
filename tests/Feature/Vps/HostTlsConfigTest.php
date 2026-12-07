<?php

namespace Tests\Feature\Vps;

use PHPUnit\Framework\TestCase;

/**
 * Static contract for the host-level TLS reverse proxy (P5-04).
 *
 * Docker and Caddy are not available in CI, so this test validates the
 * configuration structure and the compose/service contract. It does not claim
 * that a certificate was issued or that a live VPS was reached.
 */
class HostTlsConfigTest extends TestCase
{
    private function caddyfile(): string
    {
        $path = $this->projectPath('docker/host/Caddyfile');

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function compose(): string
    {
        $path = $this->projectPath('docker-compose.vps.yml');

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function projectPath(string $relative): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    public function test_host_caddyfile_terminates_tls_and_proxies_to_loopback_app_port(): void
    {
        $caddy = $this->caddyfile();

        $this->assertStringContainsString(
            'reverse_proxy 127.0.0.1:{$MINEPOS_APP_PORT:8080}',
            $caddy,
            'The host proxy must forward decrypted traffic to the loopback publish.',
        );
        $this->assertStringNotContainsString('php_server', $caddy);
        $this->assertStringNotContainsString('root * /app/public', $caddy);
        $this->assertStringNotContainsString('tls internal', $caddy);
    }

    public function test_host_caddyfile_redirects_plain_http_to_https(): void
    {
        $caddy = $this->caddyfile();

        $this->assertMatchesRegularExpression(
            '/^http:\/\/\{\$MINEPOS_DOMAIN:pos\.example\.com\}\s*\{/m',
            $caddy,
        );
        $this->assertStringContainsString('redir https://{host}{uri} 308', $caddy);
    }

    public function test_host_caddyfile_sends_hsts_and_security_headers(): void
    {
        $caddy = $this->caddyfile();

        $this->assertStringContainsString(
            'Strict-Transport-Security "max-age=31536000; includeSubDomains"',
            $caddy,
        );
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $caddy);
        $this->assertStringContainsString('X-Frame-Options "SAMEORIGIN"', $caddy);
        $this->assertStringContainsString('Referrer-Policy "strict-origin-when-cross-origin"', $caddy);
        $this->assertStringContainsString('Permissions-Policy "camera=(self)', $caddy);
        $this->assertMatchesRegularExpression('/^\s*-Server\s*$/m', $caddy);
    }

    public function test_host_caddyfile_trusts_only_loopback_upstream_proxies(): void
    {
        $caddy = $this->caddyfile();

        $this->assertStringContainsString('trusted_proxies static 127.0.0.1/32 ::1/128', $caddy);
        $this->assertStringNotContainsString('trusted_proxies static *', $caddy);
    }

    public function test_root_caddyfile_remains_the_vercel_app_config_not_host_tls(): void
    {
        $root = (string) file_get_contents($this->projectPath('Caddyfile'));

        $this->assertStringContainsString('php_server', $root);
        $this->assertStringNotContainsString('reverse_proxy', $root);
        $this->assertStringNotContainsString('trusted_proxies', $root);
    }

    public function test_compose_keeps_tls_out_of_the_app_container(): void
    {
        $app = $this->serviceBlock('app');

        $this->assertStringContainsString(
            "'127.0.0.1:\${MINEPOS_APP_PORT:-8080}:80'",
            $app,
            'The app may only publish plain HTTP on loopback.',
        );
        $this->assertStringNotContainsString('443', $app);
        $this->assertDoesNotMatchRegularExpression('/^\s+tls\s/m', $app);
        $this->assertStringNotContainsString('docker/host', $app);
        $this->assertStringNotContainsString('caddy', strtolower($app));
    }

    public function test_compose_app_env_sets_trusted_proxies_secure_cookie_and_up_healthcheck(): void
    {
        $env = $this->topLevelBlock('x-vps-app-env');
        $app = $this->serviceBlock('app');

        $this->assertMatchesRegularExpression('/^\s+TRUSTED_PROXIES:\s+\S+$/m', $env);
        $this->assertStringContainsString('127.0.0.1,::1,172.28.0.1', $env);
        $this->assertStringContainsString("SESSION_SECURE_COOKIE: 'true'", $env);
        $this->assertStringContainsString('https://pos.example.com', $env);

        $this->assertStringContainsString('http://localhost:80/up', $app);
    }

    public function test_compose_network_gateway_matches_trusted_proxy_contract(): void
    {
        $networks = $this->topLevelBlock('networks');

        $this->assertStringContainsString("subnet: '172.28.0.0/24'", $networks);
        $this->assertStringContainsString("gateway: '172.28.0.1'", $networks);
        $this->assertStringContainsString('172.28.0.1', $this->topLevelBlock('x-vps-app-env'));
        $this->assertFileExists($this->projectPath('docker/host/README.md'));
    }

    public function test_compose_exposes_optional_host_proxy_profile(): void
    {
        $caddy = $this->serviceBlock('caddy');

        $this->assertMatchesRegularExpression('/^\s+profiles:\s*$/m', $caddy);
        $this->assertMatchesRegularExpression('/^\s+- host-proxy\s*$/m', $caddy);
        $this->assertMatchesRegularExpression('/^\s+network_mode: host\s*$/m', $caddy);
        $this->assertStringContainsString(
            './docker/host/Caddyfile:/etc/caddy/Caddyfile:ro',
            $caddy,
        );
        $this->assertStringContainsString('MINEPOS_APP_PORT', $caddy);
        $this->assertStringContainsString('caddy-data:/data', $caddy);
        $this->assertStringContainsString('caddy-config:/config', $caddy);
        $this->assertStringContainsString('condition: service_healthy', $caddy);

        $volumes = $this->topLevelBlock('volumes');
        $this->assertStringContainsString('caddy-data:', $volumes);
        $this->assertStringContainsString('caddy-config:', $volumes);
    }

    public function test_host_readme_documents_manual_tls_and_validation_steps(): void
    {
        $readme = (string) file_get_contents($this->projectPath('docker/host/README.md'));

        $this->assertStringContainsString('caddy validate', $readme);
        $this->assertStringContainsString('curl', $readme);
        $this->assertStringContainsString('openssl s_client', $readme);
        $this->assertStringContainsString('TRUSTED_PROXIES', $readme);
        $this->assertStringContainsString('--profile host-proxy', $readme);
        $this->assertStringContainsString('set-cookie', strtolower($readme));
    }

    public function test_host_caddyfile_blocks_are_balanced(): void
    {
        $contents = $this->caddyfile();

        // Remove comments, quoted values, and Caddy placeholders (`{$ENV}`,
        // `{host}`, `{uri}`) before counting structural braces.
        $contents = (string) preg_replace('/^\s*#.*$/m', '', $contents);
        $contents = (string) preg_replace('/\{[^}\s]+\}/', '', $contents);
        $contents = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '', $contents);

        $this->assertSame(
            substr_count($contents, '{'),
            substr_count($contents, '}'),
            'Caddyfile has unbalanced blocks.',
        );
    }

    /**
     * Return a 4-space-indented compose service body, excluding the next
     * service, so assertions cannot accidentally match a different service.
     */
    private function serviceBlock(string $service): string
    {
        $lines = preg_split('/\R/', $this->compose()) ?: [];
        $capturing = false;
        $block = [];

        foreach ($lines as $line) {
            if (! $capturing) {
                if (preg_match('/^ {4}'.preg_quote($service, '/').':\s*$/', $line) === 1) {
                    $capturing = true;
                }

                continue;
            }

            if ($line !== '' && ! str_starts_with($line, ' ')) {
                break;
            }

            if (preg_match('/^ {4}[A-Za-z0-9_.-]+:\s*$/', $line) === 1) {
                break;
            }

            $block[] = $line;
        }

        $this->assertNotSame([], $block, "Compose service [{$service}] was not found.");

        return implode("\n", $block);
    }

    /**
     * Return a top-level compose mapping body (for example x-vps-app-env).
     */
    private function topLevelBlock(string $key): string
    {
        $lines = preg_split('/\R/', $this->compose()) ?: [];
        $capturing = false;
        $block = [];

        $header = '/^'.preg_quote($key, '/').':(?:\s+&[A-Za-z0-9_.-]+)?\s*$/';

        foreach ($lines as $line) {
            if (! $capturing) {
                if (preg_match($header, $line) === 1) {
                    $capturing = true;
                }

                continue;
            }

            if ($line !== '' && ! str_starts_with($line, ' ')) {
                break;
            }

            $block[] = $line;
        }

        $this->assertNotSame([], $block, "Compose block [{$key}] was not found.");

        return implode("\n", $block);
    }
}
