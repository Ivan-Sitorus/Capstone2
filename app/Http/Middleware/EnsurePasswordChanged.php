<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setelah reset oleh admin/admin:recover, pengguna hanya boleh membuka halaman
 * ganti kata sandi sampai ia memilih kata sandi baru.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? $request->user('admin');

        if ($user === null || ! $user->requiresPasswordChange()) {
            return $next($request);
        }

        if ($request->routeIs('password.change', 'password.change.update', 'logout', 'filament.admin.auth.logout')) {
            return $next($request);
        }

        return redirect()->route('password.change');
    }
}
