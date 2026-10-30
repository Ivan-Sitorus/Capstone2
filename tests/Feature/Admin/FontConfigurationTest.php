<?php

namespace Tests\Feature\Admin;

use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Tests\TestCase;

class FontConfigurationTest extends TestCase
{
    public function test_admin_panel_uses_self_hosted_inter_font(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertSame('Inter Variable', $panel->getFontFamily());
        $this->assertSame(LocalFontProvider::class, $panel->getFontProvider());

        $html = $panel->getFontHtml()->toHtml();

        $this->assertStringContainsString('/fonts/filament/filament/inter/index.css', $html);
        $this->assertStringNotContainsString('fonts.bunny.net', $html);
    }
}
