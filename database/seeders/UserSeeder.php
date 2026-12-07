<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\ReadsSeederEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo/local users only. Production uses ProductionSeeder, which requires an
 * explicit owner password from the environment/secret store.
 */
class UserSeeder extends Seeder
{
    use ReadsSeederEnvironment;

    /**
     * @var array<int, array{name: string, email: string, role: string}>
     */
    private const USERS = [
        ['name' => 'Admin MinePOS', 'email' => 'admin@minepos.com', 'role' => 'admin'],
        ['name' => 'Ahmad Kasir', 'email' => 'kasir@minepos.com', 'role' => 'cashier'],
        ['name' => 'Siti Kasir', 'email' => 'siti@minepos.com', 'role' => 'cashier'],
        ['name' => 'Budi Kasir', 'email' => 'budi@minepos.com', 'role' => 'cashier'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'UserSeeder is demo/local-only and refuses to run outside local/testing. '
                .'Use ProductionSeeder for production owner accounts.'
            );
        }

        $configuredPassword = $this->seederEnvironment('DEMO_PASSWORD');
        $plainPassword = $configuredPassword ?? Str::password(24);
        $credentials = [];

        foreach (self::USERS as $definition) {
            $user = User::firstOrNew(['email' => $definition['email']]);
            $user->name = $definition['name'];
            $user->role = $definition['role'];
            $user->status = 'active';
            $user->must_change_password = false;

            $existingHash = (string) $user->getRawOriginal('password');
            $insecureDefault = $user->exists
                && $existingHash !== ''
                && Hash::check('password', $existingHash);
            $needsConfiguredPassword = $configuredPassword !== null
                && ! Hash::check($configuredPassword, $existingHash);

            if (! $user->exists || $insecureDefault || $needsConfiguredPassword) {
                $user->password = $plainPassword;
                $credentials[] = [$definition['email'], $definition['role'], $plainPassword];
            }

            if (! $user->exists || $user->isDirty()) {
                $user->save();
            }
        }

        // One table per run, not one line per user: a demo password is rotated
        // on creation and only printed when a credential actually changed.
        if ($credentials !== []) {
            $this->command?->info('Demo credentials (rotated this run; save the password now):');
            $this->command?->table(['Email', 'Role', 'Password'], $credentials);
        }
    }
}
