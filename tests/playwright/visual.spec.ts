import { createHash } from 'node:crypto';
import fs from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { AxeBuilder } from '@axe-core/playwright';
import { test, expect, type Page } from '@playwright/test';
import { E2E_CASHIER_EMAIL, E2E_CASHIER_PASSWORD, E2E_DB_FILE } from './support/e2e-env';

/**
 * P8-12 visual regression + accessibility matrix.
 *
 * Eight representative surfaces x four viewport widths. Chromium-only:
 * PNG baselines are renderer/font dependent, so Firefox and WebKit runs are
 * explicitly skipped instead of being reported as passing. The axe scan is
 * also Chromium-only here; no cross-browser axe result is claimed.
 */
const WIDTHS = [360, 768, 1024, 1440] as const;
const VIEWPORT_HEIGHT = 900;
const FIXED_TIME = new Date('2026-09-05T10:30:00+07:00');

interface VisualScenario {
    name: string;
    /** Deterministic path; called after the E2E web server has seeded the DB. */
    path: () => string;
    needsCashierAuth?: boolean;
    customer?: 'session' | 'cart';
    ready: (page: Page, width: number) => Promise<void>;
}

let cachedReceiptToken: string | null = null;
let cachedTableCode: string | null = null;

function firstTableCode(): string {
    if (cachedTableCode) return cachedTableCode;

    if (!fs.existsSync(E2E_DB_FILE)) {
        throw new Error(
            `E2E SQLite database not found at ${E2E_DB_FILE}. ` +
                'Run with PLAYWRIGHT_WEB_SERVER=1 so the config seeds database/playwright.sqlite.',
        );
    }

    const database = new DatabaseSync(E2E_DB_FILE, { readOnly: true });

    try {
        const row = database
            .prepare('select short_code from cafe_tables order by id limit 1')
            .get() as { short_code?: string } | undefined;

        if (!row?.short_code) {
            throw new Error(`No seeded cafe table in ${E2E_DB_FILE}`);
        }

        cachedTableCode = row.short_code;

        return cachedTableCode;
    } finally {
        database.close();
    }
}

function firstReceiptToken(): string {
    if (cachedReceiptToken) return cachedReceiptToken;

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

        cachedReceiptToken = row.receipt_token;

        return cachedReceiptToken;
    } finally {
        database.close();
    }
}

