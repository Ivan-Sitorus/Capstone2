<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak request state-changing ke API pelanggan yang datang dari origin lain.
 *
 * Browser selalu mengirim Origin pada POST lintas situs; Referer menjadi
 * cadangan bila Origin tidak ada. Request non-browser tanpa kedua header tetap
 * diizinkan karena tidak membawa cookie sesi korban.
 */
class EnsureCustomerRequestOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $expectedHost = $request->getHost();

        foreach (['Origin', 'Referer'] as $header) {
            $value = $request->headers->get($header);

            if ($value === null || $value === '') {
                continue;
            }

            $host = parse_url($value, PHP_URL_HOST);

            if (! is_string($host) || strcasecmp($host, $expectedHost) !== 0) {
                abort(403, 'Origin permintaan tidak valid.');
            }

            // Origin cukup diperiksa; Referer hanya fallback.
            break;
        }

        return $next($request);
    }
}
