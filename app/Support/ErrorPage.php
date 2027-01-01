<?php

namespace App\Support;

use App\Enums\Capability;
use App\Enums\UserRole;
use App\Profiles\ProfileManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Satu sumber data untuk halaman error web (Inertia dan Blade fallback).
 *
 * Pesan sengaja tidak memuat detail exception/stack trace: halaman ini tampil
 * di produksi dan hanya boleh memberi konteks yang aman kepada pengguna.
 *
 * Gaya halaman selalu netral; area pengguna hanya menentukan label dan CTA.
 */
final class ErrorPage
{
    private const AREA_ADMIN = 'admin';

    private const AREA_KASIR = 'kasir';

    private const AREA_CUSTOMER = 'customer';

    private const AREA_UNKNOWN = 'unknown';

    /**
     * Status sementara/server yang aksi utamanya memuat ulang URL saat ini.
     *
     * @var list<int>
     */
    private const RETRYABLE_STATUSES = [419, 429, 500, 503];

    /**
     * @var array<int, array{title: string, description: string}>
     */
    private const MESSAGES = [
        403 => [
            'title' => 'Akses Ditolak',
            'description' => 'Anda tidak memiliki izin untuk membuka halaman ini.',
        ],
        404 => [
            'title' => 'Halaman Tidak Ditemukan',
            'description' => 'Maaf, halaman yang Anda cari tidak tersedia atau sudah tidak berlaku.',
        ],
        405 => [
            'title' => 'Metode Tidak Diizinkan',
            'description' => 'Permintaan ini tidak dapat diproses dengan metode tersebut. Silakan kembali dan coba lagi.',
        ],
        419 => [
            'title' => 'Sesi Kedaluwarsa',
            'description' => 'Sesi Anda telah berakhir. Silakan muat ulang dan coba lagi.',
        ],
        429 => [
            'title' => 'Terlalu Banyak Permintaan',
            'description' => 'Anda mengirim terlalu banyak permintaan. Silakan tunggu sebentar lalu coba lagi.',
        ],
        500 => [
            'title' => 'Terjadi Kesalahan',
            'description' => 'Terjadi kesalahan pada server. Silakan coba beberapa saat lagi.',
        ],
        503 => [
            'title' => 'Layanan Tidak Tersedia',
            'description' => 'Layanan sedang tidak tersedia. Silakan coba beberapa saat lagi.',
        ],
    ];

    public static function supports(int $status): bool
    {
        return isset(self::MESSAGES[$status]);
    }

    /**
     * Data yang dikirim ke komponen Inertia Errors/Show dan view Blade.
     *
     * @return array{
     *     status: int,
     *     title: string,
     *     description: string,
     *     actions: list<array{label: string, href: string, primary: bool}>
     * }
     */
    public static function payload(Request $request, int $status): array
    {
        $message = self::MESSAGES[$status];
        $user = self::authenticatedUser($request);
        $area = self::area($request, $user);

        return [
            'status' => $status,
            'title' => $message['title'],
            'description' => $message['description'],
            'actions' => self::actions($request, $status, $area, self::roleOf($user)),
        ];
    }

    /**
     * Area hanya memilih label/CTA, tidak pernah mengubah tampilan.
     *
     * Pengguna terautentikasi ditentukan oleh role-nya; pengunjung anonim
     * ditentukan oleh prefix path agar tetap masuk akal di halaman 404.
     */
    private static function area(Request $request, ?Authenticatable $user): string
    {
        $role = self::roleOf($user);

        if ($role === UserRole::Admin) {
            return self::AREA_ADMIN;
        }

        if ($role === UserRole::Cashier) {
            return self::AREA_KASIR;
        }

        if ($request->is('admin', 'admin/*')) {
            return self::AREA_ADMIN;
        }

        if ($request->is('kasir', 'kasir/*')) {
            return self::AREA_KASIR;
        }

        if ($request->is('pelanggan', 'pelanggan/*')) {
            return self::AREA_CUSTOMER;
        }

        return self::AREA_UNKNOWN;
    }

