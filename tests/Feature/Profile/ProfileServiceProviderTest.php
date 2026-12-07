<?php

namespace Tests\Feature\Profile;

use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use App\Providers\ProfileServiceProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProfileServiceProviderTest extends TestCase
{
    public function test_provider_is_registered_and_binds_profile_manager_as_singleton(): void
    {
        $this->assertNotNull($this->app->getProvider(ProfileServiceProvider::class));

        $manager = $this->app->make(ProfileManager::class);

        $this->assertInstanceOf(ProfileManager::class, $manager);
        $this->assertSame($manager, $this->app->make(ProfileManager::class));
        $this->assertSame(Profile::Vps, $manager->current());
        $this->assertTrue($manager->isVps());
        $this->assertTrue($manager->capability('customer_web'));
    }

    public function test_invalid_app_profile_fails_application_boot(): void
    {
        $process = $this->artisanAbout([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'invalid',
        ]);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertGreaterThan(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('Invalid APP_PROFILE [invalid]', $output);
        $this->assertStringContainsString('vps, vercel, android', $output);
    }

    public function test_missing_app_profile_in_production_fails_application_boot(): void
    {
        $process = $this->artisanAbout([
            'APP_ENV' => 'production',
            'APP_PROFILE' => false,
        ]);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertGreaterThan(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('APP_PROFILE is required', $output);
        $this->assertStringContainsString('vps, vercel, android', $output);
    }

    public function test_valid_app_profile_boots_in_production(): void
    {
        $process = $this->artisanAbout([
            'APP_ENV' => 'production',
            'APP_PROFILE' => 'vercel',
        ]);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $output);
    }

    /**
     * @param  array<string, string|false>  $environment
     */
    private function artisanAbout(array $environment): Process
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'about', '--only=environment'],
            base_path(),
            $environment,
            null,
            60,
        );

        $process->run();

        return $process;
    }
}
