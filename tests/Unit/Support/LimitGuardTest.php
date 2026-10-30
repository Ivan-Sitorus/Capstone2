<?php

namespace Tests\Unit\Support;

use App\Support\LimitGuard;
use Tests\TestCase;

class LimitGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'limits.mode' => null,
            'limits.ru_percent' => 0.0,
            'limits.conserve_ru_percent' => 70.0,
            'limits.read_only_ru_percent' => 90.0,
            'limits.maintenance_ru_percent' => 100.0,
        ]);
    }

    public function test_limit_config_defaults_match_plan(): void
    {
        $this->assertSame(30, config('limits.dashboard_max_days'));
        $this->assertSame(366, config('limits.report_max_days'));
        $this->assertSame(90, config('limits.stock_usage_max_days'));
        $this->assertSame(90, config('limits.customer_history_max_days'));
        $this->assertSame(365, config('limits.datamining_training_max_days'));
        $this->assertSame(90, config('limits.datamining_forecast_max_days'));
        $this->assertSame(100000, config('limits.export_max_rows'));
        $this->assertSame(5000, config('limits.interactive_max_rows'));
        $this->assertSame(7, config('limits.export_retention_days'));
        $this->assertSame(70.0, config('limits.conserve_ru_percent'));
        $this->assertSame(90.0, config('limits.read_only_ru_percent'));
        $this->assertSame(100.0, config('limits.maintenance_ru_percent'));
    }

    public function test_ru_thresholds_boundaries(): void
    {
        $cases = [
            0.0 => LimitGuard::NORMAL,
            69.99 => LimitGuard::NORMAL,
            70.0 => LimitGuard::CONSERVE,
            89.99 => LimitGuard::CONSERVE,
            90.0 => LimitGuard::READ_ONLY,
            99.99 => LimitGuard::READ_ONLY,
            100.0 => LimitGuard::MAINTENANCE,
            150.0 => LimitGuard::MAINTENANCE,
        ];

        foreach ($cases as $ru => $expected) {
            $this->assertSame(
                $expected,
                LimitGuard::resolve(null, (float) $ru),
                "RU {$ru}% harus menghasilkan mode {$expected}.",
            );
        }
    }

    public function test_mode_reads_ru_percent_from_config(): void
    {
        config(['limits.ru_percent' => 80]);

        $this->assertSame(LimitGuard::CONSERVE, LimitGuard::mode());
    }

    public function test_explicit_mode_overrides_ru_percent(): void
    {
        config(['limits.mode' => 'maintenance', 'limits.ru_percent' => 0]);

        $this->assertSame(LimitGuard::MAINTENANCE, LimitGuard::mode());
        $this->assertSame(LimitGuard::READ_ONLY, LimitGuard::resolve('read_only', 0));
        $this->assertSame(LimitGuard::CONSERVE, LimitGuard::resolve(' CONSERVE ', 99));
    }

    public function test_unknown_explicit_mode_falls_back_to_ru(): void
    {
        $this->assertSame(LimitGuard::CONSERVE, LimitGuard::resolve('bukan-mode', 75));
        $this->assertSame(LimitGuard::NORMAL, LimitGuard::resolve('bukan-mode', 0));
    }

    public function test_custom_thresholds_are_honoured(): void
    {
        config([
            'limits.conserve_ru_percent' => 60.0,
            'limits.read_only_ru_percent' => 80.0,
            'limits.maintenance_ru_percent' => 95.0,
        ]);

        $this->assertSame(LimitGuard::NORMAL, LimitGuard::resolve(null, 59.0));
        $this->assertSame(LimitGuard::CONSERVE, LimitGuard::resolve(null, 65.0));
        $this->assertSame(LimitGuard::READ_ONLY, LimitGuard::resolve(null, 85.0));
        $this->assertSame(LimitGuard::MAINTENANCE, LimitGuard::resolve(null, 95.0));
    }

    public function test_write_and_analytics_permissions_per_mode(): void
    {
        $this->assertTrue(LimitGuard::allowsWrites(LimitGuard::NORMAL));
        $this->assertTrue(LimitGuard::allowsWrites(LimitGuard::CONSERVE));
        $this->assertFalse(LimitGuard::allowsWrites(LimitGuard::READ_ONLY));
        $this->assertFalse(LimitGuard::allowsWrites(LimitGuard::MAINTENANCE));

        $this->assertTrue(LimitGuard::allowsHeavyAnalytics(LimitGuard::NORMAL));
        $this->assertFalse(LimitGuard::allowsHeavyAnalytics(LimitGuard::CONSERVE));
        $this->assertFalse(LimitGuard::allowsHeavyAnalytics(LimitGuard::READ_ONLY));
        $this->assertFalse(LimitGuard::allowsHeavyAnalytics(LimitGuard::MAINTENANCE));
    }

    public function test_helpers_use_resolved_mode_when_argument_is_omitted(): void
    {
        config(['limits.ru_percent' => 95]);

        $this->assertFalse(LimitGuard::allowsWrites());
        $this->assertFalse(LimitGuard::allowsHeavyAnalytics());
        $this->assertSame('Hanya baca', LimitGuard::label());
    }

    public function test_labels_are_indonesian(): void
    {
        $this->assertSame('Normal', LimitGuard::label(LimitGuard::NORMAL));
        $this->assertSame('Hemat sumber daya', LimitGuard::label(LimitGuard::CONSERVE));
        $this->assertSame('Hanya baca', LimitGuard::label(LimitGuard::READ_ONLY));
        $this->assertSame('Pemeliharaan', LimitGuard::label(LimitGuard::MAINTENANCE));
    }
}
