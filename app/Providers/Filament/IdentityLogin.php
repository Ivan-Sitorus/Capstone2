<?php

namespace App\Providers\Filament;

use App\Support\RateLimitKey;
use Filament\Auth\Pages\Login as BaseLogin;

/**
 * Filament's default login page uses the Livewire rate limiter trait, whose
 * key is `...|request()->ip()`. On Vercel with TRUSTED_PROXIES empty every
 * admin shares the ingress proxy bucket, so five bad attempts lock the panel
 * for all admins. Keep Filament's behaviour but key the same 5/minute budget
 * by the normalised email and the admin guard.
 */
class IdentityLogin extends BaseLogin
{
    protected function getRateLimitKey($method, $component = null)
    {
        $component ??= static::class;
        $email = is_array($this->data) ? ($this->data['email'] ?? '') : '';

        return 'livewire-rate-limiter:'.sha1(
            $component.'|'.$method.'|'.RateLimitKey::login('admin', $email),
        );
    }
}
