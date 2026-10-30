<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Filament\Pages\ReceiptSettingsPage;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReceiptSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    public function test_receipt_settings_page_renders_receipt_and_whatsapp_previews(): void
    {
        $this->actingAsAdmin();

        Setting::set('receipt_title', 'Kopi Nusantara');
        Setting::set('receipt_header', 'Jl. Merdeka 1');
        Setting::set('receipt_footer', 'Terima kasih');
        Setting::set('receipt_whatsapp_template', 'Struk pesanan: (link)');

        Livewire::test(ReceiptSettingsPage::class)
            ->assertOk()
            ->assertSee('Pratinjau Struk')
            ->assertSee('Kopi Nusantara')
            ->assertSee('Jl. Merdeka 1')
            ->assertSee('Terima kasih')
            ->assertSee('Kopi Robusta')
            ->assertSee('Rp44.000')
            ->assertSee('Pratinjau WhatsApp')
            ->assertSee('Struk pesanan:')
            ->assertSee('https://minepos.com/struk/a1b2c3d4-e5f6-7890-abcd-ef1234567890');
    }

    public function test_refresh_actions_use_the_current_form_state(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ReceiptSettingsPage::class)
            ->set('data.receipt_title', 'Struk Baru')
            ->set('data.receipt_footer', 'Footer Baru')
            ->set('data.receipt_whatsapp_template', 'Pesanan baru: (link)')
            ->call('refreshReceiptPreview')
            ->call('refreshWhatsappPreview')
            ->assertSee('Struk Baru')
            ->assertSee('Footer Baru')
            ->assertSee('Pesanan baru:');
    }

    public function test_page_uses_filament_schema_view_and_no_custom_page_blade(): void
    {
        $page = new ReceiptSettingsPage;

        $this->assertSame('filament-panels::pages.page', $page->getView());
        $this->assertFileDoesNotExist(resource_path('views/filament/pages/receipt-settings.blade.php'));
        $this->assertFileExists(resource_path('views/filament/partials/receipt-print.blade.php'));
        $this->assertFileExists(resource_path('views/filament/partials/whatsapp-bubble.blade.php'));
    }

    public function test_smoke_admin_can_open_receipt_settings_route(): void
    {
        $this->actingAsAdmin();

        $this->get('/admin/pengaturan-struk-dan-whatsapp')
            ->assertOk()
            ->assertSee('Pratinjau Struk');
    }
}
