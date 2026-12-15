import path from 'node:path';

/**
 * Konfigurasi bersama untuk server E2E dan spec Playwright.
 *
 * Database E2E selalu berupa file SQLite terpisah. Jangan pernah mengarahkan
 * `PLAYWRIGHT_DB_DATABASE` ke database produksi: global command di
 * `playwright.config.ts` menjalankan `migrate:fresh --seed` pada file itu.
 */
export const E2E_DB_FILE = path.resolve(process.env.PLAYWRIGHT_DB_DATABASE ?? 'database/playwright.sqlite');

/**
 * Suite `e2e-critical.spec.ts` membuat order, pembayaran, dan piutang, jadi ia
 * memakai server + database sendiri agar tidak mengubah data yang dibaca
 * baseline visual di `E2E_DB_FILE`.
 */
export const E2E_CRITICAL_DB_FILE = path.resolve(
    process.env.PLAYWRIGHT_CRITICAL_DB_DATABASE ?? 'database/playwright-critical.sqlite',
);
export const E2E_CRITICAL_BASE_URL = 'http://127.0.0.1:8010';

// BASE_URL alias lets Playwright and k6 share one env var; PLAYWRIGHT_BASE_URL wins.
export const E2E_BASE_URL = process.env.PLAYWRIGHT_BASE_URL ?? process.env.BASE_URL ?? 'http://127.0.0.1:8000';

export const E2E_CASHIER_EMAIL = process.env.E2E_CASHIER_EMAIL ?? 'kasir@minepos.com';
export const E2E_CASHIER_PASSWORD = process.env.E2E_CASHIER_PASSWORD ?? 'password';

/**
 * Env yang dipakai `php artisan migrate:fresh --seed` dan `php artisan serve`.
 *
 * `APP_ENV=testing` memakai default non-secure/non-encrypted untuk session
 * cookie. Session tetap disimpan di tabel `sessions` karena array driver tidak
 * bertahan antar request HTTP sungguhan.
 */
export function e2eAppEnv(dbFile: string = E2E_DB_FILE): Record<string, string> {
    return {
        APP_ENV: 'testing',
        APP_DEBUG: 'false',
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: dbFile,
        SESSION_DRIVER: 'database',
        SESSION_ENCRYPT: 'false',
        SESSION_SECURE_COOKIE: 'false',
        // Keep auth sessions durable while making request-scoped rate limiting
        // (login throttle) independent per request. The suite logs in many times
        // from the same IP; a shared cache would trip the 5/minute login limit.
        CACHE_STORE: 'array',
        QUEUE_CONNECTION: 'sync',
        MAIL_MAILER: 'array',
        DEMO_PASSWORD: E2E_CASHIER_PASSWORD,
        // Lowered from production default 50 so the existing 44-menu E2E seed
        // has 44 > 30 and still exercises load-more/pagination. Production
        // default in config/limits.php remains 50.
        LIMIT_CUSTOMER_MENU_PER_PAGE: '30',
        SEED_START_DATE: '2026-09-01',
        SEED_END_DATE: '2026-09-05',
        SEED_ORDERS_PER_DAY: '3',
    };
}
