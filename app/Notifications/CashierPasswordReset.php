<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Email reset kata sandi kasir.
 *
 * Notification ini tetap antre di profil dengan worker (VPS). Profil tanpa
 * worker (Vercel/Android) mengirimkannya lewat `notifyNow()` di
 * PasswordResetService, sehingga email tidak tertinggal di tabel jobs.
 */
class CashierPasswordReset extends BaseNotification implements ShouldQueue
{
    use Queueable;

    public string $url;

    protected function resetUrl($notifiable): string
    {
        return $this->url;
    }
}
