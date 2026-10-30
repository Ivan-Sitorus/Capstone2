<?php

namespace App\Http\Middleware;

use App\Support\LimitGuard;
use Closure;
use Illuminate\Http\Request;

/**
 * Menolak permintaan yang mengubah data saat LimitGuard berada pada
 * READ_ONLY/MAINTENANCE.
 *
 * Yang diblokir hanya metode tulis (POST/PUT/PATCH/DELETE); GET/HEAD tetap
 * boleh agar halaman baca dan cache masih bisa diakses. Route autentikasi
 * (login/logout) tidak dipasangi middleware ini, dan nama route tersebut
 * tetap dikecualikan sebagai pengaman tambahan.
 */
class EnsureSystemWritable
{
    public const RETRY_AFTER_SECONDS = 60;

    /**
     * Route autentikasi yang tidak boleh ikut tertahan saat mode baca-saja.
     *
     * @var list<string>
     */
    private const EXEMPT_ROUTE_NAMES = [
        'logout',
        'kasir.login.attempt',
        'customer.login.attempt',
    ];

    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->isWriteMethod($request) || $this->isExempt($request)) {
            return $next($request);
        }

        if (LimitGuard::allowsWrites()) {
            return $next($request);
        }

        $message = 'Sistem sedang dalam mode '.LimitGuard::label()
            .'. Perubahan data ditunda sementara; coba lagi dalam '
            .self::RETRY_AFTER_SECONDS.' detik.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 503, [
                'Retry-After' => (string) self::RETRY_AFTER_SECONDS,
            ]);
        }

        abort(503, $message, ['Retry-After' => (string) self::RETRY_AFTER_SECONDS]);
    }

    private function isWriteMethod(Request $request): bool
    {
        return in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    private function isExempt(Request $request): bool
    {
        $name = $request->route()?->getName();

        return $name !== null && in_array($name, self::EXEMPT_ROUTE_NAMES, true);
    }
}
