<?php

namespace App\Providers\Filament;

use App\Enums\Capability;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Filament\Pages\AboutSettingsPage;
use App\Filament\Pages\CafeProfileSettingsPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DataminingSnapshotPage;
use App\Filament\Resources\CashierHistoryResource;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\MenuResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ReceivableResource;
use App\Filament\Resources\StockAdjustmentResource;
use App\Filament\Resources\StockResource;
use App\Filament\Widgets\DashboardStatsWidget;
use App\Filament\Widgets\PemakaianBahanBakuWidget;
use App\Filament\Widgets\PenjualanChartWidget;
use App\Filament\Widgets\TopBahanBakuWidget;
use App\Filament\Widgets\TopMenuWidget;
use App\Http\Controllers\Admin\ExportDownloadController;
use App\Http\Controllers\Auth\FilamentLogoutController;
use App\Http\Middleware\AndroidOwnerLogin;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\SecurityHeaders;
use App\Profiles\ProfileManager;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\RouteCollection;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Registry Android eksplisit (plan §8.4). Auto-discovery tidak dipakai di
     * profil ini supaya komponen yang dipotong tidak pernah terdaftar.
     *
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

    public function register(): void
    {
        $this->app->bind(
            \Filament\Auth\Http\Responses\Contracts\LoginResponse::class,
            LoginResponse::class,
        );

        parent::register();
    }

    public function panel(Panel $panel): Panel
    {
        $profiles = app(ProfileManager::class);

        $panel = $panel
            ->id('admin')
            ->default()
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->authGuard('admin')
            ->colors([
                'primary' => Color::Indigo,
                'danger' => Color::Red,
                'success' => Color::Green,
                'warning' => Color::Orange,
                'info' => Color::Blue,
            ])
            ->brandName('MinePOS - Admin')
            ->navigationGroups([
                'Menu',
                'Inventori',
                'Transaksi',
                'Keuangan',
                'Staff',
                'Analitik',
                'Pengaturan',
            ])
            ->font(
                'Inter Variable',
                asset('fonts/filament/filament/inter/index.css'),
                LocalFontProvider::class,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->spa()
            ->spaUrlExceptions([])
            ->sidebarCollapsibleOnDesktop()
            ->collapsedSidebarWidth('4rem')
            ->sidebarWidth('17rem')
            ->routes(function () {
                Route::post('/admin/logout', FilamentLogoutController::class)
                    ->name('filament.admin.auth.logout');
            })
            ->authenticatedRoutes(function () use ($profiles) {
                // Capability `exports` false berarti permukaan ekspor tidak
                // boleh ada sama sekali, bukan hanya ditolak 403. Middleware
                // capability tetap dipasang sebagai lapisan kedua bila suatu
                // saat route ini didaftarkan ulang oleh kode lain.
                if (! $profiles->can(Capability::Exports)) {
                    return;
                }

                Route::get('/exports/{reportExport}/download', ExportDownloadController::class)
                    // Tanda tangan relatif: Vercel meneruskan request https
                    // sebagai http ke container karena TRUSTED_PROXIES kosong,
                    // sehingga validasi absolut (skema+host) selalu gagal.
                    // Path, query, dan expiry tetap ditandatangani.
                    ->middleware(['signed:relative', 'profile.capability:exports'])
                    ->name('exports.download');
            })
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AndroidOwnerLogin::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                ValidateCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SecurityHeaders::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsurePasswordChanged::class,
            ]);

        // Login/reset interaktif adalah capability `auth`. Android memakai
        // auto-login owner; route guest Filament tidak boleh ada karena pada
        // kondisi auto-login gagal halaman login tampil dan bisa dipakai.
        if ($profiles->can(Capability::Auth)) {
            $panel = $panel
                ->login()
                ->passwordReset(requestAction: RequestPasswordReset::class);
        }

        if ($profiles->isAndroid()) {
            return $this->androidComponents($panel);
        }

        return $this->serverComponents($panel);
    }

    /**
     * Filament actions mendaftarkan route unduhan ekspor secara global tanpa
     * memeriksa capability. Pada profil dengan `exports` false route itu harus
     * absen (kontrak cut: route hilang/404, bukan 403), jadi koleksi route
     * dibangun ulang tanpa route tersebut. Profil dengan `exports` true tidak
     * disentuh sama sekali.
     */
    public function boot(): void
    {
        if (app(ProfileManager::class)->can(Capability::Exports)) {
            return;
        }

        $router = $this->app->make('router');
        $routes = new RouteCollection;
        $removed = false;

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if ($route->getName() === 'filament.exports.download') {
                $removed = true;

                continue;
            }

            $routes->add($route);
        }

        if ($removed) {
            $router->setRoutes($routes);
        }
    }

    /**
     * Android memakai whitelist eksplisit tanpa discover* (plan §8.4).
     */
    private function androidComponents(Panel $panel): Panel
    {
        return $panel
            ->resources(self::ANDROID_RESOURCES)
            ->pages(self::ANDROID_PAGES)
            ->widgets(self::ANDROID_WIDGETS);
    }

    /**
     * VPS/Vercel mempertahankan auto-discovery penuh.
     */
    private function serverComponents(Panel $panel): Panel
    {
        return $panel
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
            ]);
    }
}
