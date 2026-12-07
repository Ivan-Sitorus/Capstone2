<?php

namespace App\Profiles;

use App\Enums\Capability;
use RuntimeException;

/**
 * Pembaca profil dan matriks capability yang immutable selama satu request.
 *
 * Manager divalidasi saat dibuat: seluruh profil dan capability wajib lengkap,
 * bertipe boolean, dan tidak memuat key asing. Lookup capability yang tidak
 * terdaftar mengembalikan false (fail closed).
 */
final class ProfileManager
{
    private readonly Profile $profile;

    /**
     * @var array<string, array<string, bool>>
     */
    private readonly array $matrix;

    /**
     * @param  array<string, mixed>  $matrix
     */
    public function __construct(Profile $profile, array $matrix)
    {
        $this->profile = $profile;
        $this->matrix = self::validateMatrix($matrix);
    }

    public function current(): Profile
    {
        return $this->profile;
    }

    public function is(Profile|string $profile): bool
    {
        if (is_string($profile)) {
            $profile = Profile::tryFrom($profile);
        }

        return $profile !== null && $this->profile === $profile;
    }

    public function isVps(): bool
    {
        return $this->profile === Profile::Vps;
    }

    public function isVercel(): bool
    {
        return $this->profile === Profile::Vercel;
    }

    public function isAndroid(): bool
    {
        return $this->profile === Profile::Android;
    }

    /**
     * Capability yang tidak terdaftar selalu false, bukan default terbuka.
     */
    public function capability(Capability|string $capability): bool
    {
        $capability = is_string($capability)
            ? Capability::tryFrom($capability)
            : $capability;

        if (! $capability instanceof Capability) {
            return false;
        }

        return $this->matrix[$this->profile->value][$capability->value];
    }

    /**
     * Alias eksplisit untuk pemakaian di gate UI/service.
     */
    public function can(Capability|string $capability): bool
    {
        return $this->capability($capability);
    }

    /**
     * @return array<string, bool>
     */
    public function capabilities(): array
    {
        return $this->matrix[$this->profile->value];
    }

    /**
     * @param  array<string, mixed>  $matrix
     * @return array<string, array<string, bool>>
     */
    private static function validateMatrix(array $matrix): array
    {
        $profiles = Profile::values();
        $capabilitiesRegistry = Capability::values();
        $unknownProfiles = array_diff(array_keys($matrix), $profiles);
        $missingProfiles = array_diff($profiles, array_keys($matrix));

        if ($unknownProfiles !== [] || $missingProfiles !== []) {
            throw new RuntimeException(sprintf(
                'config/profiles.php must define exactly these profiles: %s. Unknown: [%s]; missing: [%s].',
                implode(', ', $profiles),
                implode(', ', $unknownProfiles),
                implode(', ', $missingProfiles),
            ));
        }

        $validated = [];

        foreach ($profiles as $profile) {
            $profileConfig = $matrix[$profile];

            if (! is_array($profileConfig)) {
                throw new RuntimeException("Config for profile [{$profile}] must be an array.");
            }

            if (! array_key_exists('capabilities', $profileConfig)) {
                throw new RuntimeException("Config for profile [{$profile}] must contain a [capabilities] map.");
            }

            $capabilities = $profileConfig['capabilities'];

            if (! is_array($capabilities)) {
                throw new RuntimeException("Capabilities for profile [{$profile}] must be an array.");
            }

            $unknown = array_diff(array_keys($capabilities), $capabilitiesRegistry);
            $missing = array_diff($capabilitiesRegistry, array_keys($capabilities));

            if ($unknown !== [] || $missing !== []) {
                throw new RuntimeException(sprintf(
                    'Capability matrix for profile [%s] must contain exactly the %d registered capabilities. Unknown: [%s]; missing: [%s].',
                    $profile,
                    count($capabilitiesRegistry),
                    implode(', ', $unknown),
                    implode(', ', $missing),
                ));
            }

            $normalized = [];

            foreach ($capabilitiesRegistry as $capability) {
                $value = $capabilities[$capability];

                if (! is_bool($value)) {
                    throw new RuntimeException(sprintf(
                        'Capability [%s.%s] must be a boolean, %s given.',
                        $profile,
                        $capability,
                        get_debug_type($value),
                    ));
                }

                $normalized[$capability] = $value;
            }

            if ($normalized['filament'] && $normalized['admin_lite']) {
                throw new RuntimeException(sprintf(
                    'Capabilities [filament] and [admin_lite] are mutually exclusive for profile [%s].',
                    $profile,
                ));
            }

            $validated[$profile] = $normalized;
        }

        return $validated;
    }
}
