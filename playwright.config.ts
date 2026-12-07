import { defineConfig, devices } from '@playwright/test';
import { E2E_BASE_URL, e2eAppEnv } from './tests/playwright/support/e2e-env';

// Set PLAYWRIGHT_WEB_SERVER=1 to prepare the seeded SQLite E2E database and
// boot `php artisan serve`. The app reads the TypeScript entry
// (`resources/js/app.tsx`), so `npm run build` must have run first.
const manageWebServer = process.env.PLAYWRIGHT_WEB_SERVER === '1';

const webServer = manageWebServer
    ? {
          // `migrate:fresh --seed` always targets E2E_DB_FILE (database/playwright.sqlite
          // by default), never a production database. The seed provides the cashier
          // account and demo orders used by the smoke/cutover specs.
          command:
              'php artisan migrate:fresh --seed --force --no-interaction && ' +
              'php artisan serve --host=127.0.0.1 --port=8000',
          url: `${E2E_BASE_URL.replace(/\/$/, '')}/up`,
          reuseExistingServer: !process.env.CI,
          timeout: 180_000,
          env: e2eAppEnv(),
      }
    : undefined;

export default defineConfig({
    testDir: './tests/playwright',
    testMatch: '**/*.spec.ts',
    outputDir: './tests/playwright/report/results',
    // P8-12 visual baselines live in a single, reviewable tree instead of
    // Playwright's per-spec `*-snapshots` default.
    snapshotPathTemplate: '{testDir}/__screenshots__/{projectName}/{testFilePath}/{arg}{ext}',
    timeout: 45_000,
    expect: {
        timeout: 5_000,
        // P8-12 acceptance: a visual diff may cover at most 1% of pixels.
        toHaveScreenshot: {
            maxDiffPixelRatio: 0.01,
            animations: 'disabled',
            caret: 'hide',
            scale: 'css',
        },
    },
    fullyParallel: true,
    forbidOnly: Boolean(process.env.CI),
    retries: process.env.CI ? 1 : 0,
    // One worker keeps the seeded SQLite file and auth flows deterministic;
    // CI follows the plan's "PR Chromium 1 worker" rule.
    workers: 1,
    reporter: [
        ['list'],
        ['html', { outputFolder: 'tests/playwright/report/html', open: 'never' }],
        ['junit', { outputFile: 'tests/playwright/report/junit.xml' }],
    ],
    use: {
        baseURL: E2E_BASE_URL,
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
