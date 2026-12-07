<?php

namespace Tests\Feature\Profile;

use App\Enums\Capability;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use App\Support\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeatureTest extends TestCase
{
    /**
     * Allowlist kill switch P0-03, dalam urutan config/features.php.
     *
     * @var list<string>
     */
    private const FLAGS = [
        'customer_web',
        'customer_api',
        'qris_proof',
        'receipt_whatsapp',
        'datamining',
        'exports',
    ];

    public function test_config_features_contains_exactly_the_six_flag_allowlist(): void
    {
        $this->assertSame(self::FLAGS, array_keys(config('features')));
        $this->assertArrayNotHasKey('prophet', config('features'));
    }

    #[DataProvider('flagCapabilityMap')]
    public function test_flag_follows_only_its_mapped_capability(string $flag, string $capability): void
    {
        $this->bindEnabledCapabilities([$capability]);

        $this->assertTrue(
            Feature::enabled($flag),
            "Flag [{$flag}] harus mengikuti capability [{$capability}].",
        );

        foreach (array_diff(self::FLAGS, [$flag]) as $other) {
            $this->assertFalse(
                Feature::enabled($other),
                "Flag [{$other}] tidak boleh ikut aktif saat hanya [{$capability}] yang aktif.",
            );
        }
    }

    #[DataProvider('flagCapabilityMap')]
    public function test_flag_is_disabled_when_its_mapped_capability_is_cut(string $flag, string $capability): void
    {
        $this->bindEnabledCapabilities(
            array_values(array_diff(Capability::values(), [$capability])),
        );

        $this->assertFalse(
            Feature::enabled($flag),
            "Flag [{$flag}] harus mati saat capability [{$capability}] dipotong.",
        );

        // Bukti harness: flag lain yang capability-nya tetap aktif masih true.
        $other = $flag === 'customer_web' ? 'customer_api' : 'customer_web';

        $this->assertTrue(Feature::enabled($other));
    }

    public function test_android_cuts_every_flag_even_when_kill_switches_are_true(): void
    {
        $this->useProfile('android');

        foreach (self::FLAGS as $flag) {
            config(["features.{$flag}" => true]);
        }

        foreach (self::FLAGS as $flag) {
            $this->assertFalse(
                Feature::enabled($flag),
                "Flag [{$flag}] harus false di Android meskipun FEATURE_* true.",
            );
        }

        $this->assertSame(array_fill_keys(self::FLAGS, false), Feature::all());
    }

    public function test_vps_enables_every_flag_when_kill_switches_are_true(): void
    {
        $this->useProfile('vps');

        foreach (self::FLAGS as $flag) {
            config(["features.{$flag}" => true]);
        }

        $this->assertSame(array_fill_keys(self::FLAGS, true), Feature::all());
    }

    public function test_vercel_follows_conditional_capabilities_when_kill_switches_are_true(): void
    {
        $this->useProfile('vercel');

        foreach (self::FLAGS as $flag) {
            config(["features.{$flag}" => true]);
        }

        // Vercel memotong exports dan datamining_run secara default (P0-03).
        foreach (['customer_web', 'customer_api', 'qris_proof', 'receipt_whatsapp'] as $flag) {
            $this->assertTrue(Feature::enabled($flag), "Flag [{$flag}] harus true di Vercel.");
        }

        foreach (['datamining', 'exports'] as $flag) {
            $this->assertFalse(Feature::enabled($flag), "Flag [{$flag}] harus false di Vercel.");
        }

        $this->assertSame([
            'customer_web' => true,
            'customer_api' => true,
            'qris_proof' => true,
            'receipt_whatsapp' => true,
            'datamining' => false,
            'exports' => false,
        ], Feature::all());
    }

    public function test_kill_switch_false_wins_over_enabled_capability(): void
    {
        $this->useProfile('vps');

        foreach (self::FLAGS as $flag) {
            config(["features.{$flag}" => false]);

            $this->assertFalse(
                Feature::enabled($flag),
                "Flag [{$flag}] harus mati saat kill switch false.",
            );

            config(["features.{$flag}" => true]);
        }
    }

    #[DataProvider('unknownFlags')]
    public function test_unknown_flag_fails_closed(string $flag): void
    {
        $this->useProfile('vps');
        config(["features.{$flag}" => true]);

        $this->assertFalse(Feature::enabled($flag), "Flag [{$flag}] tidak boleh dikenal.");
        $this->assertFalse(Feature::enabled($flag, true), "Default true tidak boleh membuka [{$flag}].");
    }

    public function test_all_returns_only_the_allowlist_and_ignores_stray_keys(): void
    {
        $this->useProfile('vps');
        config([
            'features.prophet' => true,
            'features.image_upload' => true,
        ]);

        $all = Feature::all();

        $this->assertSame(self::FLAGS, array_keys($all));

        foreach ($all as $value) {
            $this->assertIsBool($value);
        }

        $this->assertFalse(Feature::enabled('image_upload'));
    }

    public function test_string_kill_switch_values_are_normalised(): void
    {
        $this->useProfile('vps');
        config([
            'features.customer_web' => 'false',
            'features.customer_api' => '0',
            'features.qris_proof' => 'off',
            'features.receipt_whatsapp' => 'no',
            'features.datamining' => '1',
            'features.exports' => 'yes',
        ]);

        $this->assertFalse(Feature::enabled('customer_web'));
        $this->assertFalse(Feature::enabled('customer_api'));
        $this->assertFalse(Feature::enabled('qris_proof'));
        $this->assertFalse(Feature::enabled('receipt_whatsapp'));
        $this->assertTrue(Feature::enabled('datamining'));
        $this->assertTrue(Feature::enabled('exports'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function flagCapabilityMap(): array
    {
        return [
            'customer_web' => ['customer_web', 'customer_web'],
            'customer_api' => ['customer_api', 'customer_api'],
            'qris_proof' => ['qris_proof', 'qris_proof'],
            'receipt_whatsapp' => ['receipt_whatsapp', 'receipt'],
            'datamining' => ['datamining', 'datamining_run'],
            'exports' => ['exports', 'exports'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownFlags(): array
    {
        return [
            'unknown' => ['unknown'],
            'prophet (removed)' => ['prophet'],
            'image_upload (capability only)' => ['image_upload'],
            'receipt (capability only)' => ['receipt'],
            'datamining_run (capability only)' => ['datamining_run'],
            'filament (capability only)' => ['filament'],
            'wrong case' => ['Customer_Web'],
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }

    /**
     * @param  list<string>  $enabled
     */
    private function bindEnabledCapabilities(array $enabled): void
    {
        $matrix = config('profiles.profiles');

        foreach (Capability::values() as $capability) {
            // filament dan admin_lite saling eksklusif; test hanya memakai
            // capability yang dipetakan flag, jadi admin_lite selalu false.
            $matrix['vps']['capabilities'][$capability] = $capability !== 'admin_lite'
                && in_array($capability, $enabled, true);
        }

        $this->app->instance(
            ProfileManager::class,
            new ProfileManager(Profile::Vps, $matrix),
        );
    }
}
