<?php

namespace Tests\Feature\Profile;

use App\Enums\Capability;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use RuntimeException;
use Tests\TestCase;

class CapabilityEnumTest extends TestCase
{
    public function test_enum_lists_exactly_the_thirteen_p0_03_capabilities(): void
    {
        $this->assertSame([
            'customer_web',
            'customer_api',
            'receipt',
            'qris_proof',
            'image_upload',
            'exports',
            'datamining_run',
            'datamining_snapshot',
            'filament',
            'queue',
            'scheduler',
            'auth',
            'admin_lite',
        ], Capability::values());
    }

    public function test_config_keys_match_enum_values_for_every_profile(): void
    {
        foreach (Profile::cases() as $profile) {
            $keys = array_keys(config("profiles.profiles.{$profile->value}.capabilities", []));

            $this->assertSame(
                Capability::values(),
                $keys,
                "Config keys for profile [{$profile->value}] must match App\\Enums\\Capability.",
            );
        }
    }

    public function test_every_capability_is_explicit_and_boolean_for_every_profile(): void
    {
        foreach (Profile::cases() as $profile) {
            $capabilities = config("profiles.profiles.{$profile->value}.capabilities", []);

            $this->assertCount(count(Capability::cases()), $capabilities);

            foreach (Capability::cases() as $capability) {
                $this->assertArrayHasKey(
                    $capability->value,
                    $capabilities,
                    "Profile [{$profile->value}] is missing capability [{$capability->value}].",
                );
                $this->assertIsBool(
                    $capabilities[$capability->value],
                    "Capability [{$profile->value}.{$capability->value}] must be a boolean.",
                );
            }
        }
    }

    public function test_android_disables_customer_surfaces_while_server_profiles_enable_them(): void
    {
        $vps = $this->managerFor(Profile::Vps);
        $vercel = $this->managerFor(Profile::Vercel);
        $android = $this->managerFor(Profile::Android);

        foreach ([Capability::CustomerWeb, Capability::CustomerApi] as $capability) {
            $this->assertTrue($vps->can($capability), "vps.{$capability->value} must be enabled.");
            $this->assertTrue($vercel->can($capability), "vercel.{$capability->value} must be enabled.");
            $this->assertFalse($android->can($capability), "android.{$capability->value} must be disabled.");
            $this->assertFalse($android->can($capability->value), "android.{$capability->value} must fail closed as a string too.");
        }
    }

    public function test_exports_capability_matrix_is_vps_vercel_enabled_and_android_cut(): void
    {
        $this->assertSame([
            'vps' => true,
            'vercel' => true,
            'android' => false,
        ], [
            'vps' => $this->managerFor(Profile::Vps)->can(Capability::Exports),
            'vercel' => $this->managerFor(Profile::Vercel)->can(Capability::Exports),
            'android' => $this->managerFor(Profile::Android)->can(Capability::Exports),
        ]);
    }

    public function test_enum_and_string_lookups_return_the_same_value_for_every_profile(): void
    {
        foreach (Profile::cases() as $profile) {
            $manager = $this->managerFor($profile);
            $configured = config("profiles.profiles.{$profile->value}.capabilities");

            foreach (Capability::cases() as $capability) {
                $this->assertSame(
                    $configured[$capability->value],
                    $manager->can($capability),
                    "Enum lookup mismatch for [{$profile->value}.{$capability->value}].",
                );
                $this->assertSame(
                    $manager->can($capability),
                    $manager->capability($capability->value),
                    "String lookup mismatch for [{$profile->value}.{$capability->value}].",
                );
            }

            $this->assertSame(Capability::values(), array_keys($manager->capabilities()));
        }
    }

    public function test_unknown_capability_fails_closed_for_every_profile(): void
    {
        foreach (Profile::cases() as $profile) {
            $manager = $this->managerFor($profile);

            $this->assertFalse($manager->can('unknown_capability'));
            $this->assertFalse($manager->capability('unknown_capability'));
            $this->assertFalse($manager->can(''));
            $this->assertFalse($manager->can('CUSTOMER_WEB'));
            $this->assertFalse($manager->can('qris_proof_upload'));
        }
    }

    public function test_unknown_capability_key_is_rejected_at_construction(): void
    {
        $matrix = config('profiles.profiles');
        $matrix['vps']['capabilities']['qris_proof_upload'] = true;

        $this->expectException(RuntimeException::class);

        new ProfileManager(Profile::Vps, $matrix);
    }

    public function test_enum_cannot_be_created_from_an_unregistered_key(): void
    {
        $this->assertNull(Capability::tryFrom('unknown_capability'));
        $this->assertNull(Capability::tryFrom('qris_proof_upload'));
    }

    private function managerFor(Profile $profile): ProfileManager
    {
        config(['profiles.active' => $profile->value]);
        $this->app->forgetInstance(ProfileManager::class);

        return $this->app->make(ProfileManager::class);
    }
}
