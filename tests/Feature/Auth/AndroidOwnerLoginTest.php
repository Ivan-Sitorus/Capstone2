<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Profiles\ProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kontrak P3-05: Android v1 tidak punya login/PIN aplikasi (D8).
 *
 * Semua route di bawah adalah route test yang hanya hidup selama test. Tidak
 * ada route produksi yang ditambah atau diubah.
 */
class AndroidOwnerLoginTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_EMAIL = 'owner@minepos.local';

    private const OWNER_NAME = 'Pemilik MinePOS';

    protected function setUp(): void
    {
        parent::setUp();

        $guards = static fn (Request $request) => response()->json([
            'web' => Auth::guard('web')->id(),
            'admin' => Auth::guard('admin')->id(),
            'session' => $request->session()->getId(),
        ]);

        Route::middleware('web')->get('/__android-owner/guards', $guards);
        Route::middleware(['web', 'auth:web'])->get('/__android-owner/web', fn () => response('web-ok'));
        Route::middleware(['web', 'auth:admin'])->get('/__android-owner/admin', fn () => response('admin-ok'));

        // Jalur health/cron tidak boleh bergantung pada sesi web meskipun
        // suatu saat route tersebut memakai group web.
        Route::middleware('web')->get('/health/__android-owner/guards', $guards);
        Route::middleware('web')->get('/cron/__android-owner/guards', $guards);

        Route::middleware('api')->get('/api/__android-owner/guards', fn () => response()->json([
            'web' => Auth::guard('web')->id(),
            'admin' => Auth::guard('admin')->id(),
            'has_session' => request()->hasSession(),
        ]));
    }

    public function test_android_web_request_auto_logs_in_the_owner_on_web_and_admin_guards(): void
    {
        $this->useProfile('android');

        $response = $this->getJson('/__android-owner/guards')->assertOk();

        $owner = User::query()->where('email', self::OWNER_EMAIL)->firstOrFail();

        $this->assertSame(self::OWNER_NAME, $owner->name);
        $this->assertSame(UserRole::Admin, $owner->role);
        $this->assertSame(UserStatus::Active, $owner->status);
        $this->assertFalse($owner->must_change_password);

        $response->assertJson([
            'web' => $owner->getKey(),
            'admin' => $owner->getKey(),
        ]);

        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertAuthenticatedAs($owner, 'admin');
    }

    public function test_android_owner_creation_uses_the_configured_identity(): void
    {
        config([
            'auth.android_owner.name' => 'Tablet Owner',
            'auth.android_owner.email' => 'tablet-owner@example.test',
        ]);
        $this->useProfile('android');

        $this->getJson('/__android-owner/guards')->assertOk();

        $this->assertDatabaseHas('users', [
            'name' => 'Tablet Owner',
            'email' => 'tablet-owner@example.test',
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
            'must_change_password' => false,
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_owner_is_reused_without_creating_another_user(): void
    {
        $owner = User::factory()->create([
            'email' => self::OWNER_EMAIL,
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);
        $this->useProfile('android');

        $this->getJson('/__android-owner/guards')
            ->assertOk()
            ->assertJson([
                'web' => $owner->getKey(),
                'admin' => $owner->getKey(),
            ]);

        $this->assertDatabaseCount('users', 1);
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_do_not_auto_login_or_create_the_owner(string $profile): void
    {
        $owner = User::factory()->create([
            'email' => self::OWNER_EMAIL,
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Active->value,
        ]);
        $this->useProfile($profile);

        $this->getJson('/__android-owner/guards')
            ->assertOk()
            ->assertJson([
                'web' => null,
                'admin' => null,
            ]);

        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('audit_events', ['event' => 'device.auto_login']);
    }

    public function test_android_web_auth_routes_do_not_require_a_login_page(): void
    {
        $this->useProfile('android');

        // Tidak ada request ke /kasir/login atau halaman login lain sebelum
        // route ber-middleware auth:web ini.
        $this->get('/__android-owner/web')->assertOk()->assertSee('web-ok');
    }

    public function test_android_admin_auth_routes_do_not_require_a_login_page(): void
    {
        $this->useProfile('android');

        $this->get('/__android-owner/admin')->assertOk()->assertSee('admin-ok');
    }

    public function test_api_requests_remain_guest_and_do_not_create_the_owner(): void
    {
        $this->useProfile('android');

        $this->getJson('/api/__android-owner/guards')
            ->assertOk()
            ->assertJson([
                'web' => null,
                'admin' => null,
                'has_session' => false,
            ]);

        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('audit_events', ['event' => 'device.auto_login']);

        // Route API yang tidak ada tetap 404 dan tidak pernah membuat sesi.
        $this->getJson('/api/__android-owner/missing')->assertNotFound();
    }

    #[DataProvider('excludedWebPaths')]
    public function test_health_and_cron_web_paths_do_not_auto_login(string $path): void
    {
        $this->useProfile('android');

        $this->getJson($path)
            ->assertOk()
            ->assertJson([
                'web' => null,
                'admin' => null,
            ]);

        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('audit_events', ['event' => 'device.auto_login']);
    }

    public function test_real_health_endpoint_stays_public_and_does_not_create_the_owner(): void
    {
        $this->useProfile('android');

        $this->get('/up')->assertOk();

        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_inactive_owner_is_not_auto_logged_in(): void
    {
        User::factory()->create([
            'email' => self::OWNER_EMAIL,
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Inactive->value,
        ]);
        $this->useProfile('android');

        $this->getJson('/__android-owner/guards')
            ->assertOk()
            ->assertJson([
                'web' => null,
                'admin' => null,
            ]);

        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseMissing('audit_events', ['event' => 'device.auto_login']);
    }

    public function test_audit_is_written_once_and_the_session_id_is_stable_after_regeneration(): void
    {
        $this->useProfile('android');

        $cookieName = (string) config('session.cookie');
        $initialSessionId = str_repeat('a', 40);

        // Cookie awal yang valid memaksa StartSession memakai ID ini; middleware
        // harus merotasinya tepat sekali saat auto-login pertama.
        $this->withCookie($cookieName, $initialSessionId);
        $this->withCredentials();

        $first = $this->getJson('/__android-owner/guards')->assertOk();
        $sessionId = (string) $first->json('session');
        $owner = User::query()->where('email', self::OWNER_EMAIL)->firstOrFail();

        $this->assertNotSame($initialSessionId, $sessionId);
        $first->assertJson([
            'web' => $owner->getKey(),
            'admin' => $owner->getKey(),
        ]);

        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'device.auto_login',
            'actor_id' => $owner->getKey(),
        ]);

        $cookie = $first->getCookie($cookieName);
        $this->assertNotNull($cookie);
        $this->withCookie($cookieName, (string) $cookie->getValue());

        $second = $this->getJson('/__android-owner/guards')->assertOk();
        $second->assertJson([
            'web' => $owner->getKey(),
            'admin' => $owner->getKey(),
            'session' => $sessionId,
        ]);

        // Request kedua tidak membuat sesi baru dan tidak menulis audit kedua.
        $this->assertDatabaseCount('audit_events', 1);
    }

    /**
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
    public static function excludedWebPaths(): array
    {
        return [
            'health prefix' => ['/health/__android-owner/guards'],
            'cron prefix' => ['/cron/__android-owner/guards'],
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
