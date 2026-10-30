<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Services\CashierHistoryService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class TrackCashierHistory
{
    public function __construct(
        protected CashierHistoryService $cashierHistoryService
    ) {}

    /**
     * Tangani request yang masuk.
     *
     * Hanya memelihara sesi yang sudah ada untuk staf kasir.
     * - Menutup sesi kedaluwarsa (idle > 30 menit)
     * - Memperbarui last_activity_at (dibatasi sekali per 60 detik)
     *
     * Pembuatan sesi HANYA terjadi di AuthController setelah login berhasil.
     * Middleware ini TIDAK membuat sesi. Middleware ini hanya memeliharanya.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $user = Auth::user();

        if ($user->role !== UserRole::Cashier) {
            return $next($request);
        }

        $this->cashierHistoryService->closeExpiredSessions(30);

        $activeSession = $this->cashierHistoryService->getActiveSession($user);

        if ($activeSession) {
            $this->cashierHistoryService->updateActivity($activeSession);
        }
        // No else: session creation is AuthController's job

        return $next($request);
    }
}