    /**
     * Aksi kontekstual tanpa memuat CustomerLayout/CashierLayout.
     *
     * Status sementara/server mengutamakan "Coba Lagi" ke URL saat ini; aksi
     * area tetap tersedia sebagai sekunder bila ada.
     *
     * @return list<array{label: string, href: string, primary: bool}>
     */
    private static function actions(Request $request, int $status, string $area, ?UserRole $role): array
    {
        $areaActions = self::areaActions($area, $role);

        if (in_array($status, self::RETRYABLE_STATUSES, true)) {
            $actions = [self::action('Coba Lagi', $request->fullUrl(), true)];

            foreach ($areaActions as $action) {
                $actions[] = self::action($action['label'], $action['href'], false);
            }

            return $actions;
        }

        return $areaActions;
    }

    /**
     * @return list<array{label: string, href: string, primary: bool}>
     */
    private static function areaActions(string $area, ?UserRole $role): array
    {
        if ($area === self::AREA_ADMIN) {
            if ($role === UserRole::Admin) {
                return self::routeAction('Buka Admin', 'filament.admin.pages.dashboard', '/admin', true);
            }

            return self::loginAction('Masuk Admin', 'filament.admin.auth.login', '/admin/login');
        }

        if ($area === self::AREA_KASIR) {
            if ($role === UserRole::Cashier) {
                return array_merge(
                    self::routeAction('Buka Dashboard', 'kasir.dashboard', '/kasir/dasbor', true),
                    self::routeAction('Pesanan Baru', 'kasir.order.create', '/kasir/pesanan-baru', false),
                );
            }

            return self::loginAction('Masuk Kasir', 'kasir.login', '/kasir/login');
        }

        if ($area === self::AREA_CUSTOMER) {
            // Area pelanggan menawarkan menu hanya bila capability customer_web
            // aktif (VPS/Vercel, bukan Android).
            $menu = self::routeAction('Buka Menu', 'customer.menu', '/pelanggan/menu', true);

            if ($menu !== [] && self::customerMenuEnabled()) {
                return $menu;
            }

            // Android memotong customer_web dan auth sekaligus: jangan pernah
            // mengirim CTA ke halaman yang tidak terdaftar di profil aktif.
            return self::loginAction('Masuk Kasir', 'kasir.login', '/kasir/login');
        }

        // Path tak dikenal (termasuk root) tidak punya konteks area, sehingga
        // tidak menawarkan CTA navigasi apa pun.
        return [];
    }

    /**
     * @return list<array{label: string, href: string, primary: bool}>
     */
    private static function routeAction(string $label, string $routeName, string $path, bool $primary): array
    {
        if (! self::routeExists($routeName)) {
            return [];
        }

        return [self::action($label, url($path), $primary)];
    }

    /**
     * @return list<array{label: string, href: string, primary: bool}>
     */
    private static function loginAction(string $label, string $routeName, string $path): array
    {
        // Route login/reset hanya didaftarkan saat capability auth aktif.
        if (! self::capability(Capability::Auth)) {
            return [];
        }

        return self::routeAction($label, $routeName, $path, true);
    }

    /**
     * @return array{label: string, href: string, primary: bool}
     */
    private static function action(string $label, string $href, bool $primary): array
    {
        return [
            'label' => $label,
            'href' => $href,
            'primary' => $primary,
        ];
    }

    private static function customerMenuEnabled(): bool
    {
        return self::capability(Capability::CustomerWeb)
            && Feature::enabled('customer_web');
    }

    private static function capability(Capability $capability): bool
    {
        try {
            return app(ProfileManager::class)->can($capability);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function routeExists(string $name): bool
    {
        try {
            return Route::has($name);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function roleOf(?Authenticatable $user): ?UserRole
    {
        if ($user === null) {
            return null;
        }

        $role = $user->role ?? null;

        if ($role instanceof UserRole) {
            return $role;
        }

        return is_string($role) ? UserRole::tryFrom($role) : null;
    }

    /**
     * Resolusi user bisa menyentuh database; kegagalan di sini tidak boleh
     * menggagalkan halaman error itu sendiri (mis. saat database sedang down).
     * Admin panel memakai guard `admin`, kasir memakai guard default `web`.
     */
    private static function authenticatedUser(Request $request): ?Authenticatable
    {
        try {
            return $request->user() ?? $request->user('admin');
        } catch (\Throwable) {
            return null;
        }
    }
}