/** Stable identity/cart fixtures from DemoCafeSeeder (Meja 1, Espresso id 1). */
async function seedCustomer(page: Page, withCart: boolean): Promise<void> {
    const tableCode = firstTableCode();

    await page.addInitScript(
        ({ withCart, tableCode }) => {
            try {
                sessionStorage.setItem(
                    'minepos_customer',
                    JSON.stringify({
                        name: 'QA Visual',
                        phone: '',
                        hasDiscountAccess: false,
                        tableCode,
                        tableNumber: '1',
                    }),
                );

                if (withCart) {
                    sessionStorage.setItem(
                        'minepos_customer_cart',
                        JSON.stringify({
                            version: 1,
                            tableCode,
                            items: [
                                {
                                    menuId: 1,
                                    name: 'Espresso',
                                    price: 12000,
                                    discountedPrice: null,
                                    quantity: 2,
                                    image: null,
                                    availableServings: null,
                                    isAvailable: true,
                                },
                            ],
                        }),
                    );
                }
            } catch {
                /* sessionStorage is unavailable before the app origin exists. */
            }
        },
        { withCart, tableCode },
    );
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

const SCENARIOS: VisualScenario[] = [
    {
        name: 'kasir-login',
        path: () => '/kasir/login',
        ready: async (page) => {
            await expect(page.locator('#email')).toBeVisible();
            await expect(page.locator('#password')).toBeVisible();
            await expect(page.getByRole('button', { name: /masuk/i })).toBeVisible();
        },
    },
    {
        name: 'kasir-dashboard',
        path: () => '/kasir/dashboard',
        needsCashierAuth: true,
        ready: async (page) => {
            await expect(page.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeVisible();
            await expect(page.locator('.cashier-clock')).toBeVisible();
        },
    },
    {
        name: 'kasir-create-order',
        path: () => '/kasir/pesanan-baru',
        needsCashierAuth: true,
        ready: async (page) => {
            await expect(page.getByPlaceholder('Cari menu...')).toBeVisible();
            await expect(page.locator('.pos__menu-panel')).toBeVisible();
        },
    },
    {
        name: 'customer-identity',
        path: () => `/pelanggan?meja=${firstTableCode()}`,
        ready: async (page) => {
            await expect(page.getByRole('heading', { name: 'Meja 1' })).toBeVisible();
            await expect(page.locator('input[placeholder="Masukkan nama lengkap"]')).toBeVisible();
        },
    },
    {
        name: 'customer-menu',
        path: () => `/pelanggan/menu?meja=${firstTableCode()}`,
        customer: 'session',
        ready: async (page) => {
            await expect(page.getByPlaceholder('Cari menu favoritmu...')).toBeVisible();
            await expect(page.locator('.menu-card').first()).toBeVisible();
        },
    },
    {
        name: 'customer-cart',
        path: () => '/pelanggan/keranjang',
        customer: 'cart',
        ready: async (page, width) => {
            if (width < 768) {
                await expect(page.locator('.cart-page')).toBeVisible();
                await expect(page.locator('.cart-item').first()).toBeVisible();
                return;
            }

            // The dedicated cart route is intentionally mobile-only; at
            // >=768px it replaces itself with the menu, whose aside is the
            // full cart surface. Snapshot that real desktop behaviour.
            await expect(page).toHaveURL(/\/pelanggan\/menu/);
            await expect(page.locator('.menu-page')).toBeVisible();
            await expect(page.locator('.cart-aside .cart-item').first()).toBeVisible();
        },
    },
    {
        name: 'public-receipt',
        path: () => `/struk-pesanan/${firstReceiptToken()}`,
        ready: async (page) => {
            await expect(page.locator('.receipt')).toBeVisible();
            await expect(page.getByText('No. Pesanan', { exact: true })).toBeVisible();
        },
    },
    {
        name: 'admin-login',
        path: () => '/admin/login',
        ready: async (page) => {
            await expect(page.locator('input[type="email"]')).toBeVisible();
            await expect(page.locator('input[type="password"]')).toBeVisible();
            await expect(page.locator('button[type="submit"]')).toBeVisible();
        },
    },
];

function sha256(buffer: Buffer): string {
    return createHash('sha256').update(buffer).digest('hex');
}

type AxeResults = Awaited<ReturnType<AxeBuilder['analyze']>>;
type AxeViolation = AxeResults['violations'][number];
type AxeNodeResult = AxeViolation['nodes'][number];

interface AxeFinding {
    id: string;
    impact: string;
    help: string;
    /** Human-readable CSS selector(s) for every affected element. */
    selectors: string[];
    /** First affected element's outerHTML (truncated) for diagnosis. */
    html: string;
}

function formatAxeTarget(target: AxeNodeResult['target']): string {
    return target.map((selector) => (Array.isArray(selector) ? `[${selector.join(' >>> ')}]` : selector)).join(' ');
}

function summarizeAxeViolations(violations: AxeViolation[]): AxeFinding[] {
    return violations.map((violation) => ({
        id: violation.id,
        impact: violation.impact ?? 'unknown',
        help: violation.help,
        selectors: violation.nodes.map((node) => formatAxeTarget(node.target)),
        html: violation.nodes[0]?.html.slice(0, 300) ?? '',
    }));
}

function formatAxeFindings(findings: AxeFinding[], label: string): string {
    return findings
        .map(
            (finding) =>
                `${label} [${finding.impact}] ${finding.id}: ${finding.help}\n` +
                finding.selectors.map((selector) => `  selector: ${selector}`).join('\n') +
                `\n  html: ${finding.html}`,
        )
        .join('\n');
}

/**
 * Runs the full axe-core rule set (including WCAG 2.x A/AA and best-practice
 * rules) against the settled page. The P8-12 acceptance gate is zero
 * critical/serious violations; moderate/minor findings are reported as
 * annotations for follow-up rather than silenced.
 */
async function axeScan(page: Page): Promise<AxeResults> {
    return new AxeBuilder({ page }).analyze();
}

async function settlePage(page: Page): Promise<void> {
    await page.evaluate(() => document.fonts.ready.then(() => undefined));

    // Decode images that are inside the captured viewport so lazy cards do
    // not race the screenshot.
    await page.evaluate(async () => {
        const images = Array.from(document.images).filter((image) => {
            const rect = image.getBoundingClientRect();

            return rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.top < window.innerHeight;
        });

        await Promise.all(
            images.map(
                (image) =>
                    new Promise<void>((resolve) => {
                        if (image.complete) {
                            resolve();
                            return;
                        }

                        image.addEventListener('load', () => resolve(), { once: true });
                        image.addEventListener('error', () => resolve(), { once: true });
                    }),
            ),
        );
    });

    await page.evaluate(
        () =>
            new Promise<void>((resolve) => {
                requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
            }),
    );
}

/**
 * Cheap supplementary static accessibility checks (title, lang, duplicate
 * ids, alt text, accessible names). The axe-core scan below is the P8-12
 * acceptance gate; this function only catches regressions in those basics
 * without depending on the axe payload.
 */
async function staticAccessibilityViolations(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const violations: string[] = [];
        const description = (element: Element): string => {
            const id = element.id ? `#${element.id}` : '';
            const cls = typeof element.className === 'string' && element.className.trim() !== ''
                ? `.${element.className.trim().split(/\s+/).slice(0, 2).join('.')}`
                : '';

            return `${element.tagName.toLowerCase()}${id}${cls}`;
        };
        const isVisible = (element: Element): boolean => {
            const rect = element.getBoundingClientRect();
            const style = window.getComputedStyle(element);

            return (
                rect.width > 0 &&
                rect.height > 0 &&
                style.visibility !== 'hidden' &&
                style.display !== 'none'
            );
        };
        const accessibleName = (element: Element): string => {
            const ariaLabel = element.getAttribute('aria-label')?.trim();

            if (ariaLabel) return ariaLabel;

            const labelledBy = element.getAttribute('aria-labelledby');

            if (labelledBy) {
                const text = labelledBy
                    .split(/\s+/)
                    .map((id) => document.getElementById(id)?.textContent ?? '')
                    .join(' ')
                    .trim();

                if (text) return text;
            }

            if (
                element instanceof HTMLInputElement ||
                element instanceof HTMLSelectElement ||
                element instanceof HTMLTextAreaElement
            ) {
                const labels = Array.from(element.labels ?? [])
                    .map((label) => label.textContent ?? '')
                    .join(' ')
                    .trim();

                if (labels) return labels;
            }

            const title = element.getAttribute('title')?.trim();

            if (title) return title;

            const imageAlt = Array.from(element.querySelectorAll('img[alt]'))
                .map((image) => image.getAttribute('alt') ?? '')
                .join(' ')
                .trim();

            if (imageAlt) return imageAlt;

            return (element.textContent ?? '').trim();
        };

        if (!document.title.trim()) violations.push('document has no <title>');

        const lang = document.documentElement.getAttribute('lang')?.trim();

        if (!lang) violations.push('html element has no lang attribute');

        const ids = new Map<string, number>();

        for (const element of Array.from(document.querySelectorAll('[id]'))) {
            ids.set(element.id, (ids.get(element.id) ?? 0) + 1);
        }

        for (const [id, count] of ids) {
            if (count > 1) violations.push(`duplicate id "${id}" (${count} elements)`);
        }

        for (const image of Array.from(document.querySelectorAll('img'))) {
            if (!isVisible(image)) continue;

            const alt = image.getAttribute('alt');
            const hidden = image.getAttribute('aria-hidden') === 'true' || image.getAttribute('role') === 'presentation';

            if (!hidden && (alt === null || alt.trim() === '')) {
                violations.push(`visible image without alt: ${description(image)}`);
            }
        }

        for (const control of Array.from(
            document.querySelectorAll('input:not([type="hidden"]), select, textarea'),
        )) {
            if (!isVisible(control)) continue;
            if (control.getAttribute('disabled') !== null) continue;

            if (!accessibleName(control)) {
                violations.push(`form control without accessible name: ${description(control)}`);
            }
        }

        for (const button of Array.from(document.querySelectorAll('button'))) {
            if (!isVisible(button)) continue;

            if (!accessibleName(button)) {
                violations.push(`button without accessible name: ${description(button)}`);
            }
        }

        for (const link of Array.from(document.querySelectorAll('a[href]'))) {
            if (!isVisible(link)) continue;

            if (!accessibleName(link)) {
                violations.push(`link without accessible name: ${description(link)}`);
            }
        }

        return violations;
    });
}

