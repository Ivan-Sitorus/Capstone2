<?php

namespace Tests\Feature\Android;

use App\Support\AndroidBootstrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P7-03: Android first boot must land on the cashier dashboard with a usable
 * local database. The probes run in child processes so APP_PROFILE=android is
 * applied before routes and config are loaded, matching the packaged app.
 */
class AndroidBootstrapTest extends TestCase
{
    use RefreshDatabase;

    public function test_android_first_boot_renders_the_dashboard_and_seeds_once(): void
    {
        $probe = $this->probe('android_first_boot_probe.php', 'first-boot');

        $this->assertSame('/kasir/dasbor', $probe['start_url']);
        $this->assertSame(200, $probe['first']['status']);
        $this->assertNull($probe['first']['location']);
        $this->assertSame('Cashier/Dashboard', $probe['first']['component']);
        $this->assertSame(200, $probe['second']['status']);
        $this->assertSame('Cashier/Dashboard', $probe['second']['component']);

        $first = $probe['counts_after_first'];
        $second = $probe['counts_after_second'];

        $this->assertSame(1, $first['users'], 'Exactly one auto-login owner must exist.');
        $this->assertSame('owner@minepos.local', $first['owner_email']);
        $this->assertSame('admin', $first['owner_role']);
        $this->assertSame('active', $first['owner_status']);
        $this->assertSame(0, (int) $first['owner_must_change_password'], 'Owner must not be sent to a password screen.');

        $this->assertSame(9, $first['app_settings'], 'Six settings + device_id + terminal claim + first-boot marker.');
        $this->assertContains('cafe_name', $first['setting_keys']);
        $this->assertContains('receipt_title', $first['setting_keys']);
        $this->assertContains('receipt_whatsapp_template', $first['setting_keys']);
        $this->assertSame(AndroidBootstrap::MARKER_VERSION, $first['bootstrap_marker']);

        $this->assertIsArray($first['terminal']);
        $this->assertSame('T01', $first['terminal']['terminal_code']);
        $this->assertSame('android', $first['terminal']['profile']);
        $this->assertNull($first['terminal']['session_id']);
        $this->assertSame($first['device_id'], $first['terminal']['device_id']);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            (string) $first['device_id'],
        );

        $this->assertSame($first, $second, 'A second launch must not duplicate owner, settings, or terminal rows.');
    }

    public function test_android_failed_owner_redirects_to_auth_unavailable_not_a_login_page(): void
    {
        $probe = $this->probe('android_first_boot_probe.php', 'inactive-owner');

        $this->assertSame(302, $probe['dashboard']['status']);
        $this->assertSame(
            '/kasir/autentikasi-tidak-tersedia',
            parse_url((string) $probe['dashboard']['location'], PHP_URL_PATH),
            'Auto-login failure must use the registered Android fallback route.',
        );
        $this->assertStringNotContainsString('/kasir/login', (string) $probe['dashboard']['location']);

        $this->assertSame(503, $probe['fallback']['status']);
        $this->assertStringContainsString('Sesi pemilik perangkat Android tidak tersedia', $probe['fallback']['body']);
        $this->assertStringNotContainsString('/kasir/login', $probe['fallback']['body']);
        $this->assertStringNotContainsString('<form', strtolower($probe['fallback']['body']));

        $this->assertSame(1, $probe['counts']['users']);
        $this->assertSame(0, $probe['counts']['app_settings'], 'Bootstrap must not run when auto-login fails.');
    }

    #[DataProvider('startUrlCases')]
    public function test_start_url_precedence(string $profile, ?string $override, string $expected): void
    {
        $env = [
            'APP_ENV' => 'testing',
            'APP_PROFILE' => $profile,
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'NATIVEPHP_START_URL' => $override ?? false,
        ];

        $process = new Process([PHP_BINARY, 'tests/Feature/Android/fixtures/start_url_probe.php'], base_path(), $env, null, 120);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame($expected, $process->getOutput());
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function startUrlCases(): array
    {
        return [
            'android profile default' => ['android', null, '/kasir/dasbor'],
            'vps keeps web root' => ['vps', null, '/'],
            'vercel keeps web root' => ['vercel', null, '/'],
            'explicit override wins on android' => ['android', '/kasir/pesanan-aktif', '/kasir/pesanan-aktif'],
            'explicit override wins on vps' => ['vps', '/custom', '/custom'],
        ];
    }

    public function test_bootstrap_is_a_no_op_for_server_profiles(): void
    {
        config(['profiles.active' => 'vps']);

        $this->assertFalse(AndroidBootstrap::ensure());
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('app_settings')->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function probe(string $fixture, string $mode): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Android/fixtures/'.$fixture, $mode],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'APP_PROFILE' => 'android',
                'APP_DEBUG' => 'false',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'NATIVEPHP_START_URL' => false,
            ],
            null,
            120,
        );

        $process->run();

        $output = $process->getOutput();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$output);

        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }
}
