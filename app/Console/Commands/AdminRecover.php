<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Auth\PasswordResetService;
use App\Support\LocalConsoleGuard;
use Illuminate\Console\Command;

/**
 * Pemulihan offline untuk admin tanpa akses email. Hanya berjalan dari CLI dan
 * hanya di lingkungan local/testing.
 */
class AdminRecover extends Command
{
    protected $signature = 'admin:recover {email : Email admin aktif}';

    protected $description = 'Setel kata sandi sementara admin dan wajibkan ganti saat login (local/testing, CLI saja)';

    public function handle(PasswordResetService $passwords): int
    {
        if (! LocalConsoleGuard::allows($this->laravel->runningInConsole(), $this->laravel->environment())) {
            $this->error('admin:recover hanya boleh dijalankan dari CLI pada lingkungan local/testing.');

            return self::FAILURE;
        }

        $admin = User::query()
            ->where('email', (string) $this->argument('email'))
            ->where('role', UserRole::Admin->value)
            ->where('status', UserStatus::Active->value)
            ->first();

        if (! $admin) {
            $this->error('Admin aktif dengan email tersebut tidak ditemukan.');

            return self::FAILURE;
        }

        $temporaryPassword = $passwords->resetToTemporaryPassword($admin);

        $this->info("Kata sandi sementara untuk {$admin->email}: {$temporaryPassword}");
        $this->warn('Tampilkan sekali saja. Pengguna wajib mengganti kata sandi setelah login.');

        return self::SUCCESS;
    }
}
