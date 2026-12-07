<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Auth\Concerns\NormalizesEmail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AuthAuditLogger;
use App\Services\Auth\RecoveryCodeService;
use App\Services\CashierHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Login memakai kode pemulihan sekali pakai saat email/password tidak
 * tersedia. Kasir diarahkan ke pesanan baru; admin juga dapat memakai halaman
 * yang sama dan diarahkan ke panel admin. Setelah kode dipakai, pengguna wajib
 * mengganti kata sandi.
 */
class RecoveryLoginController extends Controller
{
    use NormalizesEmail;

    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    public function __construct(
        private readonly RecoveryCodeService $codes,
        private readonly CashierHistoryService $cashierHistory,
        private readonly AuthAuditLogger $audit,
    ) {}

    public function show(): View
    {
        return view('auth.recovery-login');
    }

    public function login(Request $request): RedirectResponse
    {
        $email = $this->normalizeEmailInput($request);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'recovery_code' => ['required', 'string', 'max:32'],
        ]);

        $key = 'recovery|'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            $this->audit->record('auth.login_blocked', [
                'reason' => 'rate_limited',
                'channel' => 'recovery',
                'email_hash' => hash('sha256', $email),
            ]);

            $response = back()->withErrors([
                'email' => 'Terlalu banyak percobaan. Coba lagi nanti.',
            ]);
            $response->headers->set('Retry-After', (string) $seconds);

            return $response;
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereIn('role', [UserRole::Cashier->value, UserRole::Admin->value])
            ->where('status', UserStatus::Active->value)
            ->first();

        if (! $user || ! $this->codes->redeem($user, (string) $validated['recovery_code'])) {
            RateLimiter::hit($key, self::DECAY_SECONDS);

            $this->audit->record('auth.login_failed', [
                'reason' => 'invalid_recovery_code',
                'channel' => 'recovery',
                'email_hash' => hash('sha256', $email),
                'user_id' => $user?->getKey(),
            ]);

            return back()->withErrors([
                'email' => 'Email atau kode pemulihan salah.',
            ]);
        }

        RateLimiter::clear($key);

        $this->audit->record('auth.login_succeeded', [
            'user_id' => $user->getKey(),
            'actor_id' => $user->getKey(),
            'channel' => 'recovery',
            'role' => $user->role->value,
            'guard' => 'web',
        ]);

        Auth::guard('web')->login($user);

        if ($user->role === UserRole::Admin) {
            Auth::guard('admin')->login($user);
        }

        $request->session()->regenerate();
        $this->cashierHistory->startSession($user);

        if ($user->role === UserRole::Admin) {
            return redirect()->to('/admin');
        }

        return redirect()->route('kasir.order.create');
    }
}
