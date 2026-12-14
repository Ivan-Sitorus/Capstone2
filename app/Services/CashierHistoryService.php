<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\CashierHistory;
use App\Models\Order;
use App\Models\User;
use App\Support\TerminalIdentity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Mencatat sesi kasir per perangkat: mulai, aktivitas, selesai, dan sesi idle.
 *
 * Identitas terminal (terminal_code/device_id) diklaim saat sesi mulai,
 * di-heartbeat saat aktivitas, dan direkam di audit_events. Kunci penulis
 * tunggal disimpan di app_settings lewat TerminalIdentity; terminal kedua
 * ditolak sebelum sesi baru dibuat.
 *
 * Transaction: no (kunci terminal memakai transaksi sendiri).
 * Side effects: cashier_histories, app_settings, audit_events.
 * Caller: TrackCashierHistory middleware, AuthController, RecoveryLoginController, Filament CashierHistory pages.
 */
class CashierHistoryService
{
    /**
     * Start a new session for the given user.
     *
     * Closes any existing active sessions on the SAME device (session_id)
     * before creating a new one. Sessions on OTHER devices remain active.
     * Only cashier users get sessions (admin/customer are skipped).
     */
    public function startSession(User $user): ?CashierHistory
    {
        if ($user->role !== UserRole::Cashier) {
            return null;
        }

        // Kunci diklaim sebelum sesi lama ditutup; terminal kedua gagal 409
        // tanpa mengubah sesi terminal pertama.
        $identity = TerminalIdentity::claim(session()->getId());

        try {
            $this->closeAllSessionsForUser($user);

            $session = CashierHistory::create([
                'user_id' => $user->id,
                'session_id' => session()->getId(),
                'started_at' => now(),
                'last_activity_at' => now(),
                'is_active' => true,
            ]);
        } catch (Throwable $exception) {
            $this->releaseWhenIdle();
            throw $exception;
        }

        $this->recordTerminalAudit('cashier.session.started', $session, $identity);

        return $session;
    }

    public function endSession(CashierHistory $session): void
    {
        $session->ended_at = now();
        $session->is_active = false;
        $session->save();

        $identity = $this->safeTerminalContext();

        if ($identity !== null) {
            $this->recordTerminalAudit('cashier.session.ended', $session, $identity);
        }

        $this->releaseWhenIdle();
    }

    public function closeExpiredSessions(int $idleMinutes = 30): int
    {
        $threshold = now()->subMinutes($idleMinutes);

        $closed = CashierHistory::where('is_active', true)
            ->where('last_activity_at', '<', $threshold)
            ->update([
                'ended_at' => DB::raw('last_activity_at'),
                'is_active' => false,
            ]);

        if ($closed > 0) {
            $this->releaseWhenIdle();
        }

        return $closed;
    }

    public function getActiveSession(User $user): ?CashierHistory
    {
        return CashierHistory::where('user_id', $user->id)
            ->where('is_active', true)
            ->first();
    }

    public function getOrderCount(CashierHistory $session): int
    {
        $endTime = $session->ended_at ?? now();

        return Order::where('cashier_id', $session->user_id)
            ->where('status', '!=', OrderStatus::Draft->value)
            ->whereBetween('created_at', [$session->started_at, $endTime])
            ->count();
    }

    public function updateActivity(CashierHistory $session): void
    {
        // Heartbeat juga menjadi penegakan guard: terminal lain yang mencoba
        // memakai sesi aktif ini ditolak 409, sedangkan terminal pemegang
        // kunci tetap lanjut. Penulisan heartbeat dibatasi oleh TerminalIdentity.
        TerminalIdentity::heartbeat($session->session_id);

        $lastActivity = Carbon::parse($session->last_activity_at);

        if ($lastActivity->diffInSeconds(now()) < 60) {
            return;
        }

        $session->last_activity_at = now();
        $session->save();
    }

    /**
     * Close all active sessions for the user on the CURRENT device only.
     *
     * Uses the Laravel session ID to isolate sessions per device/browser.
     * Active sessions on other devices remain untouched.
     */
    private function closeAllSessionsForUser(User $user): void
    {
        CashierHistory::where('user_id', $user->id)
            ->where('is_active', true)
            ->where('session_id', session()->getId())
            ->update([
                'ended_at' => now(),
                'is_active' => false,
            ]);
    }

    /**
     * Lepaskan kunci terminal hanya bila tidak ada sesi kasir aktif lain.
     *
     * Sesi pada terminal lain (mis. perangkat yang sempat idle) tetap
     * mempertahankan kunci sampai sesi itu selesai atau TTL habis.
     */
    private function releaseWhenIdle(): void
    {
        if (CashierHistory::where('is_active', true)->exists()) {
            return;
        }

        TerminalIdentity::release();
    }

    /**
     * @return array{terminal_code: string, device_id: string|null, profile: string}|null
     */
    private function safeTerminalContext(): ?array
    {
        try {
            return TerminalIdentity::context();
        } catch (Throwable $exception) {
            Log::warning('cashier.terminal.context_failed', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Audit sesi menyimpan terminal_code/device_id tanpa mengubah schema
     * cashier_histories. Kegagalan audit tidak menggagalkan sesi kasir.
     *
     * @param  array{terminal_code: string, device_id: string|null, profile: string}  $identity
     */
    private function recordTerminalAudit(string $event, CashierHistory $session, array $identity): void
    {
        try {
            if (! Schema::hasTable('audit_events')) {
                return;
            }

            DB::table('audit_events')->insert([
                'occurred_at' => now(),
                'event' => $event,
                'actor_id' => $session->user_id,
                'subject_type' => CashierHistory::class,
                'subject_id' => $session->id,
                'context' => json_encode([
                    'session_id' => $session->session_id,
                    'terminal_code' => $identity['terminal_code'],
                    'device_id' => $identity['device_id'],
                    'profile' => $identity['profile'],
                ], JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $exception) {
            Log::warning('cashier.terminal.audit_failed', [
                'event' => $event,
                'session_id' => $session->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
