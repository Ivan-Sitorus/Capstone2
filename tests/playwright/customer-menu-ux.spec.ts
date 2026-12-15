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

interface MenuDataResponse {
  menus: Array<{ id: number; name: string }>;
  filters: { category: number | null; search: string };
  pagination: { page: number; per_page: number; total: number; has_more: boolean };
}

function isMenuDataResponse(response: { url(): string }): boolean {
  return new URL(response.url()).pathname.endsWith('/pelanggan/menu/data');
}

async function menuTotal(page: Page): Promise<number> {
  const label = page.locator('.menu-group__label').first();
  await expect(label).toHaveText(/^\d+ Menu$/);
  return Number.parseInt((await label.innerText()).replace(/[^\d]/g, ''), 10);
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

  test('filters server-side after the search debounce and clears back to the full catalog', async ({
    page,
  }) => {
    await seedMenuCustomer(page);
    await page.setViewportSize({ width: 1024, height: 900 });
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

    const search = page.getByRole('searchbox', { name: 'Cari menu' });
    await expect(search).toBeVisible();
    const initialTotal = await menuTotal(page);
    expect(initialTotal).toBeGreaterThan(0);
    const initialCards = await page.locator('.menu-card').count();
    expect(initialCards).toBeGreaterThan(0);
    expect(initialCards).toBeLessThan(initialTotal);

    const searchResponsePromise = page.waitForResponse(
      (response) =>
        isMenuDataResponse(response) &&
        new URL(response.url()).searchParams.get('search') === 'teh',
    );
    await search.fill('teh');
    const searchResponse = await searchResponsePromise;
    expect(searchResponse.ok()).toBe(true);
    const searchPayload = (await searchResponse.json()) as MenuDataResponse;

    expect(searchPayload.filters.search).toBe('teh');
    expect(searchPayload.pagination.total).toBeGreaterThan(0);
    expect(searchPayload.pagination.total).toBeLessThan(initialTotal);
    expect(
      searchPayload.menus.every((menu) => menu.name.toLowerCase().includes('teh')),
    ).toBe(true);

    await expect(page.locator('.menu-group__label').first()).toHaveText(
      `${searchPayload.pagination.total} Menu`,
    );
    const cards = page.locator('.menu-card');
    await expect(cards).toHaveCount(searchPayload.pagination.total);
    const names = await cards.locator('.menu-card__name').allInnerTexts();
    expect(names).toHaveLength(searchPayload.pagination.total);
    expect(names.every((name) => name.toLowerCase().includes('teh'))).toBe(true);

    // Clearing the search restores the cached Semua first page locally; no
    // /menu/data request without `search` should fire.
    const clearRequests: string[] = [];
    page.on('request', (request) => {
      if (isMenuDataResponse(request) && !new URL(request.url()).searchParams.has('search')) {
        clearRequests.push(request.url());
      }
    });
    await page.getByRole('button', { name: 'Hapus pencarian' }).click();

    await expect(search).toHaveValue('');
    await expect(page.locator('.menu-group__label').first()).toHaveText(`${initialTotal} Menu`);
    await expect(cards).toHaveCount(initialCards);
    expect(clearRequests).toEqual([]);
  });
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

    const initialTotal = await menuTotal(page);
    expect(initialTotal).toBeGreaterThan(0);

    const cards = page.locator('.menu-card');
    const initialCardNames = await cards.locator('.menu-card__name').allInnerTexts();
    expect(initialCardNames.length).toBeGreaterThan(0);
    expect(initialCardNames.length).toBeLessThan(initialTotal);

    const menuDataRequests: string[] = [];
    page.on('request', (request) => {
      if (isMenuDataResponse(request)) menuDataRequests.push(request.url());
    });

    const kopiChip = page.getByRole('button', { name: 'Kopi', exact: true });
    const semuaChip = page.getByRole('button', { name: 'Semua', exact: true });
    await expect(kopiChip).toHaveAttribute('aria-pressed', 'false');

    // Kopi is complete in the initial 30-menu page, so the fast path filters
    // the in-memory pool locally without issuing a /menu/data request.
    await kopiChip.click();
    await expect(kopiChip).toHaveAttribute('aria-pressed', 'true');
    await expect(semuaChip).toHaveAttribute('aria-pressed', 'false');
    await expect
      .poll(async () => {
        const text = await label.innerText();
        return Number.parseInt(text.replace(/[^\d]/g, ''), 10) || 0;
      })
      .toBeLessThan(initialTotal);
    const kopiTotal = await menuTotal(page);
    expect(kopiTotal).toBeGreaterThan(0);
    expect(kopiTotal).toBeLessThan(initialTotal);
    await expect(cards).toHaveCount(kopiTotal);
    const kopiNames = await cards.locator('.menu-card__name').allInnerTexts();
    expect(kopiNames.every((name) => initialCardNames.includes(name))).toBe(true);
    expect(menuDataRequests).toEqual([]);

    // Returning to Semua reuses the cached initial result as well.
    await semuaChip.click();
    await expect(semuaChip).toHaveAttribute('aria-pressed', 'true');
    await expect(kopiChip).toHaveAttribute('aria-pressed', 'false');
    await expect(label).toHaveText(`${initialTotal} Menu`);
    await expect(cards).toHaveCount(initialCardNames.length);
    expect(menuDataRequests).toEqual([]);

    // Teh is only partially loaded (2 of 6 menus in the initial page), so
    // selecting it still exercises server-side category filtering.
    const tehChip = page.getByRole('button', { name: 'Teh', exact: true });
    const tehResponsePromise = page.waitForResponse(
      (response) =>
        isMenuDataResponse(response) &&
        new URL(response.url()).searchParams.has('category'),
    );
    await tehChip.click();
    const tehResponse = await tehResponsePromise;
    expect(tehResponse.ok()).toBe(true);
    const tehPayload = (await tehResponse.json()) as MenuDataResponse;
    const tehRequestCategory = Number(
      new URL(tehResponse.url()).searchParams.get('category'),
    );

    expect(tehPayload.filters.category).toBe(tehRequestCategory);
    expect(tehPayload.filters.search).toBe('');
    expect(tehPayload.pagination.total).toBeGreaterThan(0);
    expect(tehPayload.pagination.total).toBeLessThan(initialTotal);
    await expect(tehChip).toHaveAttribute('aria-pressed', 'true');
    await expect(kopiChip).toHaveAttribute('aria-pressed', 'false');
    await expect(label).toHaveText(`${tehPayload.pagination.total} Menu`);
    await expect(cards).toHaveCount(
      Math.min(tehPayload.pagination.total, tehPayload.pagination.per_page),
    );
    expect(menuDataRequests).toHaveLength(1);
    expect(menuDataRequests[0]).toContain(`category=${tehRequestCategory}`);
  });

  test('loads page 2 from the server when Muat lebih banyak is clicked', async ({ page }) => {
    await seedMenuCustomer(page);
    await page.setViewportSize({ width: 1024, height: 900 });
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

    const cards = page.locator('.menu-card');
    await expect(cards.first()).toBeVisible();
    await expect(cards).toHaveCount(30);

    const total = await menuTotal(page);
    expect(total).toBeGreaterThan(30);
    await expect(page.locator('.menu-page__more-count')).toHaveText(
      `Menampilkan 30 dari ${total} menu`,
    );

    const loadMoreButton = page.getByRole('button', { name: 'Muat lebih banyak' });
    await expect(loadMoreButton).toBeEnabled();

    const pageTwoResponsePromise = page.waitForResponse(
      (response) =>
        isMenuDataResponse(response) &&
        new URL(response.url()).searchParams.get('page') === '2',
    );
    await loadMoreButton.click();
    const pageTwoResponse = await pageTwoResponsePromise;
    expect(pageTwoResponse.ok()).toBe(true);
    const pageTwoPayload = (await pageTwoResponse.json()) as MenuDataResponse;

    expect(pageTwoPayload.pagination.page).toBe(2);
    expect(pageTwoPayload.pagination.total).toBe(total);
    expect(pageTwoPayload.pagination.has_more).toBe(false);
    expect(pageTwoPayload.menus).toHaveLength(total - 30);

    await expect(cards).toHaveCount(total);
    await expect(page.locator('.menu-page__more-count')).toHaveText(
      `Semua ${total} menu ditampilkan`,
    );
    await expect(page.getByRole('button', { name: 'Muat lebih banyak' })).toHaveCount(0);

    // Once all menus are pooled the catalog is complete, so category switches
    // filter locally without another server request.
    const localRequests: string[] = [];
    page.on('request', (request) => {
      if (isMenuDataResponse(request)) localRequests.push(request.url());
    });
    const kopiChip = page.getByRole('button', { name: 'Kopi', exact: true });
    await kopiChip.click();
    await expect(kopiChip).toHaveAttribute('aria-pressed', 'true');
    await expect
      .poll(async () => {
        const text = await page.locator('.menu-group__label').first().innerText();
        return Number.parseInt(text.replace(/[^\d]/g, ''), 10) || 0;
      })
      .toBeLessThan(total);
    const kopiTotal = await menuTotal(page);
    expect(kopiTotal).toBeGreaterThan(0);
    expect(kopiTotal).toBeLessThan(total);
    await expect(cards).toHaveCount(kopiTotal);
    expect(localRequests).toEqual([]);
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
