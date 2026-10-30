<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AboutSettingsPage;
use App\Filament\Pages\CafeProfileSettingsPage;
use App\Filament\Pages\ReceiptSettingsPage;
use App\Filament\Resources\UserResource\Forms\UserForm;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class FilamentUiDefaultsTest extends TestCase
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

    public function test_table_select_filters_are_non_native_by_global_configuration(): void
    {
        $this->assertFalse(SelectFilter::make('status')->isNative());
    }

    public function test_form_selects_stay_non_native(): void
    {
        $selects = collect(UserForm::configure(Schema::make())->getComponents())
            ->filter(fn ($component): bool => $component instanceof Select);

        $this->assertNotEmpty($selects);

        foreach ($selects as $select) {
            $this->assertFalse(
                $select->isNative(),
                'Form select ['.$select->getName().'] must stay a custom select.',
            );
        }
    }

    public function test_panel_applies_navigation_hierarchy_to_breadcrumbs(): void
    {
        $this->assertTrue(Filament::getPanel('admin')->hasNavigationHierarchyInBreadcrumbs());
    }

    public function test_settings_pages_inherit_breadcrumbs_from_the_panel_hierarchy(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $pages = [
            AboutSettingsPage::class => ['Pengaturan', 'Tentang Aplikasi'],
            CafeProfileSettingsPage::class => ['Pengaturan', 'Identitas Cafe'],
            ReceiptSettingsPage::class => ['Transaksi', 'Pengaturan Struk & WhatsApp'],
        ];

        foreach ($pages as $pageClass => $expectedBreadcrumbs) {
            $method = new ReflectionMethod($pageClass, 'getBreadcrumbs');

            $this->assertNotSame(
                $pageClass,
                $method->getDeclaringClass()->getName(),
                $pageClass.' must not override the breadcrumbs.',
            );

            $this->assertSame(
                $expectedBreadcrumbs,
                app($pageClass)->getBreadcrumbs(),
                $pageClass.' breadcrumbs',
            );
        }
    }

    public function test_untouched_resource_pages_keep_their_resource_breadcrumbs(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $breadcrumbs = array_values(app(ListUsers::class)->getBreadcrumbs());

        $this->assertContains('Akun Staff', $breadcrumbs);
        $this->assertContains('Daftar', $breadcrumbs);
    }
}
