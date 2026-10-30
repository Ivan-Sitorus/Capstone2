<?php

namespace Tests\Feature\Admin;

use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Models\User;
use Filament\AvatarProviders\UiAvatarsProvider;
use Filament\Facades\Filament;
use Tests\TestCase;

class InitialsAvatarProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_panel_uses_the_local_initials_avatar_provider(): void
    {
        $provider = Filament::getPanel('admin')->getDefaultAvatarProvider();

        $this->assertSame(InitialsAvatarProvider::class, $provider);
        $this->assertNotSame(UiAvatarsProvider::class, $provider);
    }

    public function test_provider_returns_an_inline_svg_data_uri_with_the_initials(): void
    {
        $avatarUrl = Filament::getUserAvatarUrl(new User(['name' => 'Budi Santoso']));

        $this->assertStringStartsWith('data:image/svg+xml,', $avatarUrl);
        $this->assertStringNotContainsString('ui-avatars.com', $avatarUrl);
        $this->assertSame('BS', $this->svgText($avatarUrl));
    }

    public function test_avatar_component_renders_accessible_alt_text_without_external_urls(): void
    {
        $user = new User(['name' => 'Budi Santoso']);
        $alt = __('filament-panels::layout.avatar.alt', ['name' => 'Budi Santoso']);

        $this->blade('<x-filament-panels::avatar.user :user="$user" />', ['user' => $user])
            ->assertSee('alt="'.e($alt).'"', false)
            ->assertSee('src="data:image/svg+xml,', false)
            ->assertDontSee('ui-avatars.com');
    }

    private function svgText(string $dataUri): string
    {
        $svg = rawurldecode(str($dataUri)->after('data:image/svg+xml,'));

        preg_match('/<text[^>]*>(.*?)<\/text>/', $svg, $matches);

        return $matches[1] ?? '';
    }
}
