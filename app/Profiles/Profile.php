<?php

namespace App\Profiles;

use RuntimeException;

/**
 * Profil deployment MinePOS.
 *
 * Nilai aktif hanya dibaca dari config('profiles.active'); enum ini tidak
 * membaca env secara langsung supaya tetap konsisten saat config di-cache.
 */
enum Profile: string
{
    case Vps = 'vps';
    case Vercel = 'vercel';
    case Android = 'android';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $profile): string => $profile->value,
            self::cases(),
        );
    }

    /**
     * Resolusi profil dari config, dengan default vps hanya untuk local/testing
     * ketika APP_PROFILE benar-benar kosong.
     */
    public static function fromConfig(): self
    {
        return self::resolve(config('profiles.active'), app()->environment());
    }

    private static function resolve(mixed $value, string $environment): self
    {
        if ($value === null || $value === '') {
            if (in_array($environment, ['local', 'testing'], true)) {
                return self::Vps;
            }

            throw new RuntimeException(sprintf(
                'APP_PROFILE is required in the [%s] environment. Valid values are: %s.',
                $environment,
                implode(', ', self::values()),
            ));
        }

        if (is_string($value) && ($profile = self::tryFrom($value)) !== null) {
            return $profile;
        }

        throw new RuntimeException(sprintf(
            'Invalid APP_PROFILE [%s]. Valid values are: %s.',
            is_string($value) ? $value : get_debug_type($value),
            implode(', ', self::values()),
        ));
    }
}
