import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { E2E_DB_FILE } from './support/e2e-env';

const EVIDENCE_DIR = path.resolve(process.cwd(), '.omo/evidence/customer-menu');
const WIDTHS = [360, 768, 1024, 1366] as const;

interface SeededTable {
  shortCode: string;
  tableNumber: string;
}

let cachedTable: SeededTable | null = null;
let cachedOrderPublicId: string | null = null;

function seededTable(): SeededTable {
  if (cachedTable) return cachedTable;

  if (!fs.existsSync(E2E_DB_FILE)) {
    throw new Error(`E2E SQLite database not found at ${E2E_DB_FILE}`);
  }

  const database = new DatabaseSync(E2E_DB_FILE, { readOnly: true });

  try {
    const row = database
      .prepare('select short_code, table_number from cafe_tables order by id limit 1')
      .get() as { short_code?: string; table_number?: string | number } | undefined;

    if (!row?.short_code || row.table_number === undefined || row.table_number === null) {
      throw new Error(`No seeded cafe table in ${E2E_DB_FILE}`);
    }

    cachedTable = {
      shortCode: row.short_code,
      tableNumber: String(row.table_number),
    };

    return cachedTable;
  } finally {
    database.close();
  }
}

function seededOrderPublicId(): string {
  if (cachedOrderPublicId) return cachedOrderPublicId;

  if (!fs.existsSync(E2E_DB_FILE)) {
    throw new Error(`E2E SQLite database not found at ${E2E_DB_FILE}`);
  }

  const database = new DatabaseSync(E2E_DB_FILE, { readOnly: true });

  try {
    const row = database
      .prepare('select public_id from orders where public_id is not null order by id limit 1')
      .get() as { public_id?: string } | undefined;

    if (!row?.public_id) {
      throw new Error(`No seeded order with a public_id in ${E2E_DB_FILE}`);
    }

    cachedOrderPublicId = row.public_id;

    return cachedOrderPublicId;
  } finally {
    database.close();
  }
}

async function seedDiscountedCartCustomer(page: Page): Promise<void> {
  await page.addInitScript(() => {
    sessionStorage.setItem(
      'minepos_customer',
      JSON.stringify({ name: 'QA Cart', phone: '081200000000', hasDiscountAccess: true }),
    );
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
            discountedPrice: 10000,
            quantity: 2,
            image: null,
            availableServings: null,
            isAvailable: true,
          },
        ],
      }),
    );
  });
}

