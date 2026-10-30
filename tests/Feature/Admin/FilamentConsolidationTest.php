<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AboutSettingsPage;
use App\Filament\Pages\CafeProfileSettingsPage;
use App\Filament\Pages\ExportReports;
use App\Filament\Pages\ReceiptSettingsPage;
use App\Models\Setting;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class FilamentConsolidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    public function test_filament_views_only_keep_the_two_allowed_partials(): void
    {
        $views = collect(File::allFiles(resource_path('views/filament')))
            ->map(fn ($file): string => str_replace('\\', '/', $file->getRelativePathname()))
            ->sort()
            ->values()
            ->all();

        $this->assertSame([
            'partials/receipt-print.blade.php',
            'partials/whatsapp-bubble.blade.php',
        ], $views);

        $this->assertDirectoryDoesNotExist(resource_path('views/filament/pages'));
        $this->assertFileExists(resource_path('views/app.blade.php'));
    }

    public function test_converted_pages_use_the_default_filament_page_view_and_schema_content(): void
    {
        $pages = [
            AboutSettingsPage::class,
            CafeProfileSettingsPage::class,
            ExportReports::class,
            ReceiptSettingsPage::class,
        ];

        foreach ($pages as $pageClass) {
            $page = app($pageClass);

            $this->assertSame('filament-panels::pages.page', $page->getView(), $pageClass.' must use the default page view.');
            $this->assertTrue(method_exists($page, 'content'), $pageClass.' must render content from a schema.');

            $method = new ReflectionMethod($pageClass, 'content');
            $this->assertSame($pageClass, $method->getDeclaringClass()->getName());

            $source = file_get_contents((new ReflectionClass($pageClass))->getFileName());
            $this->assertIsString($source);
            $this->assertStringNotContainsString('filament.pages.', $source, $pageClass.' must not reference a page Blade view.');
        }
    }

    public function test_settings_pages_render_from_schemas_with_previews(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get('/admin/tentang-aplikasi')
            ->assertOk()
            ->assertSee('Pratinjau')
            ->assertSee('Informasi Aplikasi');

        $this->actingAs($admin, 'admin')
            ->get('/admin/identitas-cafe')
            ->assertOk()
            ->assertSee('Pratinjau Logo')
            ->assertSee('Pratinjau Hero')
            ->assertSee('Pratinjau Tampilan');

        Setting::set('receipt_whatsapp_template', 'Struk pesanan: (link)');

        Livewire::test(ReceiptSettingsPage::class)
            ->assertOk()
            ->assertSee('Pratinjau Struk')
            ->assertSee('Pratinjau WhatsApp');
    }

    public function test_filament_and_inertia_login_pages_still_render(): void
    {
        $this->get(route('filament.admin.auth.login'))
            ->assertOk();

        $this->get(route('kasir.login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
    }

    public function test_admin_can_still_authenticate_through_the_filament_login_page(): void
    {
        $admin = $this->admin();

        Livewire::test(Login::class)
            ->set('data.email', $admin->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($admin, 'admin');
    }
}
