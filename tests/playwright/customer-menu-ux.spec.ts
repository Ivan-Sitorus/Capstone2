import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const EVIDENCE_DIR = path.resolve(process.cwd(), '.omo/evidence/customer-menu');
const WIDTHS = [360, 768, 1024, 1366] as const;

async function seedMenuCustomer(page: Page): Promise<void> {
  await page.addInitScript(() => {
    sessionStorage.setItem(
      'minepos_customer',
      JSON.stringify({ name: 'QA Menu', phone: '', hasDiscountAccess: false }),
    );
  });
}

async function seedLargeCart(page: Page): Promise<void> {
  await page.addInitScript(() => {
    sessionStorage.setItem(
      'minepos_customer_cart',
      JSON.stringify({
        version: 1,
        tableCode: null,
        items: [
          {
            menuId: 1,
            name: 'Espresso',
            price: 12000,
            discountedPrice: null,
            quantity: 89,
            image: null,
            availableServings: null,
            isAvailable: true,
          },
        ],
      }),
    );
  });
}

async function screenshot(page: Page, name: string): Promise<void> {
  fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
  await page.screenshot({ path: path.join(EVIDENCE_DIR, `${name}.png`), fullPage: false });
}

async function documentOverflow(page: Page): Promise<number> {
  return page.evaluate(
    () =>
      Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0) -
      window.innerWidth,
  );
}

test.describe('customer menu search', () => {
  test.beforeEach(async ({ page }) => {
    await seedMenuCustomer(page);
  });

  for (const width of WIDTHS) {
    test(`shared search box and brand focus ring @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

      const search = page.getByRole('searchbox', { name: 'Cari menu' });
      await expect(search).toBeVisible();
      await expect(page.locator('.menu-search')).toHaveCount(0);

      const field = page.locator('.ds-searchbox').first();
      await expect(field).toBeVisible();

      const geometry = await field.evaluate((element) => {
        const icon = element.querySelector('.ds-searchbox__icon') as HTMLElement;
        const input = element.querySelector('.ds-searchbox__input') as HTMLElement;
        return {
          iconCenter: icon.getBoundingClientRect().top + icon.getBoundingClientRect().height / 2,
          inputCenter: input.getBoundingClientRect().top + input.getBoundingClientRect().height / 2,
        };
      });
      expect(Math.abs(geometry.iconCenter - geometry.inputCenter)).toBeLessThanOrEqual(1);

      await search.focus();
      await expect
        .poll(() => field.evaluate((element) => getComputedStyle(element).boxShadow))
        .toContain('rgba(68, 64, 60');

      await expect(page.getByText(/Semua/).first()).toBeVisible();
      expect(await documentOverflow(page)).toBeLessThanOrEqual(1);

      await search.blur();
      await screenshot(page, `menu-${width}`);
    });
  }
});

test.describe('customer category chips', () => {
  test.beforeEach(async ({ page }) => {
    await seedMenuCustomer(page);
  });

  for (const width of WIDTHS) {
    test(`toggle appears only when chips overflow @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

      const row = page.locator('.chips');
      const toggle = page.locator('.chips-toggle');
      const overflows = await row.evaluate((element) => {
        const wrap = element.parentElement as HTMLElement;
        const wrapStyle = getComputedStyle(wrap);
        const available =
          wrap.clientWidth -
          parseFloat(wrapStyle.paddingLeft) -
          parseFloat(wrapStyle.paddingRight);
        const gap = parseFloat(getComputedStyle(element).columnGap) || 0;
        const content = Array.from(element.children).reduce(
          (sum, child) => sum + (child as HTMLElement).offsetWidth,
          gap * Math.max(0, element.children.length - 1),
        );
        return content > available + 1;
      });

      await expect(toggle).toHaveCount(overflows ? 1 : 0);

      if (!overflows) return;

      await expect(row).toHaveCount(1);
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(toggle).toHaveAttribute('aria-controls', await row.getAttribute('id') ?? '');
      await expect(row).toHaveCSS('flex-wrap', 'nowrap');
      expect(await row.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(
        true,
      );

      await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'true');
      await expect(row).toHaveCSS('flex-wrap', 'wrap');
      await expect(page.locator('.chips-toggle__icon')).toHaveCSS(
        'transform',
        /matrix\(-1, 0, 0, -1/,
      );

      await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(row).toHaveCSS('flex-wrap', 'nowrap');
      expect(await documentOverflow(page)).toBeLessThanOrEqual(1);
    });
  }

  test('toggle collapses when the row stops overflowing on resize', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 900 });
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

    const toggle = page.locator('.chips-toggle');
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');

    await page.setViewportSize({ width: 2600, height: 900 });
    await expect(toggle).toHaveCount(0);
    await expect(page.locator('.chips')).toHaveCSS('flex-wrap', 'nowrap');
  });
});

