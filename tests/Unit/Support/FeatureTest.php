<?php

namespace Tests\Unit\Support;

use App\Support\Feature;
use Tests\TestCase;

class FeatureTest extends TestCase
{
    /**
     * Allowlist flag P0-03, dalam urutan App\Support\Feature.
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

    public function test_all_flags_default_to_enabled(): void
    {
        foreach (self::FLAGS as $flag) {
            $this->assertTrue(Feature::enabled($flag), "Flag {$flag} seharusnya aktif secara default.");
        }
    }

    public function test_disabled_flag_returns_false(): void
    {
        config(['features.qris_proof' => false]);

        $this->assertFalse(Feature::enabled('qris_proof'));
        $this->assertTrue(Feature::enabled('datamining'));
    }

    public function test_string_values_are_normalised(): void
    {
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

    public function test_unknown_flag_fails_closed(): void
    {
        config([
            'features.tidak_ada' => true,
            'features.prophet' => true,
        ]);

        $this->assertFalse(Feature::enabled('tidak_ada'));
        $this->assertFalse(Feature::enabled('tidak_ada', true));
        $this->assertFalse(Feature::enabled('prophet'));
        $this->assertFalse(Feature::enabled('prophet', true));
    }

    public function test_all_returns_boolean_map(): void
    {
        $all = Feature::all();

        $this->assertSame(self::FLAGS, array_keys($all));
        $this->assertArrayNotHasKey('prophet', $all);

        foreach ($all as $value) {
            $this->assertIsBool($value);
        }
    }
}
