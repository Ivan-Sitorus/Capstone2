<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;

/**
 * Halaman lupa kata sandi admin. Status gagal apa pun (email tidak terdaftar,
 * throttle broker) ditampilkan sebagai pesan sukses generik supaya keberadaan
 * akun tidak dapat dienumerasi dari panel.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    protected function getFailureNotification(string $status): ?Notification
    {
        return Notification::make()
            ->title(__('passwords.sent'))
            ->body(__('filament-panels::auth/pages/password-reset/request-password-reset.notifications.sent.body'))
            ->success();
    }
}
