<?php

namespace App\Support;

/**
 * Perintah pemulihan admin memakai kata sandi sementara, jadi hanya boleh
 * dijalankan dari CLI pada lingkungan pengembangan. Ini mencegah pemanggilan
 * lewat HTTP (mis. Artisan::call dari route) dan mencegahnya di production.
 */
class LocalConsoleGuard
{
    /**
     * @param  list<string>  $allowedEnvironments
     */
    public static function allows(bool $runningInConsole, string $environment, array $allowedEnvironments = ['local', 'testing']): bool
    {
        return $runningInConsole && in_array($environment, $allowedEnvironments, true);
    }
}
