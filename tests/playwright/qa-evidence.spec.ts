import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const EVIDENCE_DIR = path.resolve(process.cwd(), '.omo/evidence/qa');
const AXE_SCRIPT = path.resolve(process.cwd(), 'node_modules/axe-core/axe.min.js');
const VIEWPORTS = [360, 768, 1024] as const;

interface PageIssues {
  consoleErrors: string[];
  pageErrors: string[];
  overflowPx: number;
}

function collectIssues(page: Page): PageIssues {
  const issues: PageIssues = { consoleErrors: [], pageErrors: [], overflowPx: 0 };

  page.on('console', (message) => {
    if (message.type() === 'error') {
      issues.consoleErrors.push(message.text());
    }
  });
  page.on('pageerror', (error) => {
    issues.pageErrors.push(error.message);
  });

  return issues;
}

async function measureOverflow(page: Page): Promise<number> {
  return page.evaluate(() => {
    const root = document.documentElement;
    return Math.max(root.scrollWidth, document.body?.scrollWidth ?? 0) - window.innerWidth;
  });
}

async function seedCustomer(page: Page): Promise<void> {
  await page.addInitScript(() => {
    try {
      sessionStorage.setItem(
        'minepos_customer',
        JSON.stringify({ name: 'QA Evidence', phone: '081200000000', hasDiscountAccess: false }),
      );
    } catch {
      /* about:blank tidak punya sessionStorage; dijalankan ulang di origin aplikasi */
    }
  });
}

async function loginCashier(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });
  await page.locator('#email').fill(email);
  await page.locator('#password').fill(password);
  await page.getByRole('button', { name: /masuk/i }).click();
  await page.waitForURL(/\/kasir\/(pesanan-baru|dasbor)/, { timeout: 20_000 });
}

async function capture(
  page: Page,
  name: string,
  width: number,
  issues: PageIssues,
): Promise<void> {
  await page.setViewportSize({ width, height: 900 });
  await page.waitForLoadState('networkidle').catch(() => undefined);
  await page.waitForTimeout(750);

  issues.overflowPx = await measureOverflow(page);
  fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
  await page.screenshot({
    path: path.join(EVIDENCE_DIR, `${name}-${width}.png`),
    fullPage: true,
  });

  expect(
    issues.overflowPx,
    `${name} @${width}px has horizontal overflow (${issues.overflowPx}px)`,
  ).toBeLessThanOrEqual(1);
  expect(issues.pageErrors, `${name} @${width}px threw runtime errors`).toEqual([]);
}

async function runAxe(page: Page, name: string, width: number): Promise<string[]> {
  if (!fs.existsSync(AXE_SCRIPT)) return [];
  await page.addScriptTag({ path: AXE_SCRIPT });
  const results = await page.evaluate(async () =>
    // eslint-disable-next-line no-undef
    (window as unknown as { axe: { run: (o: object) => Promise<any> } }).axe.run(document, {
      runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] },
    }),
  );

  fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
  fs.writeFileSync(
    path.join(EVIDENCE_DIR, `axe-${name}-${width}.json`),
    JSON.stringify(results, null, 2),
  );

  return (results.violations ?? []).map(
    (violation: { id: string; impact: string | null; nodes: unknown[] }) =>
      `${violation.id} (${violation.impact ?? 'n/a'}) x${violation.nodes.length}`,
  );
}

test.describe('customer evidence', () => {
  for (const width of VIEWPORTS) {
    test(`customer menu @${width}`, async ({ page }) => {
      await seedCustomer(page);
      const issues = collectIssues(page);
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pelanggan/menu', { waitUntil: 'domcontentloaded' });
      await expect(page.getByPlaceholder('Cari menu favoritmu...')).toBeVisible();
      await capture(page, 'customer-menu', width, issues);

      const violations = await runAxe(page, 'customer-menu', width);
      test.info().annotations.push({ type: 'axe', description: violations.join('; ') || 'none' });
      expect(issues.consoleErrors, `customer menu @${width}`).toEqual([]);
    });

    test(`customer cart @${width}`, async ({ page }) => {
      await seedCustomer(page);
      const issues = collectIssues(page);
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pelanggan/menu', { waitUntil: 'domcontentloaded' });
      await expect(page.getByPlaceholder('Cari menu favoritmu...')).toBeVisible();
      await page.goto('/pelanggan/keranjang', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('heading', { name: 'Keranjang' })).toBeVisible();
      await capture(page, 'customer-cart', width, issues);

      const violations = await runAxe(page, 'customer-cart', width);
      test.info().annotations.push({ type: 'axe', description: violations.join('; ') || 'none' });
      expect(issues.consoleErrors, `customer cart @${width}`).toEqual([]);
    });
  }
});

test.describe('cashier evidence', () => {
  for (const width of VIEWPORTS) {
    test(`cashier login @${width}`, async ({ page }) => {
      const issues = collectIssues(page);
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });
      await expect(page.locator('#email')).toBeVisible();
      await capture(page, 'cashier-login', width, issues);
      expect(issues.consoleErrors, `cashier login @${width}`).toEqual([]);
    });

    test(`cashier dashboard @${width}`, async ({ page }) => {
      const issues = collectIssues(page);
      await page.setViewportSize({ width, height: 900 });
      await loginCashier(page, 'kasir@minepos.com', 'password');
      await page.goto('/kasir/dasbor', { waitUntil: 'domcontentloaded' });
      await expect(page).toHaveURL(/\/kasir\/dasbor/);
      await capture(page, 'cashier-dashboard', width, issues);
      expect(issues.consoleErrors, `cashier dashboard @${width}`).toEqual([]);
    });
  }
});

test.describe('admin evidence', () => {
  for (const width of VIEWPORTS) {
    test(`admin login @${width}`, async ({ page }) => {
      const issues = collectIssues(page);
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
      await expect(page.locator('input[type="email"]')).toBeVisible();
      await capture(page, 'admin-login', width, issues);
      expect(issues.consoleErrors, `admin login @${width}`).toEqual([]);
    });
  }
});
