<?php

namespace Database\Seeders;

use App\Models\User;
use App\Profiles\Profile;
use Database\Seeders\Concerns\ReadsSeederEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Android install path: one auto-login owner plus the minimal persisted
 * settings. Deliberately seeds no menu/order/stock demo data.
 *
 * Restricted to the `android` deployment profile: running it on vps/vercel
 * would create an active owner with the known Android auto-login identity.
 *
 * The device owner is identified by ANDROID_OWNER_NAME / ANDROID_OWNER_EMAIL.
 * A random 64-character password is stored because the AndroidOwnerLogin
 * middleware authenticates the owner without asking for it; it is never
 * printed. `must_change_password` stays false so the owner is not redirected
 * to a password screen that Android does not register.
 *
 * Re-running is non-clobbering: an existing owner keeps its name/role/status,
 * settings are only filled when missing or empty, and the password is only
 * updated when explicitly configured and changed (or when the stored hash is
 * missing/known-default).
 */
class AndroidSeeder extends Seeder
{
    use ReadsSeederEnvironment;

    private const DEFAULT_NAME = 'Pemilik MinePOS';

    private const DEFAULT_EMAIL = 'owner@minepos.local';

    public function run(): void
    {
        $profile = Profile::fromConfig();

        if ($profile !== Profile::Android) {
            throw new RuntimeException(
                'AndroidSeeder is restricted to the android profile; '
                ."current profile is [{$profile->value}]. Use ProductionSeeder for vps/vercel."
            );
        }

        $name = $this->seederEnvironment('ANDROID_OWNER_NAME')
            ?? ((string) config('auth.android_owner.name') ?: self::DEFAULT_NAME);

        $email = strtolower(
            $this->seederEnvironment('ANDROID_OWNER_EMAIL')
            ?? ((string) config('auth.android_owner.email') ?: self::DEFAULT_EMAIL),
        );

        $configuredPassword = $this->seederEnvironment('ANDROID_OWNER_PASSWORD');

        $owner = User::where('email', $email)->first();

        if ($owner === null) {
            $owner = new User(['email' => $email]);
            $owner->name = $name;
            $owner->role = 'admin';
            $owner->status = 'active';
            $owner->must_change_password = false;
            $owner->password = $configuredPassword ?? Str::password(64);
            $owner->save();
        } else {
            $existingHash = (string) $owner->getRawOriginal('password');
            $missingHash = $existingHash === '';

            if ($configuredPassword !== null
                && ($missingHash || ! Hash::check($configuredPassword, $existingHash))) {
                $owner->password = $configuredPassword;
            } elseif ($missingHash || Hash::check('password', $existingHash)) {
                // Never keep a known/default password on an auto-login owner.
                $owner->password = $configuredPassword ?? Str::password(64);
            }

            if ($owner->isDirty()) {
                $owner->save();
            }
        }

        $this->call(SettingSeeder::class);

        $this->command?->info("Android owner ready for auto-login: {$email}");
    }
}
