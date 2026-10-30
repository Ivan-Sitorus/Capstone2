<?php

namespace Tests\Unit\Support;

use App\Support\PageSize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PageSizeTest extends TestCase
{
    public function test_menu_config_defaults_match_plan(): void
    {
        $this->assertSame(30, config('limits.menu_per_page'));
        $this->assertSame([30, 40, 50], config('limits.menu_per_page_options'));
        $this->assertSame([30, 40, 50], PageSize::menuOptions());
        $this->assertSame(30, PageSize::menuDefault());
    }

    public function test_allowlisted_sizes_are_returned_unchanged(): void
    {
        foreach ([30, 40, 50] as $size) {
            $this->assertSame($size, PageSize::menu($size));
            $this->assertSame($size, PageSize::menu((string) $size));
        }
    }

    public function test_sizes_outside_allowlist_fall_back_to_default(): void
    {
        $rejected = [0, 1, 25, 31, 100, -30, '30abc', '', null, 30.5, [30]];

        foreach ($rejected as $requested) {
            $this->assertSame(
                30,
                PageSize::menu($requested),
                'per_page di luar allowlist tidak boleh lolos: '.json_encode($requested),
            );
        }
    }

    public function test_options_from_config_are_sanitised_and_sorted(): void
    {
        config(['limits.menu_per_page_options' => ['50', 40, 40, 0, -5, 'x']]);

        $this->assertSame([40, 50], PageSize::menuOptions());
    }

    public function test_invalid_configured_default_falls_back_to_first_allowed_option(): void
    {
        config(['limits.menu_per_page' => 25]);

        $this->assertSame(30, PageSize::menuDefault());
    }

    public function test_request_input_is_resolved_against_allowlist(): void
    {
        $allowed = Request::create('/kasir/menu', 'GET', ['per_page' => '40']);
        $rejected = Request::create('/kasir/menu', 'GET', ['per_page' => '41']);
        $missing = Request::create('/kasir/menu', 'GET');

        $this->assertSame(40, PageSize::menuFromRequest($allowed));
        $this->assertSame(30, PageSize::menuFromRequest($rejected));
        $this->assertSame(30, PageSize::menuFromRequest($missing));
    }

    public function test_validation_rule_rejects_sizes_outside_allowlist(): void
    {
        $rules = ['per_page' => PageSize::menuRules()];

        foreach ([30, 40, 50] as $size) {
            $this->assertTrue(
                Validator::make(['per_page' => $size], $rules)->passes(),
                "per_page {$size} seharusnya lolos validasi.",
            );
        }

        foreach ([25, 31, 51, 100] as $size) {
            $this->assertFalse(
                Validator::make(['per_page' => $size], $rules)->passes(),
                "per_page {$size} seharusnya ditolak validasi.",
            );
        }
    }
}
