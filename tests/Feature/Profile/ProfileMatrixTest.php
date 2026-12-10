<?php

namespace Tests\Feature\Profile;

use App\Enums\Capability;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use RuntimeException;
use Tests\TestCase;

class ProfileMatrixTest extends TestCase
{
    public function test_config_defines_all_thirteen_capabilities_as_booleans_for_every_profile(): void
    {
        $matrix = config('profiles.profiles');

        $this->assertIsArray($matrix);
        $this->assertSame(['vps', 'vercel', 'android'], array_keys($matrix));

        foreach (Profile::cases() as $profile) {
            $capabilities = $matrix[$profile->value]['capabilities'] ?? null;

            $this->assertIsArray($capabilities);

            $this->assertEqualsCanonicalizing(
                Capability::values(),
                array_keys($capabilities),
                "Profile [{$profile->value}] must contain exactly the registered capabilities.",
            );

            $this->assertCount(13, $capabilities);

            foreach ($capabilities as $capability => $enabled) {
                $this->assertIsBool(
                    $enabled,
                    "Capability [{$profile->value}.{$capability}] must be a boolean.",
                );
            }
        }
    }

    public function test_every_profile_matches_the_p0_03_capability_matrix(): void
    {
        $expected = [
            'vps' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => true,
                'datamining_run' => true,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => true,
                'scheduler' => true,
                'auth' => true,
                'admin_lite' => false,
            ],
            'vercel' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => true,
                'datamining_run' => true,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => false,
                'scheduler' => false,
                'auth' => true,
                'admin_lite' => false,
            ],
            'android' => [
                'customer_web' => false,
                'customer_api' => false,
                'receipt' => false,
                'qris_proof' => false,
                'image_upload' => false,
                'exports' => false,
                'datamining_run' => false,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => false,
                'scheduler' => false,
                'auth' => false,
                'admin_lite' => false,
            ],
        ];

        foreach (Profile::cases() as $profile) {
            $manager = $this->managerFor($profile);

            $this->assertSame($profile, $manager->current());
            $this->assertSame($expected[$profile->value], $manager->capabilities());

            foreach ($expected[$profile->value] as $capability => $enabled) {
                $this->assertSame(
                    $enabled,
                    $manager->capability($capability),
                    "Capability [{$profile->value}.{$capability}] does not match P0-03.",
                );
                $this->assertSame($enabled, $manager->can($capability));
            }
        }
    }

    public function test_unknown_capability_and_unknown_profile_fail_closed(): void
    {
        $manager = $this->managerFor(Profile::Vps);

        $this->assertFalse($manager->capability('unknown_capability'));
        $this->assertFalse($manager->can('unknown_capability'));
        $this->assertFalse($manager->capability(''));
        $this->assertFalse($manager->is('unknown'));
        $this->assertFalse($manager->is('VPS'));

        $this->assertTrue($manager->is('vps'));
        $this->assertTrue($manager->is(Profile::Vps));
    }

    public function test_manager_profile_is_immutable_after_construction(): void
    {
        $manager = $this->managerFor(Profile::Vps);

        config(['profiles.active' => 'android']);

        $this->assertSame(Profile::Vps, $manager->current());
        $this->assertTrue($manager->isVps());
        $this->assertFalse($manager->isAndroid());
        $this->assertTrue($manager->capability('customer_web'));
    }

    public function test_missing_capability_key_fails_closed_at_construction(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            unset($matrix['android']['capabilities']['queue']);
        });
    }

    public function test_unknown_capability_key_fails_closed_at_construction(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            $matrix['vps']['capabilities']['image_upload_v2'] = true;
        });
    }

    public function test_non_boolean_capability_fails_closed_at_construction(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            $matrix['vercel']['capabilities']['queue'] = 'true';
        });
    }

    public function test_missing_profile_fails_closed_at_construction(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            unset($matrix['android']);
        });
    }

    public function test_unknown_profile_fails_closed_at_construction(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            $matrix['staging'] = $matrix['vps'];
        });
    }

    public function test_filament_and_admin_lite_are_mutually_exclusive(): void
    {
        $this->assertMatrixRejected(function (array &$matrix): void {
            $matrix['android']['capabilities']['admin_lite'] = true;
        });
    }

    private function managerFor(Profile $profile): ProfileManager
    {
        config(['profiles.active' => $profile->value]);
        $this->app->forgetInstance(ProfileManager::class);

        return $this->app->make(ProfileManager::class);
    }

    /**
     * @param  callable(array<string, mixed>&): void  $mutate
     */
    private function assertMatrixRejected(callable $mutate): void
    {
        $matrix = config('profiles.profiles');
        $mutate($matrix);

        $this->expectException(RuntimeException::class);

        new ProfileManager(Profile::Vps, $matrix);
    }
}
