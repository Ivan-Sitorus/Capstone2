<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\ReadsSeederEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Android install path: one auto-login owner plus the minimal persisted
 * settings. Deliberately seeds no menu/order/stock demo data.
 *
 * The device owner is identified by ANDROID_OWNER_NAME / ANDROID_OWNER_EMAIL.
 * A random 64-character password is stored because the AndroidOwnerLogin
 * middleware authenticates the owner without asking for it; it is never
 * printed. `must_change_password` stays false so the owner is not redirected
 * to a password screen that Android does not register.
 */
class AndroidSeeder extends Seeder
{
    use ReadsSeederEnvironment;

    private const DEFAULT_NAME = 'Pemilik MinePOS';

    private const DEFAULT_EMAIL = 'owner@minepos.local';

    public function run(): void
    {
        $name = $this->seederEnvironment('ANDROID_OWNER_NAME')
            ?? ((string) config('auth.android_owner.name') ?: self::DEFAULT_NAME);

        $email = strtolower(
            $this->seederEnvironment('ANDROID_OWNER_EMAIL')
            ?? ((string) config('auth.android_owner.email') ?: self::DEFAULT_EMAIL),
        );

        $configuredPassword = $this->seederEnvironment('ANDROID_OWNER_PASSWORD');

        $owner = User::where('email', $email)->first();
        $existingHash = $owner === null ? null : (string) $owner->getRawOriginal('password');

        if ($owner === null) {
            $owner = new User(['email' => $email]);
            $owner->password = $configuredPassword ?? Str::password(64);
        } elseif ($configuredPassword !== null && ! Hash::check($configuredPassword, (string) $existingHash)) {
            $owner->password = $configuredPassword;
        } elseif ($existingHash === null || $existingHash === '' || Hash::check('password', $existingHash)) {
            // Never keep a known/default password on an auto-login owner.
            $owner->password = $configuredPassword ?? Str::password(64);
        }

        $owner->name = $name;
        $owner->role = 'admin';
        $owner->status = 'active';
        $owner->must_change_password = false;

        if (! $owner->exists || $owner->isDirty()) {
            $owner->save();
        }

        $this->call(SettingSeeder::class);

        $this->command?->info("Android owner ready for auto-login: {$email}");
    }
}
