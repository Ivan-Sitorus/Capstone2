<?php

namespace App\Http\Middleware;

use App\Profiles\ProfileManager;
use Closure;
use Illuminate\Http\Request;

/**
 * Menutup route yang capability profilnya tidak aktif.
 *
 * Pemakaian: `->middleware('profile.capability:customer_web')`. Beberapa
 * capability dapat diminta sekaligus dan **semuanya wajib aktif** (AND):
 * `->middleware('profile.capability:customer_web,receipt')`.
 *
 * Capability yang tidak terdaftar di registry, parameter kosong, atau profil
 * yang mematikan capability selalu gagal closed. Respons 404 dipakai agar
 * route yang dipotong tidak membocorkan keberadaannya, bukan 403/500.
 *
 * Satu-satunya sumber keputusan adalah ProfileManager; middleware ini tidak
 * membaca env maupun enum Profile secara langsung.
 */
final class EnsureProfileCapability
{
    public function __construct(private readonly ProfileManager $profiles) {}

    public function handle(Request $request, Closure $next, string ...$capabilities): mixed
    {
        if ($capabilities === []) {
            abort(404);
        }

        foreach ($capabilities as $capability) {
            abort_unless($this->profiles->can($capability), 404);
        }

        return $next($request);
    }
}
