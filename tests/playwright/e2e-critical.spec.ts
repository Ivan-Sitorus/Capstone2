import { test, expect, type Locator, type Page } from '@playwright/test';
import fs from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { E2E_CRITICAL_BASE_URL, E2E_CRITICAL_DB_FILE } from './support/e2e-env';

/**
 * P10-02 critical cashier/admin flows for the `vps` profile.
 *
 * The suite is environment-driven so the same spec can be pointed at the
 * Vercel deployment later:
 *
 *   BASE_URL=http://127.0.0.1:8010 \
 *   E2E_CASHIER_EMAIL=kasir@minepos.com E2E_CASHIER_PASSWORD=password \
 *   E2E_ADMIN_EMAIL=admin@minepos.com E2E_ADMIN_PASSWORD=password \
 *   npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium
 *
 * `E2E_TABLE_CODE` is the customer table used for the QRIS proof flow.
 * When unset it is resolved from the seeded critical DB, because
 * DemoCafeSeeder generates deterministic but non-fixed short codes. Defaults
 * target the dedicated local `migrate:fresh --seed` server on port 8010.
 */
const BASE_URL = process.env.BASE_URL ?? process.env.PLAYWRIGHT_BASE_URL ?? E2E_CRITICAL_BASE_URL;
const CASHIER_EMAIL = process.env.E2E_CASHIER_EMAIL ?? 'kasir@minepos.com';
const CASHIER_PASSWORD = process.env.E2E_CASHIER_PASSWORD ?? 'password';
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'admin@minepos.com';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? process.env.DEMO_PASSWORD ?? 'password';

let cachedTableCode: string | null = null;

function resolveTableCode(): string {
    const override = process.env.E2E_TABLE_CODE?.trim();

    if (override) return override;

    if (cachedTableCode) return cachedTableCode;

    if (!fs.existsSync(E2E_CRITICAL_DB_FILE)) {
        throw new Error(
            `E2E_TABLE_CODE is unset and the seeded critical DB was not found at ${E2E_CRITICAL_DB_FILE}. ` +
                'Run with PLAYWRIGHT_WEB_SERVER=1 or set E2E_TABLE_CODE.',
        );
    }

    const database = new DatabaseSync(E2E_CRITICAL_DB_FILE, { readOnly: true });

    try {
        const row = database
            .prepare('select short_code from cafe_tables order by id limit 1')
            .get() as { short_code?: string } | undefined;

        if (!row?.short_code) {
            throw new Error(`No seeded cafe table in ${E2E_CRITICAL_DB_FILE}`);
        }

        cachedTableCode = row.short_code;

        return cachedTableCode;
    } finally {
        database.close();
    }
}

function readCriticalOrderStatus(publicId: string): { status: string; payment_method: string | null } | null {
    if (!fs.existsSync(E2E_CRITICAL_DB_FILE)) return null;

    const database = new DatabaseSync(E2E_CRITICAL_DB_FILE, { readOnly: true });

    try {
        const row = database
            .prepare('select status, payment_method from orders where public_id = ?')
            .get(publicId) as { status: string; payment_method: string | null } | undefined;

        return row ?? null;
    } finally {
        database.close();
    }
}

function readCriticalOrdersByPhone(
    phone: string,
): Array<{ order_code: string; public_id: string | null; status: string }> {
    if (!fs.existsSync(E2E_CRITICAL_DB_FILE)) return [];

    const database = new DatabaseSync(E2E_CRITICAL_DB_FILE, { readOnly: true });

    try {
        return database
            .prepare('select order_code, public_id, status from orders where phone = ? order by id')
            .all(phone) as Array<{ order_code: string; public_id: string | null; status: string }>;
    } finally {
        database.close();
    }
}