async function seedMenuCustomer(page: Page): Promise<void> {
  await page.addInitScript(() => {
    sessionStorage.setItem(
      'minepos_customer',
      JSON.stringify({ name: 'QA Menu', phone: '081234567890', hasDiscountAccess: false }),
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

test.describe('customer compact mobile cart', () => {
  test('renders single-row card with effective price before struck original', async ({ page }) => {
    await seedDiscountedCartCustomer(page);
    await page.setViewportSize({ width: 360, height: 900 });
    await page.goto('/pelanggan/keranjang', { waitUntil: 'networkidle' });

    const item = page.locator('.cart-item').first();
    await expect(item).toBeVisible();
    await expect(item.locator('.cart-item__subtotal')).toBeVisible();
    await expect(item.locator('.cart-item__original')).toBeVisible();

    const metrics = await item.evaluate((element) => {
      const thumb = element.querySelector('.cart-item__thumb') as HTMLElement;
      const info = element.querySelector('.cart-item__info') as HTMLElement;
      const actions = element.querySelector('.cart-item__actions') as HTMLElement;
      const qty = element.querySelector('.cart-qty') as HTMLElement;
      const name = element.querySelector('.cart-item__name') as HTMLElement;
      const pricing = element.querySelector('.cart-item__pricing') as HTMLElement;
      const itemRect = element.getBoundingClientRect();
      const thumbRect = thumb.getBoundingClientRect();
      const infoRect = info.getBoundingClientRect();
      const qtyRect = qty.getBoundingClientRect();
      const nameRect = name.getBoundingClientRect();
      const pricingRect = pricing.getBoundingClientRect();

      return {
        display: getComputedStyle(element).display,
        gridTemplateColumns: getComputedStyle(element).gridTemplateColumns,
        actionsDisplay: getComputedStyle(actions).display,
        height: itemRect.height,
        itemTop: itemRect.top,
        itemBottom: itemRect.bottom,
        thumbWidth: thumbRect.width,
        thumbHeight: thumbRect.height,
        thumbCenterY: thumbRect.top + thumbRect.height / 2,
        infoWidth: infoRect.width,
        qtyCenterY: qtyRect.top + qtyRect.height / 2,
        qtyTop: qtyRect.top,
        qtyBottom: qtyRect.bottom,
        nameMarginBottom: getComputedStyle(name).marginBottom,
        nameToPricingGap: pricingRect.top - nameRect.bottom,
      };
    });

    expect(metrics.display).toBe('grid');
    expect(metrics.gridTemplateColumns.split(' ')).toHaveLength(3);
    expect(metrics.actionsDisplay).toBe('contents');
    expect(Math.abs(metrics.thumbWidth - 42)).toBeLessThanOrEqual(1);
    expect(Math.abs(metrics.thumbHeight - 42)).toBeLessThanOrEqual(1);
    expect(metrics.infoWidth).toBeGreaterThan(50);
    expect(metrics.qtyTop).toBeGreaterThanOrEqual(metrics.itemTop);
    expect(metrics.qtyBottom).toBeLessThanOrEqual(metrics.itemBottom);
    expect(Math.abs(metrics.qtyCenterY - metrics.thumbCenterY)).toBeLessThanOrEqual(1);
    expect(metrics.height).toBeGreaterThanOrEqual(50);
    // qty>1 with a discount wraps the three pricing parts inside the 117px
    // info column; the card stays compact (no hint row, no two-row layout).
    expect(metrics.height).toBeLessThanOrEqual(100);
    // Mobile card keeps a real 4px gap between the name and pricing block
    // (base .cart-item__name margin is not overridden to 0 at <480px).
    expect(metrics.nameMarginBottom).toBe('4px');
    expect(metrics.nameToPricingGap).toBeGreaterThanOrEqual(3.5);
    expect(metrics.nameToPricingGap).toBeLessThanOrEqual(4.5);
    await expect(item.locator('.cart-item__hint')).toHaveCount(0);

    const pricing = await item.locator('.cart-item__pricing').evaluate((element) => {
      const children = Array.from(element.children) as HTMLElement[];

      return children.map((child) => {
        const rect = child.getBoundingClientRect();

        return {
          className: child.className,
          text: (child.textContent ?? '').trim(),
          top: rect.top,
          left: rect.left,
          right: rect.right,
          decoration: getComputedStyle(child).textDecorationLine,
        };
      });
    });

    expect(pricing).toHaveLength(3);
    expect(pricing[0].className).toContain('cart-item__subtotal');
    expect(pricing[pricing.length - 1].className).toContain('cart-item__original');

    const subtotal = pricing.find((entry) => entry.className.includes('cart-item__subtotal'));
    const original = pricing.find((entry) => entry.className.includes('cart-item__original'));
    expect(subtotal).toBeDefined();
    expect(original).toBeDefined();
    // Reading order (left-to-right within a flex line, then top-to-bottom):
    // the effective subtotal comes before the struck original price.
    const subtotalPrecedesOriginal =
      subtotal!.top < original!.top - 0.5 ||
      (Math.abs(subtotal!.top - original!.top) <= 1 && subtotal!.left < original!.left);
    expect(subtotalPrecedesOriginal).toBe(true);
    expect(original!.decoration).toContain('line-through');
    expect(subtotal!.text).toMatch(/20\.000/);
    expect(original!.text).toMatch(/12\.000/);

    for (const width of [320, 360, 390] as const) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => documentOverflow(page)).toBeLessThanOrEqual(1);
    }
  });
});

test.describe('customer menu card stability', () => {
  test('adding a menu keeps card and action height stable on touch pointer', async ({ browser }) => {
    const context = await browser.newContext({
      viewport: { width: 360, height: 800 },
      hasTouch: true,
      isMobile: true,
    });
    const page = await context.newPage();

    try {
      await seedMenuCustomer(page);
      await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });

      expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches)).toBe(true);

      const addButton = page.getByRole('button', { name: '+ Tambah', exact: true }).first();
      await expect(addButton).toBeVisible();
      const cardIndex = await addButton.evaluate((button) => {
        const card = button.closest('.menu-card');

        return card ? Array.from(document.querySelectorAll('.menu-card')).indexOf(card) : -1;
      });
      expect(cardIndex).toBeGreaterThanOrEqual(0);
      const card = page.locator('.menu-card').nth(cardIndex);
      await expect(card).toBeVisible();

      const measureCards = () =>
        page.evaluate(() =>
          Array.from(document.querySelectorAll('.menu-card'))
            .slice(0, 8)
            .map((element) => {
              const rect = element.getBoundingClientRect();
              const actions = element.querySelector('.menu-card__actions');
              const actionRect = actions ? actions.getBoundingClientRect() : null;

              return {
                top: rect.top,
                height: rect.height,
                actionsTop: actionRect?.top ?? null,
                actionsHeight: actionRect?.height ?? null,
              };
            }),
        );

      const before = await measureCards();
      expect(before.length).toBeGreaterThan(0);

      await addButton.click();
      await expect(card.locator('.menu-card__stepper')).toBeVisible();

      const after = await measureCards();
      expect(after).toHaveLength(before.length);

      for (let index = 0; index < before.length; index += 1) {
        expect(Math.abs(after[index].top - before[index].top)).toBeLessThanOrEqual(1);
        expect(Math.abs(after[index].height - before[index].height)).toBeLessThanOrEqual(1);
        expect(before[index].actionsTop).not.toBeNull();
        expect(after[index].actionsTop).not.toBeNull();
        expect(Math.abs((after[index].actionsTop ?? 0) - (before[index].actionsTop ?? 0))).toBeLessThanOrEqual(1);
        expect(
          Math.abs((after[index].actionsHeight ?? 0) - (before[index].actionsHeight ?? 0)),
        ).toBeLessThanOrEqual(1);
      }

      expect(await documentOverflow(page)).toBeLessThanOrEqual(1);
    } finally {
      await context.close();
    }
  });
});

