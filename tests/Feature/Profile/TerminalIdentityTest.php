<?php

namespace Tests\Feature\Profile;

use App\Support\TerminalIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TerminalIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['profiles.terminal.code' => null]);
    }

    public function test_terminal_code_defaults_per_profile(): void
    {
        $expected = [
            'vps' => 'VPS-01',
            'vercel' => 'WEB',
            'android' => 'T01',
        ];

        foreach ($expected as $profile => $code) {
            config(['profiles.active' => $profile]);

            $this->assertSame(
                $code,
                TerminalIdentity::code(),
                "Profile [{$profile}] must default to terminal code [{$code}].",
            );
        }
    }

    public function test_pos_terminal_code_env_override_wins_over_profile_default(): void
    {
        $result = $this->probe([
            'APP_ENV' => 'testing',
            'APP_PROFILE' => 'android',
            'POS_TERMINAL_CODE' => 'T09',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ]);

        $this->assertSame('android', $result['profile']);
        $this->assertSame('T09', $result['terminal_code']);
    }

    public function test_pos_terminal_code_absent_uses_profile_default_in_real_bootstrap(): void
    {
        $result = $this->probe([
            'APP_ENV' => 'testing',
            'APP_PROFILE' => 'vercel',
            'POS_TERMINAL_CODE' => false,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ]);

        $this->assertSame('vercel', $result['profile']);
        $this->assertSame('WEB', $result['terminal_code']);
    }

    #[DataProvider('invalidCodes')]
    public function test_invalid_terminal_code_is_rejected_with_actionable_message(string $code): void
    {
        config(['profiles.terminal.code' => $code]);

        try {
            TerminalIdentity::code();
            $this->fail('Expected invalid terminal code to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('POS_TERMINAL_CODE', $exception->getMessage());
            $this->assertStringContainsString('16', $exception->getMessage());
            $this->assertStringContainsString('T01', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCodes(): array
    {
        return [
            'lowercase' => ['t01'],
            'too long' => ['T0123456789ABCDEFG'],
            'space' => ['T 01'],
            'dot' => ['T01.A'],
            'leading dash' => ['-T01'],
        ];
    }

    public function test_android_device_id_is_a_stable_uuid_stored_in_app_settings(): void
    {
        config(['profiles.active' => 'android']);

        $first = TerminalIdentity::deviceId();
        $second = TerminalIdentity::deviceId();

        $this->assertIsString($first);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
            $first,
        );
        $this->assertSame($first, $second);

        $this->assertSame(
            1,
            DB::table('app_settings')->where('key', TerminalIdentity::DEVICE_ID_KEY)->count(),
        );
        $this->assertSame(
            $first,
            DB::table('app_settings')->where('key', TerminalIdentity::DEVICE_ID_KEY)->value('value'),
        );
    }

    public function test_device_id_is_stable_across_profile_switches(): void
    {
        config(['profiles.active' => 'android']);
        $androidDeviceId = TerminalIdentity::deviceId();

        config(['profiles.active' => 'vps']);
        $this->assertNull(TerminalIdentity::deviceId());

        config(['profiles.active' => 'vercel']);
        $this->assertNull(TerminalIdentity::deviceId());

        config(['profiles.active' => 'android']);
        $this->assertSame($androidDeviceId, TerminalIdentity::deviceId());
    }

    public function test_server_profiles_do_not_create_device_id_setting(): void
    {
        foreach (['vps', 'vercel'] as $profile) {
            config(['profiles.active' => $profile]);

            $this->assertNull(TerminalIdentity::deviceId());
        }

        $this->assertDatabaseCount('app_settings', 0);
    }

    public function test_invalid_stored_device_id_is_rejected_not_replaced(): void
    {
        config(['profiles.active' => 'android']);

        DB::table('app_settings')->insert([
            'key' => TerminalIdentity::DEVICE_ID_KEY,
            'value' => 'not-a-uuid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            TerminalIdentity::deviceId();
            $this->fail('Expected an invalid stored device_id to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(TerminalIdentity::DEVICE_ID_KEY, $exception->getMessage());
            $this->assertStringContainsString('UUID v4', $exception->getMessage());
        }

        $this->assertSame(
            'not-a-uuid',
            DB::table('app_settings')->where('key', TerminalIdentity::DEVICE_ID_KEY)->value('value'),
        );
    }

    public function test_no_terminals_table_or_source_references(): void
    {
        $this->assertFalse(Schema::hasTable('terminals'));

        $matches = [];

        foreach ([base_path('app'), base_path('database/migrations')] as $root) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $contents = file_get_contents($file->getPathname());

                if (is_string($contents) && preg_match('/\bterminals\b/i', $contents) === 1) {
                    $matches[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $matches, 'No application or migration source may reference a terminals table.');
    }

    /**
     * @param  array<string, string|false>  $environment
     * @return array{profile: string, terminal_code: string}
     */
    private function probe(array $environment): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/terminal_identity_probe.php'],
            base_path(),
            $environment,
            null,
            60,
        );

        $process->run();

        $output = trim($process->getOutput());
        $error = trim($process->getErrorOutput());

        $this->assertSame(0, $process->getExitCode(), $error.PHP_EOL.$output);

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('profile', $result);
        $this->assertArrayHasKey('terminal_code', $result);

        return $result;
    }
}
