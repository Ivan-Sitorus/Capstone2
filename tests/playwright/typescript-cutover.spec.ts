import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { E2E_CASHIER_EMAIL, E2E_CASHIER_PASSWORD, E2E_DB_FILE } from './support/e2e-env';

interface InertiaPayload {
    component: string;
    props: Record<string, unknown>;
    url: string;
}

/**
 * Inertia 3 menyimpan payload awal di `<script data-page="app">`, bukan di
 * atribut `data-page` pada root React. `component` di payload adalah nama
 * target resolver server; UI yang terlihat membuktikan modul `.tsx` benar-benar
 * dimuat dan di-hydrate oleh klien.
 */
async function readInertiaPayload(page: Page): Promise<InertiaPayload> {
    const payload = await page.locator('script[data-page="app"]').textContent();

    if (!payload) {
        throw new Error('Inertia data-page payload is missing');
    }

    return JSON.parse(payload) as InertiaPayload;
}

async function expectInertiaComponent(page: Page, component: string): Promise<void> {
    await expect
        .poll(async () => (await readInertiaPayload(page)).component, {
            message: `Inertia should resolve ${component}`,
        })
        .toBe(component);
}

/**
 * Resolver hanya memuat halaman `.tsx`; tidak boleh ada shim `.jsx`
 * yang tertinggal.
 */
function expectTsxPageModule(component: string): void {
    const tsx = path.join(process.cwd(), 'resources', 'js', 'Pages', `${component}.tsx`);
    const jsx = path.join(process.cwd(), 'resources', 'js', 'Pages', `${component}.jsx`);

    expect(fs.existsSync(tsx), `missing TSX page module: ${tsx}`).toBe(true);
    expect(fs.existsSync(jsx), `stale JSX page shim: ${jsx}`).toBe(false);
}

function firstReceiptToken(): string {
    if (!fs.existsSync(E2E_DB_FILE)) {
        throw new Error(
            `E2E SQLite database not found at ${E2E_DB_FILE}. ` +
                'Run with PLAYWRIGHT_WEB_SERVER=1 so the config seeds database/playwright.sqlite.',
        );
    }

    const database = new DatabaseSync(E2E_DB_FILE, { readOnly: true });

    try {
        const row = database
            .prepare('select receipt_token from orders where receipt_token is not null order by id limit 1')
            .get() as { receipt_token?: string } | undefined;

        if (!row?.receipt_token) {
            throw new Error(`No seeded order with a receipt_token in ${E2E_DB_FILE}`);
        }

        return row.receipt_token;
    } finally {
        database.close();
    }
}

async function loginCashier(page: Page): Promise<void> {
    const response = await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });
    expect(response, 'no HTTP response for /kasir/login').not.toBeNull();
    expect(response!.status(), 'unexpected HTTP status for /kasir/login').toBeLessThan(400);

    await page.locator('#email').fill(E2E_CASHIER_EMAIL);
    await page.locator('#password').fill(E2E_CASHIER_PASSWORD);
    await page.getByRole('button', { name: /masuk/i }).click();
    await page.waitForURL(/\/kasir\/(pesanan-baru|dashboard)/, { timeout: 20_000 });
}

test.describe('TypeScript cutover', () => {
    test('login page resolves Pages/Auth/Login.tsx', async ({ page }) => {
        expectTsxPageModule('Auth/Login');

        const response = await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });
        expect(response, 'no HTTP response for /kasir/login').not.toBeNull();
        expect(response!.status(), 'unexpected HTTP status for /kasir/login').toBeLessThan(400);

        await expectInertiaComponent(page, 'Auth/Login');
        await expect(page.locator('#email')).toBeVisible();
        await expect(page.locator('#password')).toBeVisible();
        await expect(page.getByRole('button', { name: /masuk/i })).toBeVisible();
    });

    test('cashier area resolves Pages/Cashier/*.tsx', async ({ page }) => {
        expectTsxPageModule('Cashier/CreateOrder');
        expectTsxPageModule('Cashier/Dashboard');

        await loginCashier(page);

        // Login redirect is a client-side Inertia visit; the initial data-page
        // script keeps the previous Auth/Login payload. Assert the hydrated UI
        // first, then reload the route to read the server-side component name.
        await expect(page.getByPlaceholder('Cari menu...')).toBeVisible();

        const createOrder = await page.goto('/kasir/pesanan-baru', { waitUntil: 'domcontentloaded' });
        expect(createOrder, 'no HTTP response for /kasir/pesanan-baru').not.toBeNull();
        expect(createOrder!.status(), 'unexpected HTTP status for /kasir/pesanan-baru').toBeLessThan(400);
        await expectInertiaComponent(page, 'Cashier/CreateOrder');
        await expect(page.getByPlaceholder('Cari menu...')).toBeVisible();

        const dashboard = await page.goto('/kasir/dashboard', { waitUntil: 'domcontentloaded' });
        expect(dashboard, 'no HTTP response for /kasir/dashboard').not.toBeNull();
        expect(dashboard!.status(), 'unexpected HTTP status for /kasir/dashboard').toBeLessThan(400);

        await expectInertiaComponent(page, 'Cashier/Dashboard');
        await expect(page.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeVisible();
    });

    test('customer menu resolves Pages/Customer/Menu/Index.tsx', async ({ page }) => {
        expectTsxPageModule('Customer/Menu/Index');

        await page.addInitScript(() => {
            try {
                sessionStorage.setItem(
                    'minepos_customer',
                    JSON.stringify({ name: 'QA Cutover', phone: '', hasDiscountAccess: false }),
                );
            } catch {
                /* about:blank tidak punya sessionStorage; dijalankan lagi di origin aplikasi */
            }
        });

        const response = await page.goto('/pelanggan/menu', { waitUntil: 'domcontentloaded' });
        expect(response, 'no HTTP response for /pelanggan/menu').not.toBeNull();
        expect(response!.status(), 'unexpected HTTP status for /pelanggan/menu').toBeLessThan(400);

        await expectInertiaComponent(page, 'Customer/Menu/Index');
        await expect(page).toHaveTitle(/Menu - MinePOS/);
        await expect(page.getByPlaceholder('Cari menu favoritmu...')).toBeVisible();
    });

    test('public receipt resolves Pages/Receipt/Show.tsx', async ({ page }) => {
        expectTsxPageModule('Receipt/Show');

        const token = firstReceiptToken();
        const response = await page.goto(`/struk-pesanan/${token}`, {
            waitUntil: 'domcontentloaded',
        });
        expect(response, `no HTTP response for /struk-pesanan/${token}`).not.toBeNull();
        expect(response!.status(), `unexpected HTTP status for /struk-pesanan/${token}`).toBeLessThan(400);

        await expectInertiaComponent(page, 'Receipt/Show');
        await expect(page.locator('.receipt')).toBeVisible();
        await expect(page.getByText('No. Pesanan', { exact: true })).toBeVisible();
        await expect(page).toHaveTitle(/^Struk ORD-/);
    });
});
