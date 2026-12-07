<?php

namespace App\Providers;

use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Memvalidasi APP_PROFILE dan matriks capability saat boot.
 *
 * Nilai hilang/tidak valid tidak pernah jatuh ke default di production;
 * aplikasi berhenti sebelum memilih database, storage, queue, atau route.
 */
class ProfileServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProfileManager::class, function (Application $app): ProfileManager {
            $config = $app->make('config');

            return new ProfileManager(
                Profile::fromConfig(),
                $config->get('profiles.profiles', []),
            );
        });
    }

    public function boot(): void
    {
        // Resolusi singleton saat boot membuat APP_PROFILE yang hilang atau
        // invalid menghentikan aplikasi, bukan memilih profil diam-diam.
        $this->app->make(ProfileManager::class);
    }
}
