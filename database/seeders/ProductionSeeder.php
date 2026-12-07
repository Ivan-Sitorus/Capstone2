<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\ReadsSeederEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Production install path for `vps`/`vercel`: settings plus one owner/admin.
 *
 * The password must come from an environment variable or secret store. There
 * is deliberately no fallback password. Re-running is idempotent because the
 * owner is keyed by email and an unchanged password is not re-hashed.
 */
class ProductionSeeder extends Seeder
{
    use ReadsSeederEnvironment;

    private const DEFAULT_NAME = 'Admin MinePOS';

    private const DEFAULT_EMAIL = 'admin@minepos.com';

    public function run(): void
    {
        $name = $this->seederEnvironment('MINE_OWNER_NAME')
            ?? $this->seederEnvironment('OWNER_NAME')
            ?? self::DEFAULT_NAME;

        $email = strtolower(
            $this->seederEnvironment('MINE_OWNER_EMAIL')
            ?? $this->seederEnvironment('OWNER_EMAIL')
            ?? self::DEFAULT_EMAIL,
        );

        $password = $this->seederEnvironment('MINE_OWNER_PASSWORD')
            ?? $this->seederEnvironment('OWNER_PASSWORD')
            ?? $this->seederEnvironment('ADMIN_PASSWORD');

        $owner = User::where('email', $email)->first();
        $existingHash = $owner === null ? null : (string) $owner->getRawOriginal('password');
        $missingPassword = $existingHash === null || $existingHash === '';
        $insecureDefault = $existingHash !== null
            && $existingHash !== ''
            && Hash::check('password', $existingHash);

        if (($owner === null || $missingPassword || $insecureDefault) && $password === null) {
            throw new RuntimeException(
                'ProductionSeeder requires MINE_OWNER_PASSWORD (or OWNER_PASSWORD/ADMIN_PASSWORD) '
                .'via environment/secret; refusing to create a default password.'
            );
        }

        $this->call(SettingSeeder::class);

        $owner ??= new User(['email' => $email]);
        $owner->name = $name;
        $owner->role = 'admin';
        $owner->status = 'active';
        $owner->must_change_password = false;

        if ($password !== null
            && ($existingHash === null || $existingHash === '' || ! Hash::check($password, $existingHash))) {
            $owner->password = $password;
        }

        if ($owner->exists && ! $owner->isDirty()) {
            $this->command?->info("Production owner already present: {$email}");

            return;
        }

        $owner->save();
        $this->command?->info("Production owner ready: {$email}");
    }
}
