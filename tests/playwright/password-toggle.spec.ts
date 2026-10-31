import { test, expect } from '@playwright/test';

declare global {
    interface Window {
        __passwordToggleSubmits: number;
    }
}

test.describe('cashier login password toggle', () => {
    test('reveals and hides the password without submitting or shifting the input', async ({ page }) => {
        await page.goto('/kasir/login', { waitUntil: 'domcontentloaded' });

        const password = page.locator('#password');
        const toggle = page.locator('button[aria-controls="password"]');
        const icon = toggle.locator('svg');

        // Hidden by default, with an icon-only, explicit button type.
        await expect(password).toHaveAttribute('type', 'password');
        await expect(toggle).toHaveAttribute('type', 'button');
        await expect(toggle).toHaveAttribute('aria-pressed', 'false');
        await expect(toggle).toHaveAccessibleName('Show password');
        await expect(icon).toHaveAttribute('aria-hidden', 'true');

        // Record any form submission so a broken toggle type cannot pass silently.
        await page.evaluate(() => {
            window.__passwordToggleSubmits = 0;
            document.querySelector('form')?.addEventListener('submit', (event) => {
                event.preventDefault();
                window.__passwordToggleSubmits += 1;
            });
        });

        const beforeBox = await password.boundingBox();
        expect(beforeBox).not.toBeNull();

        await password.fill('rahasia-123');
        await password.focus();
        await toggle.click();

        // Revealed, same element, same value, focus still in the input.
        await expect(password).toHaveAttribute('type', 'text');
        await expect(password).toHaveValue('rahasia-123');
        await expect(password).toBeFocused();
        await expect(toggle).toHaveAttribute('aria-pressed', 'true');
        await expect(toggle).toHaveAccessibleName('Hide password');

        const afterBox = await password.boundingBox();
        expect(afterBox).not.toBeNull();
        expect(afterBox!.width).toBeCloseTo(beforeBox!.width, 1);
        expect(afterBox!.height).toBeCloseTo(beforeBox!.height, 1);

        const toggleBox = await toggle.boundingBox();
        expect(toggleBox).not.toBeNull();
        expect(toggleBox!.width).toBeGreaterThanOrEqual(44);
        expect(toggleBox!.height).toBeGreaterThanOrEqual(44);

        expect(await page.evaluate(() => window.__passwordToggleSubmits)).toBe(0);

        // Hiding again restores the password type and keeps the value.
        await toggle.click();
        await expect(password).toHaveAttribute('type', 'password');
        await expect(password).toHaveValue('rahasia-123');
        await expect(toggle).toHaveAttribute('aria-pressed', 'false');
        await expect(toggle).toHaveAccessibleName('Show password');

        expect(await page.evaluate(() => window.__passwordToggleSubmits)).toBe(0);
    });
});
