<?php

namespace Tests\Feature\Profile;

use App\Profiles\Profile;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    public function test_profile_values_are_exact_and_case_sensitive(): void
    {
        $this->assertSame(['vps', 'vercel', 'android'], Profile::values());
    }

    public function test_each_valid_profile_is_resolved_from_config(): void
    {
        foreach (Profile::cases() as $profile) {
            config(['profiles.active' => $profile->value]);

            $this->assertSame($profile, Profile::fromConfig());
        }
    }

    public function test_missing_profile_defaults_to_vps_in_testing(): void
    {
        config(['profiles.active' => null]);

        $this->assertSame(Profile::Vps, Profile::fromConfig());
    }

    public function test_empty_profile_defaults_to_vps_in_local(): void
    {
        $this->app['env'] = 'local';
        config(['profiles.active' => '']);

        $this->assertSame(Profile::Vps, Profile::fromConfig());
    }

    public function test_missing_profile_in_production_fails_with_valid_values(): void
    {
        $this->app['env'] = 'production';
        config(['profiles.active' => null]);

        $this->assertResolutionFails('APP_PROFILE is required');
    }

    public function test_empty_profile_in_production_fails_with_valid_values(): void
    {
        $this->app['env'] = 'production';
        config(['profiles.active' => '']);

        $this->assertResolutionFails('APP_PROFILE is required');
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_profile_value_fails_in_testing(string $value): void
    {
        config(['profiles.active' => $value]);

        $this->assertResolutionFails('Invalid APP_PROFILE');
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_profile_value_fails_in_production(string $value): void
    {
        $this->app['env'] = 'production';
        config(['profiles.active' => $value]);

        $this->assertResolutionFails('Invalid APP_PROFILE');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidValues(): array
    {
        return [
            'unknown' => ['invalid'],
            'uppercase vps' => ['VPS'],
            'title-case vercel' => ['Vercel'],
            'uppercase android' => ['ANDROID'],
            'whitespace only' => [' '],
            'leading space' => [' vps'],
            'trailing space' => ['vps '],
        ];
    }

    private function assertResolutionFails(string $messageFragment): void
    {
        try {
            Profile::fromConfig();
            $this->fail('Expected APP_PROFILE resolution to throw.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($messageFragment, $exception->getMessage());
            $this->assertStringContainsString('vps', $exception->getMessage());
            $this->assertStringContainsString('vercel', $exception->getMessage());
            $this->assertStringContainsString('android', $exception->getMessage());
        }
    }
}
