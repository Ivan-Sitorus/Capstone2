import { test, expect, type Page } from '@playwright/test';

const WIDTHS = [360, 768, 1024, 1366] as const;

const PAGES = [
  { name: 'menu', path: '/pelanggan/menu', heading: 'QA Typography', eyebrow: false },
  { name: 'cart', path: '/pelanggan/keranjang', heading: 'Keranjang', eyebrow: true },
  { name: 'history', path: '/pelanggan/riwayat', heading: 'Riwayat', eyebrow: true },
  { name: 'about', path: '/pelanggan/tentang', heading: 'Tentang', eyebrow: true },
] as const;

async function seedCustomer(page: Page): Promise<void> {
  await page.addInitScript(() => {
    sessionStorage.setItem(
      'minepos_customer',
      JSON.stringify({ name: 'QA Typography', phone: '081200000000', hasDiscountAccess: false }),
    );
  });
}

async function resolveTokenPx(page: Page, token: string, property = 'font-size'): Promise<number> {
  return page.evaluate(
    ({ tokenName, cssProperty }) => {
      const raw = getComputedStyle(document.documentElement)
        .getPropertyValue(tokenName)
        .trim();
      const rootFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
      if (raw.endsWith('rem')) return parseFloat(raw) * rootFontSize;
      if (raw.endsWith('em') && cssProperty === 'letter-spacing') return NaN;
      return parseFloat(raw);
    },
    { tokenName: token, cssProperty: property },
  );
}

test.describe('customer semantic typography', () => {
  for (const width of WIDTHS) {
    for (const surface of PAGES) {
      test(
        surface.name === 'cart' && width >= 768
          ? `cart redirects to menu @${width}`
          : `${surface.name} typography @${width}`,
        async ({ page }) => {
          await seedCustomer(page);
          await page.setViewportSize({ width, height: 900 });
          await page.goto(surface.path, { waitUntil: 'domcontentloaded' });

          if (surface.name === 'cart' && width >= 768) {
            await expect(page).toHaveURL(/\/pelanggan\/menu/, { timeout: 10_000 });

            return;
          }

          await expect(page.getByRole('heading', { name: surface.heading, level: 1 })).toBeVisible();

        const pageTitle = page.locator('h1.type-page-title').first();
        await expect(pageTitle).toBeVisible();

        const pageTitleStyle = await pageTitle.evaluate((element) => {
          const style = getComputedStyle(element);
          return {
            fontSize: parseFloat(style.fontSize),
            fontWeight: style.fontWeight,
            letterSpacing: style.letterSpacing,
            textTransform: style.textTransform,
            whiteSpace: style.whiteSpace,
            eyebrow: element.classList.contains('type-page-title--eyebrow'),
          };
        });

        const titleToken = await pageTitle.evaluate((element) => {
          if (element.classList.contains('type-page-title--eyebrow')) {
            return '--type-page-title-eyebrow-size';
          }
          if (element.classList.contains('type-page-title--hero')) {
            return '--type-page-title-hero-size';
          }
          if (element.classList.contains('type-page-title--compact')) {
            return '--type-page-title-compact-size';
          }
          return '--type-page-title-size';
        });
        const expectedPageTitleSize = await resolveTokenPx(page, titleToken);
        const expectedPageTitleTracking = await pageTitle.evaluate((element) => {
          const raw = getComputedStyle(document.documentElement)
            .getPropertyValue(
              element.classList.contains('type-page-title--eyebrow')
                ? '--type-page-title-eyebrow-tracking'
                : '--type-page-title-tracking',
            )
            .trim();
          const size = parseFloat(getComputedStyle(element).fontSize);
          return raw.endsWith('em') ? parseFloat(raw) * size : parseFloat(raw);
        });

        expect(pageTitleStyle.fontSize).toBeCloseTo(expectedPageTitleSize, 1);
        expect(pageTitleStyle.fontWeight).toBe('700');
        expect(pageTitleStyle.textTransform).toBe(surface.eyebrow ? 'uppercase' : 'none');
        expect(pageTitleStyle.eyebrow).toBe(surface.eyebrow);
        expect(pageTitleStyle.whiteSpace).toBe('normal');
        expect(parseFloat(pageTitleStyle.letterSpacing)).toBeCloseTo(
          expectedPageTitleTracking,
          1,
        );

        const sectionLabels = page.locator('.type-section-label');
        for (let index = 0; index < (await sectionLabels.count()); index += 1) {
          const label = sectionLabels.nth(index);
          if (!(await label.isVisible())) continue;
          const style = await label.evaluate((element) => {
            const computed = getComputedStyle(element);
            return {
              textTransform: computed.textTransform,
              letterSpacing: computed.letterSpacing,
              whiteSpace: computed.whiteSpace,
            };
          });
          expect(style.textTransform).toBe('uppercase');
          expect(style.whiteSpace).toBe('normal');
          expect(parseFloat(style.letterSpacing)).toBeGreaterThan(0);
        }

        const cardTitles = page.locator('.type-card-title');
        const expectedCardTitleSize = await resolveTokenPx(page, '--type-card-title-size');
        for (let index = 0; index < (await cardTitles.count()); index += 1) {
          const cardTitle = cardTitles.nth(index);
          if (!(await cardTitle.isVisible())) continue;
          const style = await cardTitle.evaluate((element) => {
            const computed = getComputedStyle(element);
            return {
              fontSize: parseFloat(computed.fontSize),
              whiteSpace: computed.whiteSpace,
              overflow: element.scrollWidth - element.clientWidth,
            };
          });
          expect(style.fontSize).toBeLessThanOrEqual(expectedCardTitleSize + 1);
          expect(['normal', 'pre-line']).toContain(style.whiteSpace);
          expect(style.overflow).toBeLessThanOrEqual(1);
        }

        const bodyText = page.locator('.type-subtitle, .type-body');
        for (let index = 0; index < (await bodyText.count()); index += 1) {
          const element = bodyText.nth(index);
          if (!(await element.isVisible())) continue;
          const style = await element.evaluate((node) => {
            const computed = getComputedStyle(node);
            return {
              whiteSpace: computed.whiteSpace,
              overflow: node.scrollWidth - node.clientWidth,
            };
          });
          expect(['normal', 'pre-line']).toContain(style.whiteSpace);
          expect(style.overflow).toBeLessThanOrEqual(1);
        }

        const horizontalOverflow = await page.evaluate(
          () =>
            Math.max(
              document.documentElement.scrollWidth,
              document.body?.scrollWidth ?? 0,
            ) - window.innerWidth,
        );
        expect(horizontalOverflow).toBeLessThanOrEqual(1);
      });
    }
  }
});
