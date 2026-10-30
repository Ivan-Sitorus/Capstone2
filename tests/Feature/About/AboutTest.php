<?php

namespace Tests\Feature\About;

use App\Filament\Pages\AboutSettingsPage;
use App\Models\Setting;
use App\Models\User;
use App\Services\AboutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class AboutTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_admin_can_save_the_description_and_the_cache_is_refreshed(): void
    {
        $service = app(AboutService::class);

        // Isi cache agregat sebelum menyimpan untuk membuktikan forget yang
        // ditargetkan (bukan flush global) membuat nilai baru terlihat.
        $service->content();

        $text = "Baris pertama\nBaris kedua\n\nBaris keempat";

        Livewire::test(AboutSettingsPage::class)
            ->set('data.about_description', $text)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($text, Setting::get(AboutService::DESCRIPTION_KEY));
        $this->assertSame($text, $service->description());
        $this->assertSame($text, $service->content()['description']);
    }

    public function test_all_three_about_views_render_the_same_description_with_newlines(): void
    {
        $text = "Baris pertama\nBaris kedua";

        app(AboutService::class)->saveDescription($text);

        $admin = $this->admin();
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/tentang-aplikasi')
            ->assertOk()
            ->assertSee('Baris pertama')
            ->assertSee('Baris kedua');

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.about'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/About')
                ->where('about.description', $text));

        $this->get(route('customer.about'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/About')
                ->where('about.description', $text));
    }

    public function test_about_metadata_is_read_only_and_comes_from_config(): void
    {
        config()->set('app_meta.version', '9.9.9');
        config()->set('app_meta.developer', 'Tim Uji');
        config()->set('app_meta.contact_email', 'halo@example.test');

        app(AboutService::class)->forget();

        $content = app(AboutService::class)->content();

        $this->assertSame('9.9.9', $content['version']);
        $this->assertSame('Tim Uji', $content['developer']);
        $this->assertContains('halo@example.test', array_column($content['contacts'], 'value'));
    }
}
