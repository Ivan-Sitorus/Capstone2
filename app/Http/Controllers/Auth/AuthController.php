<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Auth\Concerns\NormalizesEmail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CashierHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    use NormalizesEmail;

    public function __construct(
        protected CashierHistoryService $cashierHistoryService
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

        $key = $email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login. Coba lagi dalam {$seconds} detik.",
            ]);
        }

        // Role validation BEFORE authentication attempt
        $existingUser = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();
        if ($existingUser) {
            if (! $existingUser->isActive()) {
                return back()->withErrors([
                    'email' => 'Akun ini dinonaktifkan. Hubungi admin.',
                ]);
            }

            if ($request->is('kasir/*') && $existingUser->role !== UserRole::Cashier) {
                return back()->withErrors([
                    'email' => 'Akun ini tidak memiliki akses ke Kasir.',
                ]);
            }
        }

        $guard = 'web';

        $credentials = [
            'email' => $existingUser?->email ?? $email,
            'password' => (string) $request->input('password'),
        ];

        if (! Auth::guard($guard)->attempt($credentials)) {
            RateLimiter::hit($key, 60);

            return back()->withErrors(['email' => 'Email atau kata sandi salah']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        $user = Auth::guard($guard)->user();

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
}
