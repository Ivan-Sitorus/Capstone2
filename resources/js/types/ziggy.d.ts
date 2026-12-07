/**
 * Tipe untuk helper route Ziggy global.
 *
 * Route list dihasilkan oleh perintah Laravel:
 *
 *     php artisan ziggy:generate --types-only resources/js/types/ziggy-routes.d.ts
 *
 * File generated itu meng-augmentasi `RouteList` milik `ziggy-js`, sehingga
 * `RouteHelper` di bawah ikut mengenali nama dan parameter route yang valid.
 * Bila generation belum dijalankan pada checkout baru, jalankan ulang perintah
 * di atas; helper ini sengaja memakai tipe fungsi Ziggy yang sudah ada, bukan
 * mendeklarasikan ulang daftar route secara manual.
 *
 * `resources/js/app.jsx` memasang wrapper ke `window.route`; global `route`
 * disediakan untuk komponen yang memanggil helper tanpa import.
 */

/** Bentuk fungsi `route()` dari `ziggy-js`, termasuk overload param object. */
export type RouteHelper = typeof import('ziggy-js').route;

/**
 * Konfigurasi global `Ziggy` yang ditulis direktif `@routes`.
 *
 * `routes` dibiarkan `Record<string, unknown>` karena konsumen frontend tidak
 * boleh bergantung pada detail internal Ziggy; gunakan `route()` untuk
 * membangun URL.
 */
export interface ZiggyGlobalConfig {
    url: string;
    port: number | null;
    defaults: Record<string, unknown>;
    routes: Record<string, unknown>;
    location?: {
        host?: string;
        pathname?: string;
        search?: string;
    };
}

declare global {
    /** Wrapper global dari `resources/js/app.jsx`. */
    const route: RouteHelper;

    /** Objek konfigurasi dari direktif Blade `@routes`. */
    const Ziggy: ZiggyGlobalConfig;

    interface Window {
        route: RouteHelper;
        /**
         * Tidak selalu terpasang sebagai properti window: `@routes` menulis
         * `const Ziggy`, yang dapat diakses sebagai binding global.
         */
        Ziggy?: ZiggyGlobalConfig;
    }
}

export {};
