<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Auth\Concerns\NormalizesEmail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AuthAuditLogger;
use App\Services\CashierHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AuthController extends Controller
{
    use NormalizesEmail;

    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    private static ?string $dummyPasswordHash = null;

    public function __construct(
        protected CashierHistoryService $cashierHistoryService,
        private readonly AuthAuditLogger $audit,
    ) {}

    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function showCustomerLogin(): RedirectResponse
    {
        return redirect()->route('customer.menu');
    }

    public function customerLogin(Request $request): RedirectResponse
    {
        return redirect()->route('customer.menu');
    }

    public function login(Request $request): RedirectResponse
    {
        $email = $this->normalizeEmailInput($request);

        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $password = (string) $request->input('password');
        $key = $this->rateLimitKey($email, $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            $this->audit->record('auth.login_blocked', [
                'reason' => 'rate_limited',
                'channel' => 'password',
                'email_hash' => $this->emailHash($email),
            ]);

            $response = back()->withErrors([
                'email' => "Terlalu banyak percobaan login. Coba lagi dalam {$seconds} detik.",
            ]);
            $response->headers->set('Retry-After', (string) $seconds);

            return $response;
        }

        // Role validation BEFORE authentication attempt. Every rejection is
        // counted by the same limiter so account/role probing cannot bypass
        // the password-failure budget.
        $existingUser = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if ($existingUser) {
            if (! $existingUser->isActive()) {
                $this->burnPasswordCheck($existingUser, $password);
                RateLimiter::hit($key, self::DECAY_SECONDS);
                $this->recordLoginFailure($email, 'inactive', $existingUser);

                return back()->withErrors([
                    'email' => 'Akun ini dinonaktifkan. Hubungi admin.',
                ]);
            }

            if ($request->is('kasir/*') && $existingUser->role !== UserRole::Cashier) {
                $this->burnPasswordCheck($existingUser, $password);
                RateLimiter::hit($key, self::DECAY_SECONDS);
                $this->recordLoginFailure($email, 'wrong_role', $existingUser);

                return back()->withErrors([
                    'email' => 'Akun ini tidak memiliki akses ke Kasir.',
                ]);
            }
        } else {
            // Equalize the unknown-account path with a real bcrypt check so
            // response time does not reveal whether an email exists.
            $this->burnPasswordCheck(null, $password);
        }

        $guard = 'web';

        $credentials = [
            'email' => $existingUser?->email ?? $email,
            'password' => $password,
        ];

        if (! Auth::guard($guard)->attempt($credentials)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->recordLoginFailure($email, 'invalid_credentials', $existingUser);

            return back()->withErrors(['email' => 'Email atau kata sandi salah']);
        }

        RateLimiter::clear($key);

        $user = Auth::guard($guard)->user();

        if (! $user instanceof User) {
            Auth::guard($guard)->logout();
            $this->recordLoginFailure($email, 'unresolved_user');

            return back()->withErrors(['email' => 'Email atau kata sandi salah']);
        }

        $this->audit->record('auth.login_succeeded', [
            'user_id' => $user->getKey(),
            'actor_id' => $user->getKey(),
            'channel' => 'password',
            'role' => $user->role->value,
            'guard' => $guard,
        ]);

        $request->session()->regenerate();

        $this->cashierHistoryService->startSession($user);

        if ($user->role === UserRole::Admin) {
            return redirect()->to('/admin');
        }

        return redirect()->route('kasir.order.create');
    }

    public function logout(Request $request): RedirectResponse
    {
        $guard = 'web';
        $user = Auth::guard($guard)->user();

        if ($user instanceof User) {
            $this->audit->record('auth.logout', [
                'user_id' => $user->getKey(),
                'actor_id' => $user->getKey(),
                'role' => $user->role->value,
            ]);
        }

        if ($user && $user->role === UserRole::Cashier) {
            $activeSession = $this->cashierHistoryService->getActiveSession($user);
            if ($activeSession) {
                $this->cashierHistoryService->endSession($activeSession);
            }
        }

        Auth::guard($guard)->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('kasir.login');
    }

    private function rateLimitKey(string $email, ?string $ip): string
    {
        return 'login|'.$email.'|'.($ip ?? 'unknown');
    }

    private function emailHash(string $email): string
    {
        return hash('sha256', $email);
    }

    private function recordLoginFailure(string $email, string $reason, ?User $user = null): void
    {
        $this->audit->record('auth.login_failed', [
            'reason' => $reason,
            'channel' => 'password',
            'email_hash' => $this->emailHash($email),
            'user_id' => $user?->getKey(),
        ]);
    }

    private function burnPasswordCheck(?User $user, string $password): void
    {
        try {
            $hash = $user?->getAuthPassword();

            if ($hash === null || $hash === '') {
                $hash = self::$dummyPasswordHash ??= Hash::make('dummy-password-not-used');
            }

            Hash::check($password, $hash);
        } catch (Throwable) {
            // Timing equalization is best-effort and must never turn a
            // rejection into an error response.
        }
    }
}