test.describe('customer table binding', () => {
  test('menu falls back to session-bound table when meja query is absent', async ({ page }) => {
    const table = seededTable();

    await page.addInitScript(({ tableCode }) => {
      sessionStorage.setItem(
        'minepos_customer',
        JSON.stringify({ name: 'QA Table', phone: '081234567890', hasDiscountAccess: false, tableCode }),
      );
    }, { tableCode: table.shortCode });

    await page.setViewportSize({ width: 1024, height: 900 });
    await page.goto(`/pelanggan/menu?meja=${table.shortCode}`, { waitUntil: 'networkidle' });
    await expect(page.locator('.menu-hero__table')).toHaveText(`• Meja ${table.tableNumber}`);

    const menuLink = page
      .getByRole('navigation', { name: 'Navigasi pelanggan' })
      .getByRole('link', { name: 'Menu' });
    await expect(menuLink).toBeVisible();
    await expect(menuLink).toHaveAttribute('href', /\/pelanggan\/menu$/);

    // Navigate without the meja query; the server resolves the table from the
    // session bound by the first visit.
    await page.goto('/pelanggan/menu', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/pelanggan\/menu$/);
    await expect(page.locator('.menu-hero__table')).toHaveText(`• Meja ${table.tableNumber}`);
    await expect(page.getByText(/Meja\s*-/)).toHaveCount(0);
  });
});

test.describe('customer page header alignment', () => {
  for (const width of [360, 768, 1024] as const) {
    test(`history and about headers align @${width}`, async ({ page }) => {
      await seedMenuCustomer(page);
      await page.setViewportSize({ width, height: 900 });

      const measure = async (urlPath: string) => {
        await page.goto(urlPath, { waitUntil: 'networkidle' });
        const title = page.getByRole('heading', { level: 1 });
        const subtitle = page.locator('.page-header__subtitle');
        await expect(title).toBeVisible();
        await expect(subtitle).toBeVisible();

        return page.evaluate(() => {
          const rectOf = (element: Element) => {
            const rect = element.getBoundingClientRect();

            return {
              top: rect.top,
              left: rect.left,
              right: rect.right,
              centerX: rect.left + rect.width / 2,
            };
          };

          return {
            title: rectOf(document.querySelector('h1') as HTMLElement),
            subtitle: rectOf(document.querySelector('.page-header__subtitle') as HTMLElement),
            header: rectOf(document.querySelector('.page-header') as HTMLElement),
          };
        });
      };

      const history = await measure('/pelanggan/riwayat');
      const about = await measure('/pelanggan/tentang');

      expect(Math.abs(history.title.top - about.title.top)).toBeLessThanOrEqual(1);
      expect(Math.abs(history.subtitle.top - about.subtitle.top)).toBeLessThanOrEqual(1);
      expect(Math.abs(history.title.centerX - about.title.centerX)).toBeLessThanOrEqual(1);
      expect(Math.abs(history.subtitle.centerX - about.subtitle.centerX)).toBeLessThanOrEqual(1);
      expect(Math.abs(history.header.left - about.header.left)).toBeLessThanOrEqual(1);
      expect(Math.abs(history.header.right - about.header.right)).toBeLessThanOrEqual(1);
    });
  }
});

