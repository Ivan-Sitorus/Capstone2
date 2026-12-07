<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AboutSettingsPage;
use App\Filament\Pages\CafeProfileSettingsPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DataminingSnapshotPage;
use App\Filament\Pages\ExportReports;
use App\Filament\Pages\ReceiptSettingsPage;
use App\Filament\Resources\AsosiatifMenuResource;
use App\Filament\Resources\CafeTableResource;
use App\Filament\Resources\CashierHistoryResource;
use App\Filament\Resources\CashierHistoryResource\Pages\ListCashierHistories;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\KlasterisasiBahanBakuResource;
use App\Filament\Resources\KlasterisasiMenuResource;
use App\Filament\Resources\MenuResource;
use App\Filament\Resources\MenuResource\Forms\MenuForm;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\PrediksiBahanBakuResource;
use App\Filament\Resources\PrediksiMenuResource;
use App\Filament\Resources\ReceivableResource;
use App\Filament\Resources\StockAdjustmentResource;
use App\Filament\Resources\StockResource;
use App\Filament\Resources\UserResource;
use App\Filament\Widgets\AssociationChartWidget;
use App\Filament\Widgets\AssociationSummaryWidget;
use App\Filament\Widgets\ClusteringBahanBakuChartWidget;
use App\Filament\Widgets\ClusteringBahanBakuSummaryWidget;
use App\Filament\Widgets\ClusteringChartWidget;
use App\Filament\Widgets\ClusteringSummaryWidget;
use App\Filament\Widgets\DashboardStatsWidget;
use App\Filament\Widgets\DataminingBusinessNarrativeWidget;
use App\Filament\Widgets\DataminingBusinessSummaryWidget;
use App\Filament\Widgets\DataminingPreprocessingLogsWidget;
use App\Filament\Widgets\DataminingRunStatsWidget;
use App\Filament\Widgets\ElbowChartWidget;
use App\Filament\Widgets\FeatureImportanceChartWidget;
use App\Filament\Widgets\ForecastVsActualChartWidget;
use App\Filament\Widgets\FrequentItemsWidget;
use App\Filament\Widgets\KategorisasiMenuWidget;
use App\Filament\Widgets\PemakaianBahanBakuWidget;
use App\Filament\Widgets\PenjualanChartWidget;
use App\Filament\Widgets\PredictionBacktestWidget;
use App\Filament\Widgets\PredictionBahanBakuChartWidget;
use App\Filament\Widgets\PredictionBahanBakuSummaryWidget;
use App\Filament\Widgets\PredictionChartWidget;
use App\Filament\Widgets\PredictionsPerDayWidget;
use App\Filament\Widgets\PredictionSummaryWidget;
use App\Filament\Widgets\SilhouetteChartWidget;
use App\Filament\Widgets\TopBahanBakuWidget;
use App\Filament\Widgets\TopMenuWidget;
use App\Models\CashierHistory;
use App\Models\Order;
use App\Models\User;
use App\Profiles\ProfileManager;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FilamentRegistryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<class-string>
     */
    private const ANDROID_RESOURCES = [
        CategoryResource::class,
        MenuResource::class,
        StockResource::class,
        StockAdjustmentResource::class,
        ReceivableResource::class,
        OrderResource::class,
        CashierHistoryResource::class,
    ];

    /**
     * @var list<class-string>
     */
    private const ANDROID_PAGES = [
        Dashboard::class,
        CafeProfileSettingsPage::class,
        AboutSettingsPage::class,
        DataminingSnapshotPage::class,
    ];

    /**
     * @var list<class-string>
     */
    private const ANDROID_WIDGETS = [
        DashboardStatsWidget::class,
        PenjualanChartWidget::class,
        PemakaianBahanBakuWidget::class,
        TopMenuWidget::class,
        TopBahanBakuWidget::class,
    ];

    /**
     * @var list<class-string>
     */
    private const CUT_RESOURCES = [
        CafeTableResource::class,
        UserResource::class,
        AsosiatifMenuResource::class,
        KlasterisasiBahanBakuResource::class,
        KlasterisasiMenuResource::class,
        PrediksiBahanBakuResource::class,
        PrediksiMenuResource::class,
    ];

    /**
     * @var list<class-string>
     */
    private const CUT_PAGES = [
        ExportReports::class,
        ReceiptSettingsPage::class,
    ];

    /**
     * 22 widget mining yang dipotong dari Android (plan §8.4).
     *
     * @var list<class-string>
     */
    private const CUT_WIDGETS = [
        AssociationChartWidget::class,
        AssociationSummaryWidget::class,
        ClusteringBahanBakuChartWidget::class,
        ClusteringBahanBakuSummaryWidget::class,
        ClusteringChartWidget::class,
        ClusteringSummaryWidget::class,
        DataminingBusinessNarrativeWidget::class,
        DataminingBusinessSummaryWidget::class,
        DataminingPreprocessingLogsWidget::class,
        DataminingRunStatsWidget::class,
        ElbowChartWidget::class,
        FeatureImportanceChartWidget::class,
        ForecastVsActualChartWidget::class,
        FrequentItemsWidget::class,
        KategorisasiMenuWidget::class,
        PredictionBacktestWidget::class,
        PredictionBahanBakuChartWidget::class,
        PredictionBahanBakuSummaryWidget::class,
        PredictionChartWidget::class,
        PredictionSummaryWidget::class,
        PredictionsPerDayWidget::class,
        SilhouetteChartWidget::class,
    ];

    protected function tearDown(): void
    {
        config(['profiles.active' => 'vps']);
        $this->app->forgetInstance(ProfileManager::class);

        parent::tearDown();
    }

    public function test_android_panel_registers_only_the_seven_resource_four_page_five_widget_whitelist(): void
    {
        $panel = $this->panelFor('android');

        $resources = $this->sorted(array_values($panel->getResources()));
        $pages = $this->sorted(array_values($panel->getPages()));
        $widgets = $this->sorted($this->widgetClasses($panel));

        $this->assertCount(7, $resources);
        $this->assertCount(4, $pages);
        $this->assertCount(5, $widgets);

        $this->assertSame($this->sorted(self::ANDROID_RESOURCES), $resources);
        $this->assertSame($this->sorted(self::ANDROID_PAGES), $pages);
        $this->assertSame($this->sorted(self::ANDROID_WIDGETS), $widgets);
    }

    public function test_android_panel_excludes_every_cut_component_and_does_not_use_discovery(): void
    {
        $panel = $this->panelFor('android');

        $resources = array_values($panel->getResources());
        $pages = array_values($panel->getPages());
        $widgets = $this->widgetClasses($panel);

        foreach (self::CUT_RESOURCES as $resource) {
            $this->assertNotContains($resource, $resources, "{$resource} must be cut on Android.");
        }

        foreach (self::CUT_PAGES as $page) {
            $this->assertNotContains($page, $pages, "{$page} must be cut on Android.");
        }

        foreach (self::CUT_WIDGETS as $widget) {
            $this->assertNotContains($widget, $widgets, "{$widget} must be cut on Android.");
        }

        $this->assertNotContains(AccountWidget::class, $widgets, 'AccountWidget must be cut on Android.');

        $this->assertSame([], $panel->getResourceDirectories());
        $this->assertSame([], $panel->getPageDirectories());
        $this->assertSame([], $panel->getWidgetDirectories());
    }

    #[DataProvider('serverProfiles')]
    public function test_server_profiles_keep_full_discovery_with_fourteen_resources_five_pages_and_twenty_seven_app_widgets(string $profile): void
    {
        $panel = $this->panelFor($profile);

        $resources = array_values($panel->getResources());
        $pages = array_values($panel->getPages());
        $widgets = $this->widgetClasses($panel);

        $this->assertCount(14, $resources, "Server profile [{$profile}] must keep all resources.");
        $this->assertCount(5, $pages, "Server profile [{$profile}] must keep all five pages.");
        $this->assertContains(AccountWidget::class, $widgets, 'Server keeps AccountWidget.');

        $appWidgets = array_values(array_filter(
            $widgets,
            static fn (string $widget): bool => $widget !== AccountWidget::class,
        ));

        $this->assertCount(27, $appWidgets, "Server profile [{$profile}] must keep the 27 application widgets.");

        $this->assertNotContains(DataminingSnapshotPage::class, $pages, 'Snapshot page is Android-only.');

        $this->assertNotSame([], $panel->getResourceDirectories());
        $this->assertNotSame([], $panel->getPageDirectories());
        $this->assertNotSame([], $panel->getWidgetDirectories());
    }

    public function test_menu_image_upload_is_hidden_on_android_and_visible_on_server(): void
    {
        $this->useProfile('android');
        $androidImage = $this->componentByName(MenuForm::configure(Schema::make()), 'image');

        $this->assertInstanceOf(FileUpload::class, $androidImage);
        $this->assertTrue($androidImage->isHidden(), 'Menu image upload must be hidden on Android.');

        $this->useProfile('vps');
        $serverImage = $this->componentByName(MenuForm::configure(Schema::make()), 'image');

        $this->assertInstanceOf(FileUpload::class, $serverImage);
        $this->assertTrue($serverImage->isVisible(), 'Menu image upload must stay visible on server.');
    }

    public function test_cafe_profile_images_and_previews_are_hidden_on_android(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]), 'admin');

        $this->useProfile('android');

        $page = app(CafeProfileSettingsPage::class);
        $fields = $this->componentsBySchema($page->form(Schema::make()));

        $this->assertTrue($fields['logo_path']->isHidden(), 'Cafe logo upload must be hidden on Android.');
        $this->assertTrue($fields['hero_path']->isHidden(), 'Cafe hero upload must be hidden on Android.');
        $this->assertFalse($fields['name']->isHidden(), 'Cafe text fields must stay editable on Android.');

        Livewire::test(CafeProfileSettingsPage::class)
            ->assertOk()
            ->assertSee('Nama Cafe')
            ->assertDontSee('Pratinjau Logo')
            ->assertDontSee('Pratinjau Hero')
            ->assertDontSee('Pratinjau Tampilan');

        $this->useProfile('vps');

        $serverPage = app(CafeProfileSettingsPage::class);
        $serverFields = $this->componentsBySchema($serverPage->form(Schema::make()));

        $this->assertTrue($serverFields['logo_path']->isVisible(), 'Cafe logo upload must stay visible on server.');
        $this->assertTrue($serverFields['hero_path']->isVisible(), 'Cafe hero upload must stay visible on server.');

        Livewire::test(CafeProfileSettingsPage::class)
            ->assertOk()
            ->assertSee('Pratinjau Logo')
            ->assertSee('Pratinjau Hero')
            ->assertSee('Pratinjau Tampilan');
    }

    public function test_order_and_cashier_history_are_read_only_and_expose_no_edit_or_delete_actions(): void
    {
        $order = new Order;
        $cashierHistory = new CashierHistory;

        $this->assertFalse(OrderResource::canCreate());
        $this->assertFalse(OrderResource::canEdit($order));
        $this->assertFalse(OrderResource::canDelete($order));
        $this->assertSame(['index'], array_keys(OrderResource::getPages()));

        $this->assertFalse(CashierHistoryResource::canCreate());
        $this->assertFalse(CashierHistoryResource::canEdit($cashierHistory));
        $this->assertFalse(CashierHistoryResource::canDelete($cashierHistory));
        $this->assertSame(['index', 'view'], array_keys(CashierHistoryResource::getPages()));

        $orderActions = OrderResource::table(Table::make(app(ListOrders::class)))->getRecordActions();
        $cashierActions = CashierHistoryResource::table(Table::make(app(ListCashierHistories::class)))->getRecordActions();

        $this->assertSame(['view'], $this->actionNames($orderActions));
        $this->assertSame(['view'], $this->actionNames($cashierActions));

        $this->assertNoWriteActions($orderActions);
        $this->assertNoWriteActions($cashierActions);
    }

    public function test_datamining_snapshot_page_is_android_only_and_read_only(): void
    {
        $androidPanel = $this->panelFor('android');

        $this->assertContains(DataminingSnapshotPage::class, array_values($androidPanel->getPages()));
        $this->assertFalse(DataminingSnapshotPage::isDiscovered(), 'Snapshot page must not be auto-discovered on server.');

        foreach (['run', 'export', 'import', 'queue'] as $method) {
            $this->assertFalse(
                method_exists(DataminingSnapshotPage::class, $method),
                "DataminingSnapshotPage must not expose [{$method}].",
            );
        }

        $headerActions = new \ReflectionMethod(DataminingSnapshotPage::class, 'getHeaderActions');
        $headerActions->setAccessible(true);

        $this->assertSame(
            [],
            $headerActions->invoke(app(DataminingSnapshotPage::class)),
            'DataminingSnapshotPage must not expose header actions.',
        );
    }

    public function test_android_direct_admin_cold_start_auto_logs_in_the_owner_without_the_login_page(): void
    {
        $this->useProfile('android');

        $response = $this->get('/admin');

        $response->assertOk();

        $owner = User::query()
            ->where('email', (string) config('auth.android_owner.email'))
            ->first();

        $this->assertNotNull($owner, 'Android cold start must create or reuse the configured owner.');
        $this->assertAuthenticatedAs($owner, 'admin');
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_server_direct_admin_cold_start_keeps_the_normal_filament_login(): void
    {
        $this->useProfile('vps');

        $this->get('/admin')
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest('admin');
        $this->assertGuest('web');
        $this->assertDatabaseMissing('users', [
            'email' => (string) config('auth.android_owner.email'),
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serverProfiles(): array
    {
        return [
            'vps' => ['vps'],
            'vercel' => ['vercel'],
        ];
    }

    private function panelFor(string $profile): Panel
    {
        $this->useProfile($profile);

        return (new AdminPanelProvider($this->app))->panel(Panel::make());
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }

    /**
     * @return list<class-string>
     */
    private function widgetClasses(Panel $panel): array
    {
        return array_values(array_map(
            static fn (string|WidgetConfiguration $widget): string => $widget instanceof WidgetConfiguration
                ? $widget->widget
                : $widget,
            $panel->getWidgets(),
        ));
    }

    /**
     * @param  list<class-string>  $classes
     * @return list<class-string>
     */
    private function sorted(array $classes): array
    {
        sort($classes);

        return $classes;
    }

    private function componentByName(Schema $schema, string $name): ?Component
    {
        return $this->componentsBySchema($schema)[$name] ?? null;
    }

    /**
     * @return array<string, Component>
     */
    private function componentsBySchema(Schema $schema): array
    {
        $components = [];

        foreach ($schema->getComponents(withHidden: true) as $component) {
            if (filled($component->getName())) {
                $components[$component->getName()] = $component;
            }
        }

        return $components;
    }

    /**
     * @param  array<Action>  $actions
     * @return list<string>
     */
    private function actionNames(array $actions): array
    {
        return array_values(array_map(
            static fn ($action): string => $action->getName(),
            $actions,
        ));
    }

    /**
     * @param  array<Action>  $actions
     */
    private function assertNoWriteActions(array $actions): void
    {
        foreach ($actions as $action) {
            $this->assertNotInstanceOf(EditAction::class, $action);
            $this->assertNotInstanceOf(DeleteAction::class, $action);
            $this->assertNotInstanceOf(CreateAction::class, $action);
        }
    }
}
