<?php

namespace App\Support;

use App\Enums\UserRole;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Satu sumber data untuk halaman error web (Inertia dan Blade fallback).
 *
 * Pesan sengaja tidak memuat detail exception/stack trace: halaman ini tampil
 * di produksi dan hanya boleh memberi konteks yang aman kepada pengguna.
 */
final class ErrorPage
{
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

        return [
            'status' => $status,
            'title' => $message['title'],
            'description' => $message['description'],
            'actions' => self::actions($request),
        ];
    }

    /**
     * Aksi kontekstual tanpa memuat CustomerLayout/CashierLayout.
     *
     * @return list<array{label: string, href: string, primary: bool}>
     */
    private static function actions(Request $request): array
    {
        $user = self::authenticatedUser($request);

        if (! self::isCashierArea($request, $user)) {
            return [[
                'label' => 'Buka Menu',
                'href' => url('/pelanggan/menu'),
                'primary' => true,
            ]];
        }

        if ($user === null) {
            return [[
                'label' => 'Masuk Kasir',
                'href' => url('/kasir/login'),
                'primary' => true,
            ]];
        }

        return [
            [
                'label' => 'Buka Dashboard',
                'href' => url('/kasir/dashboard'),
                'primary' => true,
            ],
            [
                'label' => 'Pesanan Baru',
                'href' => url('/kasir/pesanan-baru'),
                'primary' => false,
            ],
        ];
    }

    private static function isCashierArea(Request $request, ?Authenticatable $user): bool
    {
        if ($user !== null && in_array($user->role, [UserRole::Cashier, UserRole::Admin], true)) {
            return true;
        }

        return $request->is('kasir', 'kasir/*', 'admin', 'admin/*');
    }

    /**
     * Resolusi user bisa menyentuh database; kegagalan di sini tidak boleh
     * menggagalkan halaman error itu sendiri (mis. saat database sedang down).
     */
    private static function authenticatedUser(Request $request): ?Authenticatable
    {
        try {
            return $request->user();
        } catch (\Throwable) {
            return null;
        }
    }
}