test.describe('customer menu group label', () => {
  test.beforeEach(async ({ page }) => {
    await seedMenuCustomer(page);
  });

  test('shows one count label per category, including Semua', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 900 });
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

    const label = page.locator('.menu-group__label').first();
    await expect(label).toBeVisible();
    await expect(label).toHaveCSS('text-transform', 'uppercase');
    await expect(label).toHaveText(/^\d+ Menu$/);
    await expect(page.locator('.menu-group__count')).toHaveCount(0);

    await page.getByRole('button', { name: 'Kopi', exact: true }).click();
    await expect(page.locator('.menu-group__label').first()).toHaveText(/^\d+ Menu$/);

    await page.getByRole('button', { name: 'Semua', exact: true }).click();
    await expect(page.locator('.menu-group__label').first()).toHaveText(/^\d+ Menu$/);
  });
});

test.describe('customer cart bar', () => {
  test('omits the cart-bar count badge and caps the bottom-nav badge at 9+', async ({ page }) => {
    await seedMenuCustomer(page);
    await seedLargeCart(page);
    await page.setViewportSize({ width: 360, height: 900 });
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

    await expect(page.locator('.cart-bar .nav-count-badge')).toHaveCount(0);
    await expect(page.locator('.cart-bar__count')).toHaveText('89 item di keranjang');

    const navBadge = page.locator('.bottom-nav .nav-count-badge');
    await expect(navBadge).toBeVisible();
    await expect(navBadge).toHaveText('9+');
    await expect(navBadge).toHaveAttribute('aria-hidden', 'true');

    await screenshot(page, 'menu-cart-bar-360');
  });
});

test.describe('customer page titles', () => {
  test.beforeEach(async ({ page }) => {
    await seedMenuCustomer(page);
  });

  for (const width of [360, 768, 1024, 1366] as const) {
    test(`history title uses the eyebrow style @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pelanggan/riwayat', { waitUntil: 'networkidle' });

      const title = page.getByRole('heading', { name: 'Riwayat', level: 1 });
      await expect(title).toBeVisible();
      await expect(title).toHaveClass(/type-page-title--eyebrow/);
      await expect(title).toHaveCSS('text-transform', 'uppercase');
      await expect(page.locator('.page-header__subtitle')).toContainText('Total Pesanan:');

      await screenshot(page, `history-${width}`);
    });
  }

  test('cart title uses the eyebrow style at 360', async ({ page }) => {
    await seedLargeCart(page);
    await page.setViewportSize({ width: 360, height: 900 });
    await page.goto('/pelanggan/keranjang', { waitUntil: 'networkidle' });

    const title = page.getByRole('heading', { name: 'Keranjang', level: 1 });
    await expect(title).toBeVisible();
    await expect(title).toHaveClass(/type-page-title--eyebrow/);
    await expect(title).toHaveCSS('text-transform', 'uppercase');
    await expect(page.locator('.page-header__subtitle')).toContainText('Item Tersimpan: 89');

    await screenshot(page, 'cart-360');
  });
});
