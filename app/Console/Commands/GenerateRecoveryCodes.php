<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\RecoveryCodeService;
use Illuminate\Console\Command;

/**
 * Membuat ulang kode pemulihan staff dari CLI. Kode lama langsung dihapus.
 */
class GenerateRecoveryCodes extends Command
{
    protected $signature = 'recovery-codes:generate {email : Email staff} {--count=8 : Jumlah kode baru}';

    protected $description = 'Buat ulang kode pemulihan sekali pakai untuk akun staff';

    public function handle(RecoveryCodeService $codes): int
    {
        $user = User::query()
            ->where('email', (string) $this->argument('email'))
            ->whereIn('role', [UserRole::Admin->value, UserRole::Cashier->value])
            ->first();

        if (! $user) {
            $this->error('Akun staff dengan email tersebut tidak ditemukan.');

            return self::FAILURE;
        }

        $count = max(1, min(20, (int) $this->option('count')));
        $generated = $codes->generate($user, null, $count);

        $this->info("Kode pemulihan baru untuk {$user->email} (tampilkan sekali, kode lama tidak berlaku):");

        foreach ($generated as $code) {
            $this->line($code);
        }

        return self::SUCCESS;
    }
}
