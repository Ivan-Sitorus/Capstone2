import { test, expect, type Page } from '@playwright/test';

const RECEIVABLE_SEARCH = 'Cari ID pesanan, pelanggan, atau telepon';

async function loginCashier(page: Page): Promise<void> {
    await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });
    await page.locator('#email').fill('kasir@minepos.com');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: /masuk/i }).click();
    await page.waitForURL(/\/kasir\/(pesanan-baru|dashboard)/, { timeout: 20_000 });
}

async function gotoReceivables(page: Page): Promise<void> {
    await loginCashier(page);
    await page.goto('/kasir/piutang', { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { name: 'Piutang', level: 1 })).toBeVisible();
}

async function tableTypography(page: Page, selector: string) {
    return page.locator(selector).evaluate((table) => {
        const header = table.querySelector('thead th');
        const cell = table.querySelector('tbody td');
        return {
            headerSize: header ? parseFloat(getComputedStyle(header).fontSize) : null,
            headerWeight: header ? getComputedStyle(header).fontWeight : null,
            cellSize: cell ? parseFloat(getComputedStyle(cell).fontSize) : null,
        };
    });
}

test.describe('receivables', () => {
    test('search icon is flex-centered inside the field', async ({ page }) => {
        await gotoReceivables(page);

        const field = page.locator('.receivables-filters .cashier-searchbox').first();
        const icon = field.locator('.cashier-searchbox__icon');
        await expect(field).toBeVisible();

        const fieldBox = await field.boundingBox();
        const iconBox = await icon.boundingBox();
        expect(fieldBox).not.toBeNull();
        expect(iconBox).not.toBeNull();

        const fieldCenter = fieldBox!.y + fieldBox!.height / 2;
        const iconCenter = iconBox!.y + iconBox!.height / 2;
        expect(Math.abs(fieldCenter - iconCenter)).toBeLessThanOrEqual(1.5);

        const layout = await field.evaluate((element) => {
            const iconElement = element.querySelector('.cashier-searchbox__icon');
            return {
                display: getComputedStyle(element).display,
                position: iconElement ? getComputedStyle(iconElement).position : null,
            };
        });
        expect(layout.display).toBe('flex');
        expect(layout.position).toBe('static');
    });

    test('removes the payment-date filter and keeps explicit order-date labels', async ({ page }) => {
        await gotoReceivables(page);

        await expect(page.getByText('Tanggal Pembayaran')).toHaveCount(0);
        await expect(page.getByLabel('Tanggal Pesanan Dari')).toBeVisible();
        await expect(page.getByLabel('Tanggal Pesanan Sampai')).toBeVisible();
        await expect(page.getByPlaceholder(RECEIVABLE_SEARCH)).toBeVisible();
    });

    test('receivables table typography matches the order history table', async ({ page }) => {
        await gotoReceivables(page);
        const receivables = await tableTypography(page, '.receivables-table');
        expect(receivables.headerSize).not.toBeNull();
        expect(receivables.headerSize!).toBeGreaterThanOrEqual(12);
        expect(receivables.cellSize).not.toBeNull();
        expect(receivables.cellSize!).toBeGreaterThanOrEqual(13);

        await page.goto('/kasir/riwayat-pesanan', { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { name: 'Riwayat Pesanan', level: 1 })).toBeVisible();
        const history = await tableTypography(page, '.history-table');

        expect(receivables.headerSize).toBe(history.headerSize);
        expect(receivables.headerWeight).toBe(history.headerWeight);
        expect(receivables.cellSize).toBe(history.cellSize);
    });

    for (const width of [360, 390] as const) {
        test(`mobile card list and stacked filters fit ${width}px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 900 });
            await gotoReceivables(page);

            await expect(page.locator('.receivables-table-wrap')).toBeHidden();
            await expect(page.locator('.receivables-cards')).toBeVisible();

            const cards = page.locator('.receivable-card');
            expect(await cards.count()).toBeGreaterThan(0);

            const firstCard = cards.first();
            for (const label of ['Total', 'Dibayar', 'Sisa', 'Kasir', 'Tanggal Pesanan']) {
                await expect(firstCard.getByText(label, { exact: true })).toBeVisible();
            }

            const overflow = await page.evaluate(
                () =>
                    Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0) - window.innerWidth,
            );
            expect(overflow).toBeLessThanOrEqual(1);

            const filterBoxes = await page.locator('.receivables-filters > *').evaluateAll((elements) =>
                elements.map((element) => {
                    const box = element.getBoundingClientRect();
                    return { x: Math.round(box.x), y: Math.round(box.y) };
                }),
            );
            expect(filterBoxes).toHaveLength(5);
            for (let index = 1; index < filterBoxes.length; index += 1) {
                expect(Math.abs(filterBoxes[index].x - filterBoxes[0].x)).toBeLessThanOrEqual(1);
                expect(filterBoxes[index].y).toBeGreaterThan(filterBoxes[index - 1].y);
            }
        });
    }
});
