<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Profiles\ProfileManager;
use App\Services\Auth\AuthAuditLogger;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Auto-login perangkat Android ke owner (D8).
 *
 * Android v1 sengaja tidak memiliki login/PIN aplikasi. Middleware ini
 * memasukkan owner yang dikonfigurasi ke guard `web` dan `admin` sebelum
 * middleware route seperti `auth` berjalan, sehingga route web (termasuk
 * kasir) dapat dibuka tanpa halaman login. Guard `admin` juga terisi sehingga
 * permintaan panel berikutnya memakai owner yang sama; panel Filament memakai
 * stack middleware sendiri, jadi pemanggilan pertama langsung ke `/admin`
 * masih memerlukan penambahan middleware ini oleh pemilik panel (P3-06).
 *
 * Ini adalah mekanisme teknis, bukan kontrol keamanan: siapa pun yang memegang
 * tablet dalam keadaan unlocked memiliki akses owner penuh, dan logout bukan
 * security boundary karena request berikutnya akan login kembali. Kontrol yang
 * diuji adalah lock OS/DPC; SQLite tetap tidak terenkripsi (lihat D8/§12.2).
 *
 * Middleware hanya didaftarkan pada group `web`. Route `api/*`, health, dan
 * cron juga dijaga eksplisit agar tidak pernah bergantung pada sesi web.
 */
final class AndroidOwnerLogin
{
    private const SESSION_MARKER = 'auth.android_owner_auto_login';

    public function __construct(
        private readonly ProfileManager $profiles,
        private readonly AuthAuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->profiles->isAndroid() || $this->shouldSkip($request)) {
            return $next($request);
        }

        // Defensive: middleware ini hanya masuk group web, tetapi jangan
        // pernah memaksa sesi pada request yang tidak memilikinya.
        if (! $request->hasSession()) {
            return $next($request);
        }

        try {
            $owner = $this->owner();
        } catch (Throwable $exception) {
            // Database belum siap (mis. child probe tanpa migrasi) tidak boleh
            // mengubah respons menjadi 500. Auto-login dilewati dan dicatat.
            Log::warning('auth.device.auto_login.owner_unavailable', [
                'error' => $exception->getMessage(),
            ]);

            return $next($request);
        }

        if ($owner === null) {
            return $next($request);
        }

        $authenticated = $this->authenticate($request->session(), $owner);

        if ($authenticated) {
            $this->recordAudit($request, $owner);
        }

        return $next($request);
    }

    /**
     * API, health check, dan jalur cron tidak memakai sesi web.
     */
    private function shouldSkip(Request $request): bool
    {
        return $request->is(
            'api',
            'api/*',
            'up',
            'health',
            'health/*',
            'cron',
            'cron/*',
            'internal/cron',
            'internal/cron/*',
        );
    }

    /**
     * Owner Android adalah user admin aktif yang ditunjuk env.
     *
     * Bila belum ada (mis. AndroidSeeder belum dijalankan), user dibuat dengan
     * password acak 64 karakter yang tidak pernah dipakai untuk login. Tidak
     * ada password/PIN yang diminta dari pengguna.
     */
    private function owner(): ?User
    {
        $email = strtolower(trim((string) config('auth.android_owner.email', '')));

        if ($email === '') {
            Log::warning('auth.device.auto_login.owner_missing_email');

            return null;
        }

        $owner = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if ($owner === null) {
            $owner = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => (string) config('auth.android_owner.name', 'Pemilik MinePOS'),
                    'password' => Str::password(64),
                    'role' => UserRole::Admin->value,
                    'status' => UserStatus::Active->value,
                    'must_change_password' => false,
                ],
            );

            if ($owner->wasRecentlyCreated) {
                Log::info('auth.device.auto_login.owner_created', ['email' => $email]);
            }
        }

        if (! $owner->isActive() || $owner->role !== UserRole::Admin) {
            Log::warning('auth.device.auto_login.owner_not_eligible', [
                'email' => $email,
                'active' => $owner->isActive(),
                'role' => $owner->role?->value,
            ]);

            return null;
        }

        return $owner;
    }

    /**
     * Login ke guard `web` lalu cerminkan ke guard `admin` tanpa regenerasi
     * sesi kedua. SessionGuard::login() selalu regenerate; karena itu hanya
     * satu guard yang memakai login(), guard lainnya menulis kunci sesi yang
     * sama secara langsung. Hasil akhirnya: satu rotasi session ID per
     * auto-login dan kedua guard melihat owner yang sama.
     */
    private function authenticate(Store $session, User $owner): bool
    {
        $web = Auth::guard('web');
        $admin = Auth::guard('admin');

        $identifier = $owner->getAuthIdentifier();
        $webIsOwner = (string) $web->id() === (string) $identifier;
        $adminIsOwner = (string) $admin->id() === (string) $identifier;

        if ($webIsOwner && $adminIsOwner) {
            return false;
        }

        if ($webIsOwner) {
            // Sesi sudah memiliki owner di guard web; rotasi sekali sebelum
            // melengkapi guard admin.
            $session->regenerate();
        } else {
            // login() melakukan regenerate(true) sekali dan menyimpan password
            // hash yang dibutuhkan AuthenticateSession/Filament.
            $web->login($owner);
        }

        $this->mirrorGuard($admin, $owner, $session);

        return true;
    }

    private function mirrorGuard(SessionGuard $guard, User $owner, Store $session): void
    {
        $guard->setUser($owner);
        $session->put($guard->getName(), $owner->getAuthIdentifier());
    }

    /**
     * Audit event `device.auto_login` ditulis ke tabel audit_events bila sudah
     * tersedia. File log tetap ditulis sebagai fallback (D9a: log bukan bukti
     * audit permanen). Kegagalan audit tidak boleh memblokir login perangkat.
     */
    private function recordAudit(Request $request, User $owner): void
    {
        $session = $request->session();

        if ((string) $session->get(self::SESSION_MARKER) === (string) $owner->getAuthIdentifier()) {
            return;
        }

        $session->put(self::SESSION_MARKER, $owner->getAuthIdentifier());

        $context = [
            'profile' => 'android',
            'guards' => ['web', 'admin'],
            'owner_id' => $owner->getKey(),
            'owner_email' => $owner->email,
        ];

        $this->audit->record('device.auto_login', $context);

        try {
            if (! Schema::hasTable('audit_events')) {
                return;
            }

            DB::table('audit_events')->insert([
                'occurred_at' => now(),
                'event' => 'device.auto_login',
                'actor_id' => $owner->getKey(),
                'subject_type' => User::class,
                'subject_id' => $owner->getKey(),
                'ip' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
                'request_id' => Str::limit((string) $request->header('X-Request-Id'), 64, ''),
                'context' => json_encode($context, JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $exception) {
            Log::warning('auth.device.auto_login.audit_failed', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
