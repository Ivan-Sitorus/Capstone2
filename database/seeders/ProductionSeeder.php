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
 * is deliberately no fallback password. Re-running is non-clobbering: an
 * existing owner keeps its name/role/status, settings are only filled when
 * missing or empty, and the password is only updated when an explicitly
 * configured value changed.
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

        if ($owner === null) {
            $owner = new User(['email' => $email]);
            $owner->name = $name;
            $owner->role = 'admin';
            $owner->status = 'active';
            $owner->must_change_password = false;
            $owner->password = $password;

            $owner->save();
            $this->command?->info("Production owner ready: {$email}");

            return;
        }

        // Existing owner: never reset name/role/status/must_change_password.
        if ($password !== null
            && ($existingHash === null || $existingHash === '' || ! Hash::check($password, $existingHash))) {
            $owner->password = $password;
            $owner->save();
            $this->command?->info("Production owner password updated: {$email}");

            return;
        }

        $this->command?->info("Production owner already present: {$email}");
    }
}
