<?php

namespace Tests\Unit\Support;

use App\Support\Feature;
use Tests\TestCase;

class FeatureTest extends TestCase
{
    public function test_all_flags_default_to_enabled(): void
    {
        foreach (['customer_web', 'datamining', 'prophet', 'qris_proof', 'receipt_whatsapp'] as $flag) {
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
            'features.receipt_whatsapp' => 'off',
            'features.datamining' => '1',
            'features.prophet' => 'yes',
        ]);

        $this->assertFalse(Feature::enabled('customer_web'));
        $this->assertFalse(Feature::enabled('receipt_whatsapp'));
        $this->assertTrue(Feature::enabled('datamining'));
        $this->assertTrue(Feature::enabled('prophet'));
    }

    public function test_unknown_flag_fails_closed(): void
    {
        $this->assertFalse(Feature::enabled('tidak_ada'));
        $this->assertTrue(Feature::enabled('tidak_ada', true));
    }

    public function test_all_returns_boolean_map(): void
    {
        $all = Feature::all();

        $this->assertSame(
            ['customer_web', 'datamining', 'prophet', 'qris_proof', 'receipt_whatsapp'],
            array_keys($all),
        );

        foreach ($all as $value) {
            $this->assertIsBool($value);
        }
    }
}
