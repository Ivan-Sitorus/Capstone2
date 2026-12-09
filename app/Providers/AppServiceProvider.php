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
use App\Support\DatabaseRateLimiter;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Panel;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MenuImageService::class);

        // P3-10b: jalur rate limit tidak boleh bergantung pada cache array
        // per-request Vercel. Kontrak config/auth.php menentukan store dan
        // tabel; tabel `rate_limits` memakai DatabaseRateLimiter, sedangkan
        // VPS/Android (table=cache) tetap memakai cache database. Testing
        // (store=array) mempertahankan perilaku Laravel default.
        //
        // extend() dipakai karena CacheServiceProvider mendaftarkan ulang
        // singleton RateLimiter setelah provider aplikasi; extender tetap
        // diterapkan saat binding framework selesai.
        $this->app->extend(RateLimiter::class, function (RateLimiter $limiter, Application $app): RateLimiter {
            $config = $app->make('config');
            $store = (string) $config->get('auth.rate_limiter.store', 'array');
            $table = (string) $config->get('auth.rate_limiter.table', 'rate_limits');

            if ($store === 'database' && $table !== 'cache') {
                return new DatabaseRateLimiter(
                    // Cache null hanya memenuhi konstruktor parent; seluruh
                    // jalur baca/tulis DatabaseRateLimiter memakai tabel.
                    cache: new CacheRepository(new NullStore),
                    // Koneksi dibuat saat throttle pertama dipakai, bukan saat
                    // RateLimiter di-resolve (route:list, boot Filament).
                    connection: fn () => $app->make('db')->connection(),
                    table: $table,
                    scope: (string) $config->get('auth.rate_limiter.scope', 'default'),
                );
            }

            return new RateLimiter(
                $app->make('cache')->driver($store === 'database' ? 'database' : $store),
            );
        });

        // Filament builds panels during package boot, so the panel-level breadcrumb
        // configuration has to be registered here instead of boot().
        Panel::configureUsing(
            fn (Panel $panel): Panel => $panel->breadcrumbs(hasNavigationHierarchy: true),
        );
    }

    public function boot(): void
    {
        $this->forceHttpsUrlsOnVercel();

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

    /**
     * Vercel mengakhiri TLS di edge lalu meneruskan request ke container lewat
     * HTTP privat. Tanpa mempercayai proxy, Laravel melihat request sebagai
     * http, sehingga route()/Livewire menghasilkan URL http yang diblokir CSP.
     *
     * Skema https dipaksa di sini, bukan dengan mengisi TRUSTED_PROXIES
     * wildcard: mempercayai semua peer membuat klien dapat memalsukan
     * X-Forwarded-For dan melewati rate limit berbasis IP. Profil lain tidak
     * menjalankan blok ini, jadi perilaku local/vps/android tetap sama.
     */
    private function forceHttpsUrlsOnVercel(): void
    {
        if (! $this->app->make(ProfileManager::class)->isVercel()) {
            return;
        }

        URL::forceScheme('https');

        // Root eksplisit membuat URL tidak bergantung pada header Host yang
        // diteruskan proxy. APP_URL profil vercel wajib URL produksi https.
        $appUrl = config('app.url');

        if (is_string($appUrl) && $appUrl !== '') {
            URL::forceRootUrl($appUrl);
        }
    }
}