test.describe('P8-12 visual regression', () => {
    test.use({
        colorScheme: 'light',
        reducedMotion: 'reduce',
        timezoneId: 'Asia/Jakarta',
    });

    test.beforeEach(async ({ browserName }) => {
        test.skip(browserName !== 'chromium', 'P8-12 visual baselines are Chromium-only; cross-browser is not claimed.');
    });

    for (const scenario of SCENARIOS) {
        for (const width of WIDTHS) {
            test(`${scenario.name} @${width}px`, async ({ page }, testInfo) => {
                await page.setViewportSize({ width, height: VIEWPORT_HEIGHT });

                // Freeze the browser clock so LiveClock / "Diperbarui" labels
                // are reproducible; timers keep running normally.
                await page.clock.setFixedTime(FIXED_TIME);

                const consoleErrors: string[] = [];

                page.on('console', (message) => {
                    if (message.type() === 'error') consoleErrors.push(message.text());
                });
                page.on('pageerror', (error) => consoleErrors.push(error.message));

                if (scenario.customer) await seedCustomer(page, scenario.customer === 'cart');
                if (scenario.needsCashierAuth) await loginCashier(page);

                const response = await page.goto(scenario.path(), { waitUntil: 'networkidle' });
                expect(response, `no HTTP response for ${scenario.path()}`).not.toBeNull();
                expect(response!.status(), `unexpected HTTP status for ${scenario.path()}`).toBeLessThan(400);

                await scenario.ready(page, width);
                await settlePage(page);

                const overflow = await page.evaluate(
                    () =>
                        Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0) -
                        window.innerWidth,
                );
                expect(overflow, `${scenario.name} @${width}px horizontal overflow`).toBeLessThanOrEqual(1);

                const violations = await staticAccessibilityViolations(page);
                testInfo.annotations.push({
                    type: 'a11y-smoke',
                    description: `${scenario.name} @${width}px: ${violations.length} static findings`,
                });
                expect(violations, `static accessibility smoke: ${scenario.name} @${width}px`).toEqual([]);

                expect(consoleErrors, `console errors: ${scenario.name} @${width}px`).toEqual([]);

                const snapshotName = `${scenario.name}-${width}.png`;
                const actual = await page.screenshot({
                    animations: 'disabled',
                    caret: 'hide',
                    scale: 'css',
                });
                const baselinePath = testInfo.snapshotPath(snapshotName);
                const baselineExists = fs.existsSync(baselinePath);
                const identical =
                    baselineExists && sha256(actual) === sha256(fs.readFileSync(baselinePath));

                testInfo.annotations.push({
                    type: 'visual-diff',
                    description: `${snapshotName}: ${
                        baselineExists
                            ? identical
                                ? 'byte-identical (0 differing pixels)'
                                : 'bytes differ; matcher enforces <=1% pixel ratio'
                            : 'baseline created on this run'
                    }`,
                });

                await expect(page).toHaveScreenshot(snapshotName);

                const axeResults = await axeScan(page);
                const critical = summarizeAxeViolations(
                    axeResults.violations.filter((violation) => violation.impact === 'critical'),
                );
                const serious = summarizeAxeViolations(
                    axeResults.violations.filter((violation) => violation.impact === 'serious'),
                );
                const moderate = summarizeAxeViolations(
                    axeResults.violations.filter((violation) => violation.impact === 'moderate'),
                );
                const minor = summarizeAxeViolations(
                    axeResults.violations.filter((violation) => violation.impact === 'minor'),
                );
                const criticalOrSerious = [...critical, ...serious];

                testInfo.annotations.push({
                    type: 'axe-summary',
                    description:
                        `${scenario.name} @${width}px: ` +
                        `${critical.length} critical, ${serious.length} serious, ` +
                        `${moderate.length} moderate, ${minor.length} minor ` +
                        `(${axeResults.violations.reduce((sum, violation) => sum + violation.nodes.length, 0)} nodes, ` +
                        `${axeResults.passes.length} rules passed)`,
                });

                for (const finding of [...moderate, ...minor]) {
                    testInfo.annotations.push({
                        type: 'axe-report',
                        description:
                            `${scenario.name} @${width}px [${finding.impact}] ${finding.id}: ` +
                            `${finding.help} -> ${finding.selectors.join(' | ')}`,
                    });
                }

                expect(
                    criticalOrSerious,
                    formatAxeFindings(criticalOrSerious, `axe critical/serious: ${scenario.name} @${width}px`),
                ).toEqual([]);
            });
        }
    }
});
