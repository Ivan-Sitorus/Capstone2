<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Order;
use App\Services\AboutService;
use App\Services\CafeProfileService;
use App\Support\CustomerSession;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * Template root yang dimuat pada kunjungan halaman pertama.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Menentukan versi aset saat ini.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Tentukan prop yang dibagikan secara default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user(); // resolved once, reused below

        $shared = array_merge(parent::share($request), [
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'created_at' => $user->created_at,
                ] : null,
            ],
            'flash' => [
                'success' => fn () => session('success'),
                'error' => fn () => session('error'),
                'order_id' => fn () => session('order_id'),
                'order_total' => fn () => session('order_total'),
            ],
            // Satu sumber data untuk brand, halaman Tentang, dan struk.
            // Service sudah memakai Cache::remember dengan forget bertarget.
            'cafe' => fn () => app(CafeProfileService::class)->profile(),
            'about' => fn () => app(AboutService::class)->content(),
            // Batas input pelanggan dibagikan dari config yang sama dengan
            // validasi backend agar UI dan server tidak pernah berbeda angka.
            'limits' => [
                'customer_max_item_quantity' => (int) config('limits.customer_max_item_quantity'),
            ],
            // Lazy closure: dihitung langsung tanpa cache agar badge selalu
            // akurat setiap navigasi (query COUNT ringan, satu sumber kebenaran).
            // Reaper oportunistik sudah dijalankan TrackCashierHistory sebelum
            // controller/closure ini berjalan.
            'pendingOrderCount' => function () use ($user): int {
                if (! $user || ! in_array($user->role, [UserRole::Cashier, UserRole::Admin], true)) {
                    return 0;
                }

                return Order::cashierPendingCount();
            },
        ]);

        // Identitas pelanggan kanonik hanya untuk halaman pelanggan; halaman
        // publik/struk tidak boleh menerima nama, telepon, atau state sesi.
        if ($request->routeIs('customer.*')) {
            $shared['customer'] = function (): array {
                $table = CustomerSession::table();

                return [
                    'name' => CustomerSession::name(),
                    'phone' => CustomerSession::phone(),
                    'has_discount_access' => CustomerSession::discountAccess() ?? false,
                    'has_identity' => CustomerSession::hasIdentity(),
                    'table_code' => $table?->short_code,
                    'table_number' => $table?->table_number,
                ];
            };
        }

        return $shared;
    }
}
