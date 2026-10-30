<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Email reset kata sandi kasir. Dikirim melalui queue agar request HTTP tidak
 * menunggu SMTP, dan URL selalu menunjuk ke halaman reset kasir.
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
