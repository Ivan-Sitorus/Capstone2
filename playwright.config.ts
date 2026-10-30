import { defineConfig, devices } from '@playwright/test';

// BASE_URL alias lets Playwright and k6 share one env var; PLAYWRIGHT_BASE_URL wins.
const baseURL =
  process.env.PLAYWRIGHT_BASE_URL ?? process.env.BASE_URL ?? 'http://127.0.0.1:8000';

// Set PLAYWRIGHT_WEB_SERVER=1 to let Playwright boot `php artisan serve`.
const webServer =
  process.env.PLAYWRIGHT_WEB_SERVER === '1'
    ? {
        command: 'php artisan serve --host=127.0.0.1 --port=8000',
        url: baseURL,
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
      }
    : undefined;

export default defineConfig({
  testDir: './tests/playwright',
  outputDir: './tests/playwright/report/results',
  timeout: 30_000,
  expect: { timeout: 5_000 },
  fullyParallel: true,
  forbidOnly: Boolean(process.env.CI),
  retries: process.env.CI ? 2 : 0,
  workers: process.env.CI ? 1 : undefined,
  reporter: [
    ['list'],
    ['html', { outputFolder: 'tests/playwright/report/html', open: 'never' }],
  ],
  use: {
    baseURL,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
    { name: 'webkit', use: { ...devices['Desktop Safari'] } },
  ],
  webServer,
});
