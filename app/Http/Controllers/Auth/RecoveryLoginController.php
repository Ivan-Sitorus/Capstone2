<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Auth\Concerns\NormalizesEmail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\RecoveryCodeService;
use App\Services\CashierHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Login kasir memakai kode pemulihan sekali pakai saat email tidak tersedia.
 * Setelah kode dipakai, pengguna wajib mengganti kata sandi.
 */
class RecoveryLoginController extends Controller
{
    use NormalizesEmail;

    public function __construct(
        private readonly RecoveryCodeService $codes,
        private readonly CashierHistoryService $cashierHistory,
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

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors([
                'email' => 'Terlalu banyak percobaan. Coba lagi nanti.',
            ]);
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('role', UserRole::Cashier->value)
            ->where('status', UserStatus::Active->value)
            ->first();

        if (! $user || ! $this->codes->redeem($user, (string) $validated['recovery_code'])) {
            RateLimiter::hit($key, 60);

            return back()->withErrors([
                'email' => 'Email atau kode pemulihan salah.',
            ]);
        }

        RateLimiter::clear($key);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->cashierHistory->startSession($user);

        return redirect()->route('kasir.order.create');
    }
}
