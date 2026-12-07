<?php

namespace Tests\Feature\Datamining;

use App\Enums\Capability;
use App\Jobs\RunDataMiningJob;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use Tests\TestCase;

class DataminingProfileConfigTest extends TestCase
{
    public function test_profile_timeout_retry_backoff_and_queue_contract(): void
    {
        $vps = $this->configForProfile('vps');
        $this->assertTrue($vps['profiles']['vps']['job_enabled']);
        $this->assertSame('datamining', $vps['profiles']['vps']['queue']);
        $this->assertSame(900, $vps['profiles']['vps']['timeout']);
        $this->assertSame(1, $vps['profiles']['vps']['tries']);
        $this->assertSame(60, $vps['profiles']['vps']['backoff']);
        $this->assertSame(900, $vps['timeout']);
        $this->assertSame(1, $vps['tries']);
        $this->assertSame(60, $vps['backoff']);
        $this->assertSame('datamining', $vps['queue']);

        $vercel = $this->configForProfile('vercel');
        $this->assertTrue($vercel['profiles']['vercel']['job_enabled']);
        $this->assertSame('datamining', $vercel['profiles']['vercel']['queue']);
        $this->assertLessThanOrEqual(780, $vercel['profiles']['vercel']['timeout']);
        $this->assertSame(780, $vercel['profiles']['vercel']['timeout']);
        $this->assertSame(1, $vercel['profiles']['vercel']['tries']);
        $this->assertSame($vercel['profiles']['vercel']['timeout'], $vercel['timeout']);

        $android = $this->configForProfile('android');
        $this->assertFalse($android['profiles']['android']['job_enabled']);
        $this->assertSame(0, $android['profiles']['android']['timeout']);
        $this->assertSame(0, $android['profiles']['android']['tries']);
        $this->assertSame(0, $android['profiles']['android']['backoff']);
        $this->assertSame(0, $android['timeout']);
        $this->assertSame(0, $android['tries']);
        $this->assertSame(0, $android['backoff']);
        $this->assertSame('datamining', $android['queue']);
    }

    public function test_vercel_timeout_is_hard_capped_at_780_even_when_env_asks_for_more(): void
    {
        $vercel = $this->configForProfile('vercel', [
            'DATAMINING_TIMEOUT' => '1800',
        ]);

        $this->assertSame(780, $vercel['profiles']['vercel']['timeout']);
        $this->assertSame(780, $vercel['timeout']);
    }

    public function test_job_reads_timeout_tries_and_backoff_from_the_active_profile(): void
    {
        config(['profiles.active' => Profile::Vps->value]);
        $vpsJob = new RunDataMiningJob(1, 'datamining:test');
        $this->assertSame(900, $vpsJob->timeout);
        $this->assertSame(1, $vpsJob->tries);
        $this->assertSame(60, $vpsJob->backoff);
        $this->assertSame('datamining', $vpsJob->queue);

        config(['profiles.active' => Profile::Vercel->value]);
        $vercelJob = new RunDataMiningJob(2, 'datamining:test');
        $this->assertSame(780, $vercelJob->timeout);
        $this->assertLessThanOrEqual(780, $vercelJob->timeout);
        $this->assertSame(1, $vercelJob->tries);
        $this->assertSame('datamining', $vercelJob->queue);

        config(['profiles.active' => Profile::Android->value]);
        $androidJob = new RunDataMiningJob(3, 'datamining:test');
        $this->assertSame('datamining', $androidJob->queue);
        $this->assertSame(1, $androidJob->tries);
        $this->assertSame(0, $androidJob->backoff);
    }

    public function test_android_profile_has_no_datamining_run_or_queue_capability(): void
    {
        config(['profiles.active' => Profile::Android->value]);
        $this->app->forgetInstance(ProfileManager::class);

        /** @var ProfileManager $manager */
        $manager = $this->app->make(ProfileManager::class);

        $this->assertFalse($manager->capability(Capability::DataminingRun));
        $this->assertFalse($manager->capability(Capability::Queue));
        $this->assertFalse(config('datamining.profiles.android.job_enabled'));
    }

    public function test_job_caps_vercel_timeout_even_if_profile_config_is_misconfigured(): void
    {
        config([
            'profiles.active' => Profile::Vercel->value,
            'datamining.profiles.vercel.timeout' => 900,
        ]);

        $job = new RunDataMiningJob(1, 'datamining:test');

        $this->assertSame(780, $job->timeout);
        $this->assertLessThanOrEqual(780, $job->timeout);
    }

    /**
     * Muat file config langsung dengan environment yang dikontrol test,
     * sehingga nilai turunan APP_PROFILE bisa diverifikasi tanpa boot ulang.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, mixed>
     */
    private function configForProfile(string $profile, array $overrides = []): array
    {
        $server = $_SERVER;
        $env = $_ENV;

        try {
            $_SERVER['APP_PROFILE'] = $profile;
            $_ENV['APP_PROFILE'] = $profile;

            foreach ($overrides as $key => $value) {
                $_SERVER[$key] = $value;
                $_ENV[$key] = $value;
            }

            return require base_path('config/datamining.php');
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }
    }
}
