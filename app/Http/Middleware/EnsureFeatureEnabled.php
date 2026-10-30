<?php

namespace App\Http\Middleware;

use App\Support\Feature;
use Closure;
use Illuminate\Http\Request;

/**
 * Menutup route yang fiturnya dimatikan lewat feature flag.
 *
 * Pemakaian: `->middleware('feature:customer_web')`. Flag yang tidak dikenal
 * dianggap mati (fail closed) mengikuti perilaku App\Support\Feature. Respons
 * 404 dipakai agar route yang dipotong tidak membocorkan keberadaannya.
 */
class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $flag): mixed
    {
        abort_unless(Feature::enabled($flag), 404);

        return $next($request);
    }
}
