<?php

namespace Tests\Feature\Profile;

use App\Http\Middleware\VerifyCronSecret;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CronRouteTest extends TestCase
{
    /**
     * Nilai uji, bukan kredensial nyata. CRON_SECRET produksi tidak pernah
     * disimpan di repo.
     */
    private const SECRET = 'p3-11-probe-secret-not-a-real-credential';

    /**
     * Hanya VPS yang punya worker + scheduler. Vercel tidak mendaftarkan
     * endpoint cron internal karena capability queue/scheduler false.
     *
     * @return array<string, array{string}>
     */
    public static function serverProfiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function queueProfiles(): array
    {
        return [
            'vps' => ['vps'],
        ];
    }

    #[DataProvider('queueProfiles')]
    public function test_vps_production_registers_both_internal_cron_routes(string $profile): void
    {
        $routes = $this->cronRoutes($this->routeList($profile, 'production'));

        $this->assertCount(2, $routes, "Hanya dua route cron internal yang boleh terdaftar di [{$profile}].");

        $this->assertArrayHasKey(
            'api/internal/cron/queue',
            $routes,
            "Route queue internal harus terdaftar di production [{$profile}].",
        );
        $this->assertArrayHasKey(
            'api/internal/cron/schedule',
            $routes,
            "Route schedule internal harus terdaftar di production [{$profile}].",
        );

        $this->assertSame('internal.cron.queue', $routes['api/internal/cron/queue']['name']);
        $this->assertSame('internal.cron.schedule', $routes['api/internal/cron/schedule']['name']);

        foreach ($routes as $uri => $route) {
            $method = (string) ($route['method'] ?? '');

            // Cron eksternal mengirim GET; POST disediakan untuk pemanggilan manual.
            $this->assertStringContainsString('GET', $method, "Route [{$uri}] harus menerima GET.");
            $this->assertStringContainsString('POST', $method, "Route [{$uri}] harus menerima POST.");

            $middleware = (array) ($route['middleware'] ?? []);

            $this->assertContains(
                VerifyCronSecret::class,
                $middleware,
                "Route [{$uri}] harus memakai VerifyCronSecret.",
            );
        }
    }

    #[DataProvider('serverProfiles')]
    public function test_internal_cron_routes_are_absent_outside_production(string $profile): void
    {
        $routes = $this->routeList($profile, 'testing');

        $this->assertNoInternalCronRoutes(
            $routes,
            "Route cron internal tidak boleh aktif pada [{$profile}/testing].",
        );
    }

    public function test_vercel_production_does_not_register_internal_cron_routes(): void
    {
        $routes = $this->routeList('vercel', 'production');

        // Vercel hanya punya service web + mining: tidak ada worker queue dan
        // tidak ada schedule:run, jadi endpoint cron internalnya harus absen.
        $this->assertNoInternalCronRoutes(
            $routes,
            'Vercel production tidak boleh mendaftarkan endpoint cron internal tanpa queue worker/scheduler.',
        );
    }

    public function test_vercel_preview_does_not_register_internal_cron_routes(): void
    {
        $routes = $this->routeList('vercel', 'production', ['VERCEL_ENV' => 'preview']);

        $this->assertNoInternalCronRoutes(
            $routes,
            'Preview Vercel tidak boleh mengekspos endpoint cron internal.',
        );
    }

    public function test_android_never_registers_internal_cron_routes(): void
    {
        $routes = $this->routeList('android', 'production');

        $this->assertNoInternalCronRoutes(
            $routes,
            'Android production tidak boleh mendaftarkan endpoint cron internal.',
        );

        $probe = $this->probe('android', self::SECRET, migrate: false);

        $this->assertNotEmpty($probe['results']);

        foreach ($probe['results'] as $result) {
            $this->assertSame(
                404,
                $result['status'],
                "Android harus 404 untuk {$result['method']} {$result['uri']} ({$result['name']}).",
            );
        }
    }

    #[DataProvider('queueProfiles')]
    public function test_missing_wrong_and_correct_cron_secret(string $profile): void
    {
        $probe = $this->probe($profile, self::SECRET, migrate: true);
        $results = $this->resultsByName($probe['results']);

        $expected = [
            'missing' => 401,
            'wrong-header' => 401,
            'wrong-bearer' => 401,
            'correct-header-schedule' => 200,
            'correct-bearer-schedule' => 200,
            'correct-header-queue' => 200,
            'correct-header-schedule-post' => 200,
        ];

        foreach ($expected as $name => $status) {
            $this->assertArrayHasKey($name, $results, "Probe [{$name}] tidak dijalankan.");
            $this->assertSame(
                $status,
                $results[$name]['status'],
                "Status [{$name}] pada [{$profile}] tidak sesuai: ".$this->describe($results[$name]),
            );
        }

        $this->assertStringNotContainsString(self::SECRET, $probe['output']);
    }

    public function test_internal_cron_fails_closed_when_cron_secret_is_unset(): void
    {
        $probe = $this->probe('vps', null, migrate: false);

        $this->assertNotEmpty($probe['results']);

        foreach ($probe['results'] as $result) {
            $this->assertSame(
                401,
                $result['status'],
                "CRON_SECRET kosong harus membuat [{$result['name']}] 401, bukan "
                    .$result['status'].': '.$this->describe($result),
            );
        }
    }

    public function test_cron_secret_is_never_logged(): void
    {
        $logPath = tempnam(sys_get_temp_dir(), 'minepos-cron-log-');

        $this->assertIsString($logPath);

        try {
            $probe = $this->probe('vps', self::SECRET, migrate: false, extraEnv: [
                'CRON_PROBE_LOG' => $logPath,
                'CRON_PROBE_CASES' => 'rejected',
            ]);

            $log = is_file($logPath) ? (string) file_get_contents($logPath) : '';

            $this->assertStringContainsString(
                'Cron request rejected.',
                $log,
                'Middleware harus mencatat penolakan tanpa menyertakan nilai secret.',
            );
            $this->assertStringNotContainsString(self::SECRET, $log);
            $this->assertStringNotContainsString('wrong-'.self::SECRET, $log);
            $this->assertStringNotContainsString('Authorization', $log);
            $this->assertStringNotContainsString('X-Cron-Secret', $log);

            $this->assertStringNotContainsString(self::SECRET, $probe['output']);
            $this->assertStringNotContainsString('wrong-'.self::SECRET, $probe['output']);
        } finally {
            if (is_string($logPath) && is_file($logPath)) {
                @unlink($logPath);
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function cronRoutes(array $routes): array
    {
        $indexed = [];

        foreach ($routes as $route) {
            $uri = ltrim((string) ($route['uri'] ?? ''), '/');

            if (in_array($uri, ['api/internal/cron/queue', 'api/internal/cron/schedule'], true)) {
                $indexed[$uri] = $route;
            }
        }

        return $indexed;
    }

    /**
     * @param  list<array<string, mixed>>  $routes
     */
    private function assertNoInternalCronRoutes(array $routes, string $message): void
    {
        foreach ($routes as $route) {
            $uri = ltrim((string) ($route['uri'] ?? ''), '/');

            $this->assertFalse(
                str_starts_with($uri, 'api/internal/cron'),
                $message.' Ditemukan URI ['.$uri.'].',
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function routeList(string $profile, string $environment, array $extraEnv = []): array
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'route:list', '--json', '--no-ansi'],
            base_path(),
            $this->childEnvironment($profile, $environment, $extraEnv),
            null,
            120,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $routes = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($routes);
        $this->assertNotEmpty($routes);

        return $routes;
    }

    /**
     * @return array{results: list<array<string, mixed>>, output: string}
     */
    private function probe(
        string $profile,
        ?string $secret,
        bool $migrate,
        array $extraEnv = [],
    ): array {
        $environment = $this->childEnvironment($profile, 'production', $extraEnv);

        $environment['CRON_PROBE_SECRET'] = self::SECRET;
        $environment['CRON_PROBE_MIGRATE'] = $migrate ? '1' : '0';
        $environment['CRON_SECRET'] = $secret ?? '';

        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Profile/fixtures/cron_route_probe.php'],
            base_path(),
            $environment,
            null,
            180,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($results);
        $this->assertTrue(array_is_list($results));

        return ['results' => $results, 'output' => $output];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return array<string, array<string, mixed>>
     */
    private function resultsByName(array $results): array
    {
        $indexed = [];

        foreach ($results as $result) {
            if (is_string($result['name'] ?? null)) {
                $indexed[$result['name']] = $result;
            }
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function describe(array $result): string
    {
        return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '(tidak dapat di-encode)';
    }

    /**
     * Seperti childEnvironment di AndroidRouteCutTest: proses terpisah supaya
     * route benar-benar dimuat dengan APP_ENV/APP_PROFILE yang diminta.
     *
     * @return array<string, string>
     */
    private function childEnvironment(string $profile, string $environment, array $extraEnv = []): array
    {
        return $extraEnv + [
            'APP_ENV' => $environment,
            'APP_PROFILE' => $profile,
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'VERCEL_ENV' => '',
            'CRON_SECRET' => '',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_FOREIGN_KEYS' => 'true',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'database',
            'SESSION_DRIVER' => 'array',
            'FILESYSTEM_DISK' => 'local',
            'LOG_CHANNEL' => 'stderr',
            'TELESCOPE_ENABLED' => 'false',
            'PULSE_ENABLED' => 'false',
            'NIGHTWATCH_ENABLED' => 'false',
        ];
    }
}
