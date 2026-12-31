import { test, expect, type Page, type Response } from '@playwright/test';

/**
 * Cakupan smoke untuk tiga titik masuk publik. Assertion sengaja
 * menghindari data bisnis hasil seed agar suite dapat berjalan pada database kosong.
 */
async function expectHealthyPage(page: Page, path: string): Promise<Response> {
  const response = await page.goto(path, { waitUntil: 'domcontentloaded' });

  expect(response, `no HTTP response for ${path}`).not.toBeNull();
  expect(response!.status(), `unexpected HTTP status for ${path}`).toBeLessThan(400);

  return response!;
}

/**
 * Cache identitas pelanggan di `sessionStorage.minepos_customer` disinkronkan
 * ke sesi server sebelum menu siap; telepon wajib valid (10–15 digit) agar
 * halaman menu tidak mengalihkan ke /pelanggan. Seed identitas agar shell
 * katalog itu sendiri yang diuji (tanpa perlu baris DB hasil seed).
 */
async function seedCustomerIdentity(page: Page): Promise<void> {
  await page.addInitScript(() => {
    try {
      sessionStorage.setItem(
        'minepos_customer',
        JSON.stringify({ name: 'QA Smoke', phone: '081200000000', hasDiscountAccess: false }),
      );
    } catch {
      /* about:blank tidak punya sessionStorage; dijalankan lagi di origin aplikasi */
    }
  });
}

test.describe('cashier', () => {
  test('login page renders the credential form', async ({ page }) => {
    await expectHealthyPage(page, '/kasir/login');

    await expect(page.locator('form')).toBeVisible();
    await expect(page.locator('#email')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
    await expect(page.getByRole('button', { name: /masuk/i })).toBeVisible();
  });

  for (const width of [360, 768]) {
    test(`login form fits a ${width}px viewport`, async ({ page }) => {
      await page.setViewportSize({ width, height: 800 });
      await expectHealthyPage(page, '/kasir/login');

      const form = page.locator('form');
      await expect(form).toBeVisible();

      const box = await form.boundingBox();
      expect(box, 'login form has no layout box').not.toBeNull();
      expect(box!.x).toBeGreaterThanOrEqual(0);
      expect(box!.x + box!.width).toBeLessThanOrEqual(width + 1);
      await expect(page.locator('#email')).toBeVisible();
    });
  }
});

test.describe('customer', () => {
  test('identity entry point renders the QR scan state', async ({ page }) => {
    await expectHealthyPage(page, '/pelanggan');

    await expect(page.getByText('Scan QR Meja')).toBeVisible();
  });

  test('menu page renders the catalogue shell', async ({ page }) => {
    await seedCustomerIdentity(page);
    await expectHealthyPage(page, '/pelanggan/menu');

    await expect(page).toHaveTitle(/Menu - MinePOS/);
    await expect(page.getByPlaceholder('Cari menu favoritmu...')).toBeVisible();
  });

  test('menu uses self-hosted Inter without external font requests', async ({ page }) => {
    const externalFontRequests: string[] = [];
    page.on('request', (request) => {
      const hostname = new URL(request.url()).hostname;
      if (hostname === 'fonts.googleapis.com' || hostname === 'fonts.gstatic.com') {
        externalFontRequests.push(request.url());
      }
    });

    await seedCustomerIdentity(page);
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });
    await page.evaluate(async () => {
      await document.fonts.ready;
    });

    const fontFamily = await page.evaluate(() => getComputedStyle(document.body).fontFamily);

    expect(fontFamily).toContain('Inter Variable');
    expect(externalFontRequests).toEqual([]);
  });
});

test.describe('admin', () => {
  test('Filament login page renders', async ({ page }) => {
    await expectHealthyPage(page, '/admin/login');

    await expect(page.locator('input[type="email"]')).toBeVisible();
    await expect(page.locator('input[type="password"]')).toBeVisible();
    await expect(page.locator('button[type="submit"]')).toBeVisible();
  });
});
