<?php

namespace App\Providers;

use App\Listeners\InvalidateSessionsOnPasswordReset;
use App\Models\BatchPayment;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Observers\BatchPaymentObserver;
use App\Observers\MenuObserver;
use App\Observers\OrderPaymentObserver;
use App\Profiles\ProfileManager;
use App\Services\MenuImageService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Panel;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MenuImageService::class);

        // Filament builds panels during package boot, so the panel-level breadcrumb
        // configuration has to be registered here instead of boot().
        Panel::configureUsing(
            fn (Panel $panel): Panel => $panel->breadcrumbs(hasNavigationHierarchy: true),
        );
    }

    public function boot(): void
    {
        Route::bind('orderCode', function (string $value): Order {
            return Order::where('order_code', $value)->firstOrFail();
        });

        Event::listen(PasswordReset::class, InvalidateSessionsOnPasswordReset::class);

        Menu::observe(MenuObserver::class);
        OrderPayment::observe(OrderPaymentObserver::class);
        BatchPayment::observe(BatchPaymentObserver::class);

        FilamentAsset::register([
            Css::make('financial-table', __DIR__.'/../../resources/css/filament/financial-table.css'),
        ]);

        Authenticate::redirectUsing(function (Request $request): string {
            if (! app(ProfileManager::class)->isAndroid()) {
                return route('kasir.login');
            }

            // Android v1 tidak mendaftarkan route login. Mencapai titik ini
            // berarti auto-login owner gagal (owner tidak aktif, konfigurasi
            // kosong, atau database belum siap). Arahkan ke halaman status
            // Android yang terdaftar, bukan route yang tidak ada.
            Log::warning('auth.redirect.android_login_unavailable', [
                'path' => $request->path(),
                'route' => $request->route()?->getName(),
            ]);

            return route('kasir.auth-unavailable');
        });

        // Seragamkan seluruh date picker admin ke gaya bawaan Filament (bukan native browser).
        DatePicker::configureUsing(fn (DatePicker $picker): DatePicker => $picker->native(false));
        DateTimePicker::configureUsing(fn (DateTimePicker $picker): DateTimePicker => $picker->native(false));

        // Filter tabel memakai dropdown kustom yang konsisten dengan select form.
        SelectFilter::configureUsing(fn (SelectFilter $filter): SelectFilter => $filter->native(false));
    }
}
