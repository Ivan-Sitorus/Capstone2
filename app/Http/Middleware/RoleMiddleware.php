<?php

namespace App\Http\Middleware;

use App\Profiles\ProfileManager;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class RoleMiddleware
{
    public function __construct(private readonly ProfileManager $profiles) {}

    public function handle(Request $request, Closure $next, string ...$roles): mixed
    {
        if (! Auth::check()) {
            return $this->redirectToLogin($request, 'unauthenticated');
        }

        if (! Auth::user()->isActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->redirectToLogin($request, 'inactive');
        }

        if (! in_array(Auth::user()->role->value, $roles)) {
            if ($request->is('admin') || $request->is('admin/*')) {
                return redirect()->to('/admin/login');
            }

            return $this->redirectToLogin($request, 'role');
        }

        return $next($request);
    }

    /**
     * Server profiles memakai halaman login; Android tidak mendaftarkannya
     * dan harus diarahkan ke halaman status yang aman bila auto-login owner
     * gagal atau sesi berisi user yang tidak lagi memenuhi role.
     */
    private function redirectToLogin(Request $request, string $reason): RedirectResponse
    {
        if (! $this->profiles->isAndroid()) {
            return redirect()->route('kasir.login');
        }

        Log::warning('auth.redirect.android_role_fallback', [
            'reason' => $reason,
            'path' => $request->path(),
            'route' => $request->route()?->getName(),
            'role' => Auth::user()?->role?->value,
        ]);

        return redirect()->route('kasir.auth-unavailable');
    }
}
