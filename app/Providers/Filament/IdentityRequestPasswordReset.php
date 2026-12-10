<?php

namespace App\Providers\Filament;

use App\Filament\Auth\RequestPasswordReset as BaseRequestPasswordReset;
use App\Support\RateLimitKey;

/**
 * Filament's password-reset request page is also limited by the Livewire
 * trait's IP key. On Vercel that is the shared ingress proxy. Keep the
 * existing 2/minute budget but key it by the normalised email instead.
 */
class IdentityRequestPasswordReset extends BaseRequestPasswordReset
{
    protected function getRateLimitKey($method, $component = null)
    {
        $component ??= static::class;
        $email = is_array($this->data) ? ($this->data['email'] ?? '') : '';

        return 'livewire-rate-limiter:'.sha1(
            $component.'|'.$method.'|'.RateLimitKey::email('admin-password-reset', $email),
        );
    }
}
