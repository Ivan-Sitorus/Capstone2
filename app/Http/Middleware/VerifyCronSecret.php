<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Memverifikasi secret bersama untuk endpoint cron internal.
 *
 * Endpoint hanya didaftarkan pada profil server di production (lihat
 * `routes/api.php`), jadi middleware ini sengaja hanya menangani autentikasi
 * secret. Secret dibaca dari env `CRON_SECRET` (Vercel/VPS menyuntikkannya
 * sebagai environment variable proses, sehingga tetap terbaca saat config
 * di-cache). Bila secret belum diatur, semua request ditolak 401 (fail
 * closed), bukan dibiarkan lewat.
 *
 * Header yang diterima: `X-Cron-Secret: <secret>` atau
 * `Authorization: Bearer <secret>`. Perbandingan memakai `hash_equals` agar
 * tidak membocorkan secret lewat waktu perbandingan. Nilai secret tidak
 * pernah ditulis ke log; log kegagalan hanya memuat alasan, path, dan IP.
 */
final class VerifyCronSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) env('CRON_SECRET', '');

        $authorized = $expected !== '' && $this->hasMatchingSecret($request, $expected);

        if (! $authorized) {
            Log::warning('Cron request rejected.', [
                'reason' => $expected === '' ? 'secret_unset' : 'secret_mismatch',
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return response()->json(
                ['message' => 'Unauthorized.'],
                401,
                ['Cache-Control' => 'no-store'],
            );
        }

        return $next($request);
    }

    /**
     * Bandingkan setiap kandidat header dengan secret yang diharapkan.
     *
     * `X-Cron-Secret` lebih dulu, lalu Bearer. Bila keduanya dikirim, salah
     * satu yang cocok sudah cukup; nilai yang salah tidak pernah dicatat.
     */
    private function hasMatchingSecret(Request $request, string $expected): bool
    {
        $candidates = [];

        $headerSecret = $request->headers->get('X-Cron-Secret');

        if (is_string($headerSecret) && trim($headerSecret) !== '') {
            $candidates[] = trim($headerSecret);
        }

        $authorization = $request->headers->get('Authorization');

        if (is_string($authorization)
            && preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches) === 1) {
            $bearer = trim($matches[1]);

            if ($bearer !== '') {
                $candidates[] = $bearer;
            }
        }

        foreach ($candidates as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