test.describe('public order receipt page', () => {
  test('public page is read-only, omits footer/WhatsApp notice, and keeps order number sizing uniform', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 1024, height: 900 });
    await page.goto(`/pesanan/${seededOrderPublicId()}`, { waitUntil: 'networkidle' });

    await expect(page.locator('.receipt')).toBeVisible();
    await expect(page.getByText('No. Pesanan', { exact: true })).toBeVisible();
    await expect(page.locator('.receipt__code')).toHaveCount(0);
    await expect(page.getByText('Terima kasih telah berbelanja')).toHaveCount(0);
    await expect(page.locator('.receipt-page__note')).toHaveText(
      'Struk digital ini dapat dibuka kapan saja melalui tautan yang sama.',
    );
    await expect(page.getByText(/Nomor WhatsApp cafe belum diatur/)).toHaveCount(0);
    await expect(page.getByRole('link', { name: /Bagikan Struk via WhatsApp/ })).toHaveCount(0);

    // Public/shared link is read-only: no customer nav/layout, no receipt
    // top/back chrome or bottom actions, and no polling hint.
    await expect(page.locator('.receipt-page__top')).toHaveCount(0);
    await expect(page.locator('.receipt-page__back')).toHaveCount(0);
    await expect(page.locator('.receipt-page__actions')).toHaveCount(0);
    await expect(page.getByRole('navigation', { name: 'Navigasi pelanggan' })).toHaveCount(0);
    await expect(page.getByText('Halaman ini otomatis update setiap 15 detik')).toHaveCount(0);
    await expect(
      page.getByRole('button', {
        name: /Pesan Lagi|Upload Ulang Bukti|Kembali ke Riwayat|Lihat Riwayat/,
      }),
    ).toHaveCount(0);

    const receiptRows = await page.evaluate(() => {
      const rows = Array.from(document.querySelectorAll('.receipt__section .receipt-row'));
      const collect = (label: string) => {
        const row = rows.find(
          (candidate) => candidate.querySelector('.receipt-row__label')?.textContent?.trim() === label,
        );

        if (!row) return null;

        const rowStyle = getComputedStyle(row);
        const value = row.querySelector('.receipt-row__value') as HTMLElement;
        const valueStyle = getComputedStyle(value);

        return {
          fontSize: parseFloat(valueStyle.fontSize),
          fontWeight: valueStyle.fontWeight,
          paddingTop: parseFloat(rowStyle.paddingTop),
          paddingBottom: parseFloat(rowStyle.paddingBottom),
        };
      };

      return {
        noPesanan: collect('No. Pesanan'),
        waktu: collect('Waktu'),
        status: collect('Status'),
      };
    });

    expect(receiptRows.noPesanan).not.toBeNull();
    expect(receiptRows.waktu).not.toBeNull();
    expect(receiptRows.status).not.toBeNull();
    expect(receiptRows.noPesanan!.fontSize).toBe(receiptRows.waktu!.fontSize);
    expect(receiptRows.noPesanan!.fontSize).toBe(receiptRows.status!.fontSize);
    expect(receiptRows.noPesanan!.fontWeight).toBe(receiptRows.waktu!.fontWeight);
    expect(receiptRows.noPesanan!.paddingTop).toBe(5);
    expect(receiptRows.noPesanan!.paddingBottom).toBe(5);
  });
});
