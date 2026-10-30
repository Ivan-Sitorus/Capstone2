<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Auth\AuthAuditLogger;
use App\Services\Auth\AuthSessionInvalidator;
use Illuminate\Auth\Events\PasswordReset;

/**
 * Dipanggil setelah reset melalui token (kasir maupun Filament). Memastikan
 * semua sesi lain mati dan flag wajib-ganti-sandi dibersihkan karena pengguna
 * baru saja memilih kata sandi sendiri.
 */
class InvalidateSessionsOnPasswordReset
{
    public function __construct(
        private readonly AuthSessionInvalidator $sessions,
        private readonly AuthAuditLogger $audit,
    ) {}

    public function handle(PasswordReset $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        if ($user->must_change_password) {
            $user->forceFill(['must_change_password' => false])->save();
        }

        $this->sessions->invalidateFor($user);

        $this->audit->record('password.reset_completed', [
            'user_id' => $user->getKey(),
        ]);
    }
}
