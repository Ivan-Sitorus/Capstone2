<?php

namespace Tests\Feature\Android;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P7-04b: the Android profile must not expose any export download surface.
 * `exports = false` means the route must be absent (404), not merely guarded
 * with a 403. The Filament framework route is registered globally by the
 * actions package, so the panel provider removes it before the route table is
 * served. Signed URLs are generated in the parent (vps) process because after
 * the cut Android cannot generate a URL for a route that no longer exists.
 */
class AndroidExportCutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private const CUT_RESPONSE_KEYS = [
        'signed admin export',
        'unsigned admin export',
        'filament framework export',
        'customer web',
        'customer api',
        'mining run',
        'user management',
        'qr table',
        'receipt settings',
        'admin login',
        'admin password reset',
    ];

    public function test_android_route_table_has_no_export_or_filament_auth_routes(): void
    {
        $routes = $this->routeList('android');
        $names = array_values(array_filter(array_column($routes, 'name')));

        foreach ([
            'filament.admin.exports.download',
            'filament.exports.download',
            'filament.admin.auth.login',
            'filament.admin.auth.password-reset.request',
            'filament.admin.auth.password-reset.reset',
        ] as $name) {
            $this->assertNotContains($name, $names, "Route [{$name}] must not be registered on Android.");
        }

        foreach ($routes as $route) {
            $uri = ltrim((string) $route['uri'], '/');

            $this->assertFalse(
                str_contains($uri, 'exports'),
                "URI [{$uri}] must not be registered on Android.",
            );
        }
    }

    public function test_android_export_downloads_and_cut_surfaces_return_not_found(): void
    {
        $publicId = (string) Str::ulid();

        $signedUrl = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(10),
            ['reportExport' => $publicId],
            absolute: false,
        );

        $this->assertStringContainsString('signature=', $signedUrl);

        $probe = $this->probe($signedUrl, $publicId);

        $this->assertSame('android', $probe['profile']);
        $this->assertSame(200, $probe['results']['session_warmup']['status'], 'The owner must be authenticated before probing.');
        $this->assertSame(200, $probe['results']['admin dashboard']['status'], 'Removing the login route must not break the auto-logged-in panel.');

        foreach (self::CUT_RESPONSE_KEYS as $key) {
            $this->assertArrayHasKey($key, $probe['results'], "Probe did not run [{$key}].");
            $this->assertSame(
                404,
                $probe['results'][$key]['status'],
                "[{$key}] must be 404 on Android, never 403 or 200.",
            );
        }

        $this->assertSame([], $this->exportRouteNames($probe['route_names']));
        $this->assertSame([], $this->filamentAuthRouteNames($probe['route_names']));
    }

    public function test_vps_keeps_both_export_download_routes(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.exports.download'),
            'The app-level export download route must stay registered on vps.',
        );
        $this->assertTrue(
            Route::has('filament.exports.download'),
            'The Filament framework export download route must stay registered on vps.',
        );

        $appExport = Route::getRoutes()->getByName('filament.admin.exports.download');

        $this->assertNotNull($appExport);
        $this->assertContains(
            'profile.capability:exports',
            $appExport->gatherMiddleware(),
            'The app-level export route must keep the exports capability gate.',
        );

        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);

        Storage::fake('exports');
        Storage::disk('exports')->put('vps-probe.xlsx', 'xlsx');

        $export = ReportExport::query()->forceCreate([
            'user_id' => $admin->getKey(),
            'report_type' => 'sales',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'status' => ReportExportStatus::Completed->value,
            'rows' => 1,
            'disk' => 'exports',
            'path' => 'vps-probe.xlsx',
            'finished_at' => now(),
            'expires_at' => now()->addDay(),
            'public_id' => (string) Str::ulid(),
        ]);

        $url = URL::temporarySignedRoute(
            'filament.admin.exports.download',
            now()->addMinutes(10),
            ['reportExport' => $export->public_id],
            absolute: false,
        );

        $this->actingAs($admin, 'admin')
            ->get($url)
            ->assertOk()
            ->assertDownload('vps-probe.xlsx');
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function exportRouteNames(array $names): array
    {
        return array_values(array_filter(
            $names,
            static fn (string $name): bool => str_contains($name, 'exports.download'),
        ));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function filamentAuthRouteNames(array $names): array
    {
        return array_values(array_filter(
            $names,
            static fn (string $name): bool => $name === 'filament.admin.auth.login'
                || str_starts_with($name, 'filament.admin.auth.password-reset.'),
        ));
    }

    /**
     * @return array{profile: string, owner_id: int, route_names: list<string>, results: array<string, array{method: string, uri: string, status: int, location: ?string, set_cookies: array<string, string>}>}
     */
    private function probe(string $signedUrl, string $publicId): array
    {
        $process = new Process(
            [PHP_BINARY, 'tests/Feature/Android/fixtures/export_and_cut_probe.php', $signedUrl, $publicId],
            base_path(),
            $this->childEnvironment('android'),
            null,
            180,
        );

        $process->run();

        $output = $process->getOutput();
        $error = $process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $error.$output);

        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function routeList(string $profile): array
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'route:list', '--json'],
            base_path(),
            $this->childEnvironment($profile),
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
     * @return array<string, string>
     */
    private function childEnvironment(string $profile): array
    {
        return [
            'APP_ENV' => 'testing',
            'APP_PROFILE' => $profile,
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }
}
