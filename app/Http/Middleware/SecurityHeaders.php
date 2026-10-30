<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menambahkan header keamanan ke respons web.
 *
 * CSP sengaja memakai 'unsafe-inline' dan 'unsafe-eval': Filament v5,
 * Livewire 4, dan Alpine mengevaluasi ekspresi lewat `new Function()` serta
 * menyisipkan <script>/<style> inline. Tanpa keduanya panel admin dan halaman
 * Inertia rusak. Trade-off ini tetap memblokir script dari origin asing,
 * object/embed, dan framing lintas situs; lihat docs/security-hardening.md.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        self::apply($response);

        return $response;
    }

    /**
     * Dipakai juga oleh handler exception: respons error tidak melewati
     * middleware karena exception keluar dari pipeline sebelum respons kembali.
     */
    public static function apply(Response $response): void
    {
        $response->headers->set('Content-Security-Policy', self::contentSecurityPolicy());
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(), payment=(), usb=()');
    }

    private static function contentSecurityPolicy(): string
    {
        $scriptSrc = "'self' 'unsafe-inline' 'unsafe-eval'";
        $styleSrc = "'self' 'unsafe-inline' https://fonts.googleapis.com";
        $connectSrc = "'self' https://fonts.googleapis.com https://fonts.gstatic.com";

        // Vite dev server memakai port lokal dan WebSocket HMR. Hanya aktif di
        // APP_ENV=local; produksi tetap terbatas pada origin aplikasi sendiri.
        if (app()->environment('local')) {
            $devServer = 'http://localhost:* http://127.0.0.1:* '
                .'ws://localhost:* ws://127.0.0.1:*';

            $scriptSrc .= ' '.$devServer;
            $styleSrc .= ' '.$devServer;
            $connectSrc .= ' '.$devServer;
        }

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "form-action 'self'",
            'script-src '.$scriptSrc,
            'style-src '.$styleSrc,
            "img-src 'self' data: blob:",
            "font-src 'self' data: https://fonts.gstatic.com",
            'connect-src '.$connectSrc,
            "media-src 'self'",
            "worker-src 'self' blob:",
            "manifest-src 'self'",
        ]);
    }
}