const RUN_ID = `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;

let phoneSequence = 0;

/** Nomor telepon 14 digit yang unik per pemanggilan (valid 10–15 digit). */
function uniqueCustomerPhone(): string {
    phoneSequence += 1;
    const timestamp = Date.now().toString().slice(-9);

    return `08${timestamp}${String(phoneSequence).padStart(3, '0')}`;
}

// A valid 1x1 PNG. The server validates the uploaded file by MIME/extension.
const PROOF_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZlS8AAAAASUVORK5CYII=',
    'base64',
);

test.setTimeout(120_000);

function appUrl(path: string): string {
    return `${BASE_URL.replace(/\/$/, '')}${path}`;
}

function parseRupiah(value: string): number {
    const digits = value.replace(/[^\d]/g, '');

    return digits === '' ? 0 : Number(digits);
}

async function loginCashier(page: Page): Promise<void> {
    await page.goto(appUrl('/kasir/login'), { waitUntil: 'domcontentloaded' });
    await page.locator('#email').fill(CASHIER_EMAIL);
    await page.locator('#password').fill(CASHIER_PASSWORD);
    await page.getByRole('button', { name: /^masuk$/i }).click();
    await page.waitForURL(/\/kasir\/(pesanan-baru|dasbor)/, { timeout: 20_000 });
}

async function loginAdmin(page: Page): Promise<void> {
    await page.goto(appUrl('/admin/login'), { waitUntil: 'domcontentloaded' });
    await page.locator('input[type="email"]').fill(ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(ADMIN_PASSWORD);
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await page.waitForURL((url) => url.pathname === '/admin', { timeout: 30_000 });
    await expect(page.getByRole('link', { name: 'Ekspor Laporan' })).toBeVisible();
}

/**
 * Add the first N available menus to the cashier cart and return their names.
 * Clicking `.first()` each time is deliberate: an added item is replaced by a
 * quantity stepper, so the next available "+ Tambah" belongs to another card.
 */
async function addFirstAvailableMenus(page: Page, count: number): Promise<string[]> {
    const names: string[] = [];
    const tiles = page.locator('.menu-tile:not([disabled])');

    await expect(tiles.first()).toBeVisible();
    expect(await tiles.count()).toBeGreaterThanOrEqual(count);

    for (let index = 0; index < count; index += 1) {
        const tile = tiles.nth(index);
        names.push((await tile.locator('.menu-tile__name').innerText()).trim());
        await tile.click();
        await expect(page.locator('.pos__cart-count')).toHaveText(String(index + 1));
    }

    return names;
}

async function submitCashierPayment(
    page: Page,
    customerName: string,
    method: 'cash' | 'qris' | 'pay_later',
    customerPhone?: string,
): Promise<void> {
    await page.getByRole('button', { name: /BAYAR/ }).click();
    await expect(page.locator('.pay-modal')).toBeVisible();

    await page.locator('#pay-customer-name').fill(customerName);
    if (customerPhone) {
        await page.locator('#pay-customer-phone').fill(customerPhone);
    }
    await page
        .locator('.pay-option')
        .nth(method === 'cash' ? 0 : method === 'qris' ? 1 : 2)
        .click();
    await page.getByRole('button', { name: /^Konfirmasi Pembayaran$/ }).click();

    await expect(page.getByText('Pesanan Diterima!')).toBeVisible({ timeout: 30_000 });
    await page.locator('.success-popup__ok').click();
}

async function createCashierOrder(
    page: Page,
    customerName: string,
    method: 'cash' | 'qris' | 'pay_later',
    customerPhone?: string,
): Promise<string[]> {
    await loginCashier(page);
    await page.goto(appUrl('/kasir/pesanan-baru'), { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.pos__grid')).toBeVisible();

    const menuNames = await addFirstAvailableMenus(page, 2);
    await submitCashierPayment(page, customerName, method, customerPhone);

    return menuNames;
}

/**
 * Buat pesanan lama milik sebuah nomor telepon lewat UI kasir, lalu kembalikan
 * kode pesanannya. Dipakai regresi pelanggan kembali yang hanya berbekal
 * nomor telepon (tanpa sesi pelanggan).
 */
async function createOldCustomerOrder(page: Page, customerName: string, phone: string): Promise<string> {
    await createCashierOrder(page, customerName, 'cash', phone);

    const orders = readCriticalOrdersByPhone(phone);
    expect(orders, `cashier order for ${phone}`).toHaveLength(1);
    expect(orders[0].order_code, 'order code for returning customer').toBeTruthy();

    return orders[0].order_code;
}

async function addCustomerCartItems(page: Page, count: number): Promise<string[]> {
    const names: string[] = [];
    const cartItems = page.locator('.cart-aside .cart-item');

    for (let index = 0; index < count; index += 1) {
        const addButton = page.getByRole('button', { name: /^\+ Tambah$/ }).first();
        await expect(addButton).toBeVisible();

        const card = addButton.locator('xpath=ancestor::article[contains(@class, "menu-card")]');
        names.push((await card.locator('.menu-card__name').innerText()).trim());
        await addButton.click();
        await expect(cartItems).toHaveCount(index + 1);
    }

    return names;
}

function orderCardByCode(page: Page, orderCode: string): Locator {
    return page.locator('.order-card').filter({ hasText: orderCode }).first();
}

test.describe('critical cashier and admin flows on the vps profile', () => {
    test('cashier logs in with valid credentials', async ({ page }) => {
        await loginCashier(page);

        await expect(page).toHaveURL(/\/kasir\/(pesanan-baru|dasbor)/);
        await expect(page).toHaveTitle(/Pesanan Baru|Dashboard/);
        await expect(page.getByPlaceholder('Cari menu...')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Keranjang Pesanan', level: 2 })).toBeVisible();
    });

    test('invalid cashier credentials show an error and stay on the login page', async ({ page }) => {
        await page.goto(appUrl('/kasir/login'), { waitUntil: 'domcontentloaded' });
        await page.locator('#email').fill(CASHIER_EMAIL);
        await page.locator('#password').fill(`definitely-wrong-${RUN_ID}`);
        await page.getByRole('button', { name: /^masuk$/i }).click();

        await expect(page.getByRole('alert').filter({ hasText: 'Email atau kata sandi salah' })).toBeVisible({
            timeout: 20_000,
        });
        await expect(page).toHaveURL(/\/kasir\/login/);
        await expect(page.locator('#email')).toBeVisible();
    });

    test('cash order with 2 items appears in Pesanan Aktif', async ({ page }) => {
        const customerName = `P10 Cash ${RUN_ID}`;
        const menuNames = await createCashierOrder(page, customerName, 'cash');

        expect(menuNames).toHaveLength(2);

        await page.goto(appUrl('/kasir/pesanan-aktif'), { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { name: 'Pesanan Aktif', level: 1 })).toBeVisible();

        const newestCard = page.locator('.order-card').first();
        await expect(newestCard).toBeVisible();
        await expect(newestCard).toHaveAttribute('data-status', 'pending');
        await expect(newestCard.locator('.order-card__method')).toContainText('Tunai');

        const orderCode = (await newestCard.locator('.order-card__code').innerText()).trim();
        expect(orderCode.length).toBeGreaterThan(3);

        await newestCard.getByRole('button', { name: 'Detail' }).click();
        await page.waitForURL(/\/kasir\/pesanan\/.+/);

        await expect(page.getByRole('heading', { name: new RegExp(`Detail Pesanan ${orderCode}`) })).toBeVisible();
        await expect(page.getByText(customerName, { exact: true })).toBeVisible();
        for (const menuName of menuNames) {
            await expect(page.locator('.items-table__name').filter({ hasText: menuName })).toBeVisible();
        }
    });

    test('QRIS proof is uploaded, accepted, and the order reaches processing/completed', async ({ browser }) => {
        const customerName = `P10 QRIS ${RUN_ID}`;
        const customer = await browser.newContext();
        const customerPage = await customer.newPage();

        // Customer: bind identity to a seeded table and submit an order.
        await customerPage.goto(appUrl(`/pelanggan?meja=${resolveTableCode()}`), { waitUntil: 'domcontentloaded' });
        await expect(customerPage.getByRole('heading', { name: /^Meja \d+$/ })).toBeVisible();
        await customerPage.locator('input[placeholder="Masukkan nama lengkap"]').fill(customerName);
        await customerPage.locator('input[placeholder="0812 3456 7890"]').fill('081234567890');
        await customerPage.getByRole('button', { name: /^Masuk$/ }).click();
        await customerPage.waitForURL(/\/pelanggan\/menu/);

        await expect(customerPage.locator('.menu-card').first()).toBeVisible();
        await addCustomerCartItems(customerPage, 2);
        await expect(customerPage.locator('.cart-aside .cart-item')).toHaveCount(2);
        await customerPage
            .locator('.cart-aside')
            .getByRole('button', { name: /Lanjut Pembayaran/ })
            .click();
        await customerPage.waitForURL(/\/pelanggan\/pesanan\/[^/]+\/pembayaran$/);

        await customerPage.getByRole('radio', { name: /QRIS/i }).click();
        await customerPage.getByRole('button', { name: /^Konfirmasi Pembayaran$/ }).click();

        // QRIS goes straight to the upload page (still Draft); cash would go
        // straight to the unified order page.
        await customerPage.waitForURL(/\/pelanggan\/pesanan\/[^/]+\/pembayaran\/qris$/);
        await expect(
            customerPage.getByRole('heading', { name: 'Pembayaran QRIS', level: 1 }),
        ).toBeVisible();
        await expect(customerPage.locator('#proof-upload')).toBeAttached();

        const orderMatch = new URL(customerPage.url()).pathname.match(
            /^\/pelanggan\/pesanan\/([0-9a-f-]{36})\/pembayaran\/qris$/,
        );
        expect(orderMatch).not.toBeNull();
        const orderPublicId = orderMatch![1];

        // Regression: choosing QRIS must not submit the order. The order stays
        // Draft, so back on the Draft upload page returns to payment choice
        // (not to the receipt), and re-choosing QRIS lands back on upload.
        expect(readCriticalOrderStatus(orderPublicId)).toMatchObject({
            status: 'draft',
            payment_method: null,
        });
        await customerPage.getByRole('button', { name: 'Kembali ke pilihan pembayaran' }).click();
        await customerPage.waitForURL(new RegExp(`/pelanggan/pesanan/${orderPublicId}/pembayaran$`));
        await expect(customerPage.getByRole('heading', { name: 'Pilih Cara Bayar', level: 1 })).toBeVisible();
        await expect(customerPage.getByRole('radio', { name: /QRIS/i })).toBeVisible();
        expect(readCriticalOrderStatus(orderPublicId)).toMatchObject({
            status: 'draft',
            payment_method: null,
        });

        await customerPage.getByRole('radio', { name: /QRIS/i }).click();
        await customerPage.getByRole('button', { name: /^Konfirmasi Pembayaran$/ }).click();
        await customerPage.waitForURL(new RegExp(`/pelanggan/pesanan/${orderPublicId}/pembayaran/qris$`));
        await expect(
            customerPage.getByRole('heading', { name: 'Pembayaran QRIS', level: 1 }),
        ).toBeVisible();
        await expect(customerPage.locator('#proof-upload')).toBeAttached();
        expect(readCriticalOrderStatus(orderPublicId)).toMatchObject({
            status: 'draft',
            payment_method: null,
        });

        await customerPage.locator('#proof-upload').setInputFiles({
            name: 'p10-02-proof.png',
            mimeType: 'image/png',
            buffer: PROOF_PNG,
        });
        await customerPage.getByRole('button', { name: /Kirim Bukti Pembayaran/ }).click();
        await customerPage.waitForURL(/\/pesanan\/[0-9a-f-]{36}$/, { timeout: 30_000 });

        const submittedOrderUrl = customerPage.url();
        const submittedPublicId = new URL(submittedOrderUrl).pathname.split('/').pop() ?? '';
        expect(submittedPublicId).toMatch(/^[0-9a-f-]{36}$/);

        // Owner view of the unified order page: navigation lives in the bottom
        // actions only (no top back link), alongside the waiting banner,
        // proof-submitted note, polling hint, and no one-off "Bukti Dikirim!".
        await expect(customerPage.locator('.receipt-page__top')).toHaveCount(0);
        await expect(customerPage.locator('.receipt-page__back')).toHaveCount(0);
        await expect(customerPage.getByRole('link', { name: /Kembali/ })).toHaveCount(0);
        await expect(
            customerPage.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' }),
        ).toBeVisible({ timeout: 20_000 });
        await expect(
            customerPage.getByText('Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.'),
        ).toBeVisible({ timeout: 20_000 });
        await expect(customerPage.getByText('Halaman ini otomatis update setiap 15 detik')).toBeVisible();
        await expect(customerPage.getByText('Bukti Dikirim!')).toHaveCount(0);
        await expect(
            customerPage.getByRole('button', {
                name: 'Upload Bukti Pembayaran (opsional)',
                exact: true,
            }),
        ).toHaveCount(0);
        const ownerActions = customerPage.locator('.receipt-page__actions');
        await expect(ownerActions).toBeVisible();
        await expect(ownerActions.getByRole('button', { name: 'Kembali ke Riwayat', exact: true })).toBeVisible();

        // "Kembali ke Riwayat" leads from the waiting order page to customer history.
        await customerPage.getByRole('button', { name: 'Kembali ke Riwayat', exact: true }).click();
        await customerPage.waitForURL(/\/pelanggan\/riwayat$/);

        // Read the generated order code from the real customer history UI.
        const historyCard = customerPage.locator('.history-card').first();
        await expect(historyCard).toBeVisible();
        await expect(historyCard.locator('.ds-badge')).toHaveText('Menunggu Kasir');
        const orderCode = (await historyCard.locator('.history-card__code').innerText()).trim();
        expect(orderCode.length).toBeGreaterThan(3);

        // Status filters are server-side query requests and filter totals/cards.
        const filterGroup = customerPage.getByRole('group', { name: 'Filter status pesanan' });
        await filterGroup.getByRole('button', { name: 'Pending', exact: true }).click();
        await expect(customerPage).toHaveURL(/\/pelanggan\/riwayat\?status=pending$/);
        await expect(customerPage.locator('.history-card').filter({ hasText: orderCode })).toBeVisible();
        await filterGroup.getByRole('button', { name: 'Selesai', exact: true }).click();
        await expect(customerPage).toHaveURL(/\/pelanggan\/riwayat\?status=completed$/);
        await expect(customerPage.getByText('Belum ada pesanan')).toBeVisible();
        await expect(customerPage.locator('.history-card')).toHaveCount(0);
        await filterGroup.getByRole('button', { name: 'Semua', exact: true }).click();
        await expect(customerPage).toHaveURL(/\/pelanggan\/riwayat$/);
        await expect(customerPage.locator('.history-card').filter({ hasText: orderCode })).toBeVisible();

        // History "Detail" is a same-tab link to the unified order page, not a modal.
        const detailLink = customerPage
            .locator('.history-card')
            .filter({ hasText: orderCode })
            .locator('.history-card__detail');
        await expect(detailLink).toBeVisible();
        await expect(detailLink).toHaveText('Detail');
        const receiptHref = await detailLink.getAttribute('href');
        expect(receiptHref).toMatch(new RegExp(`/pesanan/${submittedPublicId}$`));
        await expect(customerPage.getByRole('dialog')).toHaveCount(0);
        await detailLink.click();
        await customerPage.waitForURL(new RegExp(`/pesanan/${submittedPublicId}$`));
        await expect(customerPage.locator('.receipt')).toBeVisible();
        await expect(customerPage.getByText('Struk Pesanan', { exact: true })).toHaveCount(0);

        await customer.close();

        // Cashier: verify the submitted proof and accept it.
        const cashier = await browser.newContext();
        const cashierPage = await cashier.newPage();
        await loginCashier(cashierPage);
        await cashierPage.goto(appUrl('/kasir/pesanan-aktif'), { waitUntil: 'domcontentloaded' });

        await cashierPage.getByPlaceholder('Cari ID pesanan').fill(orderCode);
        const qrisCard = orderCardByCode(cashierPage, orderCode);
        await expect(qrisCard).toBeVisible({ timeout: 20_000 });
        await expect(qrisCard).toHaveAttribute('data-status', 'submitted');
        await expect(qrisCard).toContainText('Menunggu Kasir');
        await expect(qrisCard.getByRole('button', { name: 'Lihat Bukti' })).toBeVisible();

        const proofResponsePromise = cashierPage.waitForResponse((response) => response.url().includes('/qris/bukti'), {
            timeout: 20_000,
        });
        await qrisCard.getByRole('button', { name: 'Lihat Bukti' }).click();
        const proofResponse = await proofResponsePromise;
        expect(proofResponse.status()).toBe(200);
        expect(proofResponse.headers()['content-type']).toContain('image/png');

        const modal = cashierPage.locator('.cashier-modal').filter({ hasText: 'Konfirmasi Pembayaran QRIS' });
        await expect(modal).toBeVisible();
        const proofImage = modal.locator('img[alt="Bukti QRIS"]');
        await expect(proofImage).toBeVisible();
        await expect(proofImage).toHaveJSProperty('naturalWidth', 1, { timeout: 20_000 });

        await modal.getByRole('button', { name: /^Konfirmasi Pembayaran$/ }).click();
        await expect(orderCardByCode(cashierPage, orderCode)).toHaveAttribute('data-status', 'pending', {
            timeout: 20_000,
        });

        // Accepting QRIS yields pending; the cashier must still press Diproses
        // before the order enters processing.
        const pendingQrisCard = orderCardByCode(cashierPage, orderCode);
        await pendingQrisCard.getByRole('button', { name: 'Opsi pesanan' }).click();
        await pendingQrisCard.getByRole('button', { name: 'Diproses' }).click();
        await expect(orderCardByCode(cashierPage, orderCode)).toHaveAttribute('data-status', 'processing', {
            timeout: 20_000,
        });

        // Complete it from the order detail page, matching the app's state machine.
        await orderCardByCode(cashierPage, orderCode).getByRole('button', { name: 'Detail' }).click();
        await cashierPage.waitForURL(/\/kasir\/pesanan\/.+/);
        await expect(
            cashierPage.getByRole('heading', { name: new RegExp(`Detail Pesanan ${orderCode}`) }),
        ).toBeVisible();
        await expect(cashierPage.getByRole('button', { name: 'Tandai Selesai' })).toBeVisible();
        await cashierPage.getByRole('button', { name: 'Tandai Selesai' }).click();

        await expect(cashierPage.locator('.order-show__status-area')).toContainText('Selesai', { timeout: 20_000 });
        await cashier.close();
    });

    test('returning customer via identity form sees old order without creating a new order', async ({
        page,
        browser,
    }) => {
        const tableCode = resolveTableCode();
        const phone = uniqueCustomerPhone();
        const customerName = `P10 Return ${RUN_ID}`;

        // Old order exists for this phone only; no customer session is involved.
        const orderCode = await createOldCustomerOrder(page, customerName, phone);
        expect(readCriticalOrdersByPhone(phone)).toHaveLength(1);

        const customerContext = await browser.newContext();
        const customerPage = await customerContext.newPage();
        const orderPosts: string[] = [];
        customerPage.on('request', (request) => {
            if (request.method() === 'POST' && new URL(request.url()).pathname.startsWith('/api/pesanan')) {
                orderPosts.push(request.url());
            }
        });

        try {
            // Fresh context: no cookies and no sessionStorage -> Identity form renders.
            await customerPage.goto(appUrl(`/pelanggan?meja=${tableCode}`), { waitUntil: 'domcontentloaded' });
            await expect(customerPage.getByRole('heading', { name: /^Meja \d+$/ })).toBeVisible();
            await expect(
                customerPage.locator('input[placeholder="Masukkan nama lengkap"]'),
            ).toBeVisible();

            await customerPage.locator('input[placeholder="Masukkan nama lengkap"]').fill(customerName);
            await customerPage.locator('input[placeholder="0812 3456 7890"]').fill(phone);
            await customerPage.getByRole('button', { name: /^Masuk$/ }).click();
            await customerPage.waitForURL(/\/pelanggan\/menu/);
            await expect(customerPage.locator('.menu-card').first()).toBeVisible();

            // Identity form wrote the sessionStorage cache and bound the server session.
            const cached = await customerPage.evaluate(() => {
                const raw = sessionStorage.getItem('minepos_customer');

                return raw ? (JSON.parse(raw) as Record<string, unknown>) : null;
            });
            expect(cached).toMatchObject({ name: customerName, phone, tableCode });
            expect(typeof cached?.tableNumber).toBe('string');

            // Server-canonical session: revisiting the entry point redirects to the menu.
            await customerPage.goto(appUrl(`/pelanggan?meja=${tableCode}`), { waitUntil: 'domcontentloaded' });
            await expect(customerPage).toHaveURL(/\/pelanggan\/menu\?meja=/);
            expect(new URL(customerPage.url()).pathname).toBe('/pelanggan/menu');

            await customerPage.goto(appUrl('/pelanggan/riwayat'), { waitUntil: 'domcontentloaded' });
            await expect(customerPage.getByRole('heading', { name: 'Riwayat', level: 1 })).toBeVisible();

            const oldOrderCard = customerPage.locator('.history-card').filter({ hasText: orderCode });
            await expect(oldOrderCard).toBeVisible({ timeout: 20_000 });
            await expect(customerPage.locator('.history-card')).toHaveCount(1);

            // Restoring identity and opening history must not place a new order.
            expect(orderPosts).toEqual([]);
            const ordersAfter = readCriticalOrdersByPhone(phone);
            expect(ordersAfter).toHaveLength(1);
            expect(ordersAfter[0].order_code).toBe(orderCode);
        } finally {
            await customerContext.close();
        }
    });

    test('cache-only identity sync on Riwayat shows old order without creating a new order', async ({
        page,
        browser,
    }) => {
        const tableCode = resolveTableCode();
        const phone = uniqueCustomerPhone();
        const customerName = `P10 Cache ${RUN_ID}`;

        const orderCode = await createOldCustomerOrder(page, customerName, phone);
        expect(readCriticalOrdersByPhone(phone)).toHaveLength(1);

        const customerContext = await browser.newContext();
        const customerPage = await customerContext.newPage();
        const orderPosts: string[] = [];
        customerPage.on('request', (request) => {
            if (request.method() === 'POST' && new URL(request.url()).pathname.startsWith('/api/pesanan')) {
                orderPosts.push(request.url());
            }
        });
        await customerPage.addInitScript(
            ({ name, seededPhone, seededTableCode }) => {
                try {
                    sessionStorage.setItem(
                        'minepos_customer',
                        JSON.stringify({
                            name,
                            phone: seededPhone,
                            hasDiscountAccess: false,
                            tableCode: seededTableCode,
                        }),
                    );
                } catch {
                    /* about:blank tidak punya sessionStorage; dijalankan lagi di origin aplikasi */
                }
            },
            { name: customerName, seededPhone: phone, seededTableCode: tableCode },
        );

        try {
            // Server session is empty; History must sync the cached identity via
            // JSON POST and reload orders without creating a new order.
            await customerPage.goto(appUrl('/pelanggan/riwayat'), { waitUntil: 'domcontentloaded' });
            await expect(customerPage.getByRole('heading', { name: 'Riwayat', level: 1 })).toBeVisible();

            const oldOrderCard = customerPage.locator('.history-card').filter({ hasText: orderCode });
            await expect(oldOrderCard).toBeVisible({ timeout: 20_000 });
            await expect(customerPage.locator('.history-card')).toHaveCount(1);

            const cached = await customerPage.evaluate(() => {
                const raw = sessionStorage.getItem('minepos_customer');

                return raw ? (JSON.parse(raw) as Record<string, unknown>) : null;
            });
            expect(cached).toMatchObject({ name: customerName, phone, tableCode });

            // Sync bound the server session: the entry point now auto-skips the form.
            await customerPage.goto(appUrl(`/pelanggan?meja=${tableCode}`), { waitUntil: 'domcontentloaded' });
            await expect(customerPage).toHaveURL(/\/pelanggan\/menu\?meja=/);

            expect(orderPosts).toEqual([]);
            const ordersAfter = readCriticalOrdersByPhone(phone);
            expect(ordersAfter).toHaveLength(1);
            expect(ordersAfter[0].order_code).toBe(orderCode);
        } finally {
            await customerContext.close();
        }
    });

    test('pay-later order accepts a partial payment and updates the remaining balance', async ({ page }) => {
        const customerName = `P10 Piutang ${RUN_ID}`;
        await createCashierOrder(page, customerName, 'pay_later');

        await page.goto(appUrl('/kasir/piutang'), { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { name: 'Piutang', level: 1 })).toBeVisible();

        await page.getByPlaceholder('Cari ID pesanan, pelanggan, atau telepon').fill(customerName);
        await page.getByRole('button', { name: /^Cari$/ }).click();

        const row = page.locator('.receivables-table tbody tr').filter({ hasText: customerName }).first();
        await expect(row).toBeVisible({ timeout: 20_000 });
        const cells = row.locator('td');

        const total = parseRupiah(await cells.nth(2).innerText());
        const paidBefore = parseRupiah(await cells.nth(3).innerText());
        const remainingBefore = parseRupiah(await cells.nth(4).innerText());
        expect(total).toBeGreaterThan(1);
        expect(paidBefore).toBe(0);
        expect(remainingBefore).toBe(total);
        await expect(row).toContainText('Belum Lunas');

        const orderCode = (await cells.nth(0).locator('.history-table__code').innerText()).trim();
        const partial = Math.max(1, Math.floor(total / 2));
        expect(partial).toBeLessThan(total);

        await row.locator('.receivable-row__toggle').click();
        const desktopDetails = page.locator('.receivables-table-wrap .receivable-details');
        await expect(desktopDetails).toBeVisible();
        await desktopDetails.getByRole('button', { name: 'Catat Pembayaran' }).click();

        const paymentModal = page.locator('.payment-modal');
        await expect(paymentModal).toBeVisible();
        await paymentModal.locator('input.cashier-input').first().fill(String(partial));
        await paymentModal.getByRole('button', { name: 'Simpan Pembayaran' }).click();
        await expect(paymentModal).toBeHidden({ timeout: 20_000 });

        const paidRow = page.locator('.receivables-table tbody tr').filter({ hasText: orderCode }).first();
        await expect(paidRow).toBeVisible();
        await expect.poll(async () => parseRupiah(await paidRow.locator('td').nth(3).innerText())).toBe(partial);
        expect(parseRupiah(await paidRow.locator('td').nth(4).innerText())).toBe(total - partial);
        await expect(paidRow).toContainText('Belum Lunas');

        const paidToggle = paidRow.locator('.receivable-row__toggle');
        if ((await paidToggle.getAttribute('aria-expanded')) !== 'true') {
            await paidToggle.click();
        }
        const details = page.locator('.receivables-table-wrap .receivable-details');
        await expect(details).toBeVisible();
        expect(parseRupiah(await details.locator('.receivable-details__amount').first().innerText())).toBe(partial);
    });

    test('sales export downloads a real XLSX attachment', async ({ page }) => {
        await loginAdmin(page);
        await page.goto(appUrl('/admin/ekspor-laporan'), { waitUntil: 'domcontentloaded' });
        await page.waitForURL(/\/admin\/ekspor-laporan/);

        const downloadButtons = page.getByRole('button', { name: 'Download Excel' });
        await expect(downloadButtons).toHaveCount(4, { timeout: 20_000 });
        await expect(page.getByText('Penjualan', { exact: true }).first()).toBeVisible();

        let exportResponseStatus: number | null = null;
        let contentDisposition = '';

        page.on('response', (response) => {
            if (!response.url().includes('/exports/')) return;
            exportResponseStatus = response.status();
            contentDisposition = response.headers()['content-disposition'] ?? '';
        });

        const [download] = await Promise.all([
            page.waitForEvent('download', { timeout: 60_000 }),
            downloadButtons.first().click(),
        ]);

        expect(await download.failure()).toBeNull();
        expect(download.suggestedFilename()).toMatch(/^penjualan_\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.xlsx$/);

        // `content-disposition` and the ZIP/XLSX magic bytes prove this is a
        // real attachment, not an HTML error page saved with an xlsx name.
        expect(exportResponseStatus).toBe(200);
        expect(contentDisposition.toLowerCase()).toContain('attachment');
        expect(contentDisposition).toContain('.xlsx');

        const downloadedPath = await download.path();
        expect(downloadedPath).not.toBeNull();
        const bytes = fs.readFileSync(downloadedPath as string);
        expect(bytes.subarray(0, 2).toString('latin1')).toBe('PK');
        expect(bytes.length).toBeGreaterThan(1000);
    });

    test('datamining resource index renders with its table on the vps profile', async ({ page }) => {
        await loginAdmin(page);

        // vps/vercel expose datamining through auto-discovered Filament
        // resources, not through the Android-only snapshot page. The slug is
        // singular and comes from PrediksiMenuResource::$slug.
        const response = await page.goto(appUrl('/admin/prediksi-menu'), { waitUntil: 'domcontentloaded' });
        expect(response, 'no HTTP response for the datamining resource index').not.toBeNull();
        expect(response!.status(), 'datamining resource index HTTP status').toBe(200);
        await page.waitForURL(/\/admin\/prediksi-menu$/);

        await expect(page.getByRole('heading', { name: 'Prediksi Menu', level: 1 })).toBeVisible();
        const table = page.locator('table.fi-ta-table');
        await expect(table).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Waktu Run' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Jumlah Menu' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Buat Prediksi Menu' })).toBeVisible();
    });

    test('snapshot data mining page is absent on the vps profile (android-only)', async ({ page }) => {
        await loginAdmin(page);

        // This is the real contract, in both directions: DataminingSnapshotPage
        // sets `$isDiscovered = false` and AdminPanelProvider registers it only
        // in ANDROID_PAGES, so vps/vercel must not resolve the route. The
        // Android-side coverage stays in
        // tests/Feature/Admin/DataminingSnapshotPageTest and
        // tests/Feature/Android/AndroidExportCutTest; this Playwright case
        // guards the server profiles against accidentally registering it.
        const response = await page.goto(appUrl('/admin/snapshot-data-mining'), {
            waitUntil: 'domcontentloaded',
        });
        expect(response, 'no HTTP response for the android-only snapshot page').not.toBeNull();
        expect(response!.status(), 'snapshot page must not exist on vps').toBe(404);
    });
});
