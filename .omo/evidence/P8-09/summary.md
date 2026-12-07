# P8-09 — Playwright cutover smoke + CI

- Date: 2026-12-07
- Branch: `modernization/integration`
- Base HEAD before this task's commit: `a62398c529240553dc8ea157b84983336b78e264`
  (`test(exports): reduce streaming fixture runtime`; HEAD moved during the task
  because other modernization lanes were committing in the same worktree).
- Environment: Windows, Node 26.13.0, npm 11.x, Playwright 1.64.1, PHP 8.5.12,
  Laravel 13.40.0.
- Scope written: `playwright.config.ts`, `tests/playwright/**`,
  `.github/workflows/ci.yml`, `.omo/evidence/P8-09/**`. No app, feature, page,
  CSS, `package.json`, backend, or plan file was edited.

## Verdict

**P8-09 Chromium scope: PASS.**

- 7 spec files are discovered: the 6 existing specs plus
  `typescript-cutover.spec.ts`.
- `PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium`:
  **64/64 passed, exit 0** (3.0m), using the seeded
  `database/playwright.sqlite` file.
- `typescript-cutover.spec.ts` alone: **4/4 passed, exit 0**.
- `npx playwright test --list`: **192 tests in 7 files** (64 tests x
  chromium/firefox/webkit).
- CI job `e2e` was added for Chromium smoke on push/PR/manual and all three
  browsers on the nightly schedule. It was syntax-checked locally but was
  **not executed on GitHub Actions** from this workstation.

This is **not** a full P8 or cross-browser PASS. Firefox/WebKit were not run
locally; the nightly job owns that optional matrix.

## Configuration changes

### `playwright.config.ts`

- TypeScript entry is explicit: the config expects `npm run build` first so
  `resources/js/app.tsx` and the `.tsx` Inertia pages are compiled.
- `PLAYWRIGHT_WEB_SERVER=1` now runs
  `php artisan migrate:fresh --seed --force --no-interaction` followed by
  `php artisan serve --host=127.0.0.1 --port=8000`.
- The seed and server receive one shared env (`tests/playwright/support/e2e-env.ts`):
  - `APP_ENV=testing`
  - `DB_CONNECTION=sqlite`
  - `DB_DATABASE=<repo>/database/playwright.sqlite` (dedicated, ignored file;
    never production data)
  - `SESSION_DRIVER=database` (sessions survive real HTTP requests)
  - `CACHE_STORE=array` (request-scoped login throttle; the suite logs in more
    than 5 times per minute)
  - deterministic seed window `2026-09-01..2026-09-05`, 3 orders/day,
    `DEMO_PASSWORD` default `password`
- `webServer.url` is `/up`, so readiness does not depend on DB state.
- Chromium/Firefox/WebKit projects are retained. CI runs 1 worker and 1 retry
  as required by the plan; local runs also use 1 worker for deterministic
  seeded-SQLite/auth behavior. Test timeout is 45s.
- Reporters: list + HTML (`tests/playwright/report/html`) + JUnit
  (`tests/playwright/report/junit.xml`).

### `tests/playwright/typescript-cutover.spec.ts`

Four runtime assertions, each also checking that the matching
`resources/js/Pages/**/*.tsx` module exists and no `.jsx` shim is present:

| Page | Inertia component | Hydrated UI assertion |
| --- | --- | --- |
| `/kasir/login` | `Auth/Login` | email/password/Masuk form visible |
| `/kasir/pesanan-baru` + `/kasir/dashboard` | `Cashier/CreateOrder`, `Cashier/Dashboard` | menu search visible; Dashboard h1 visible |
| `/pelanggan/menu` | `Customer/Menu/Index` | title `Menu - MinePOS`; menu search visible |
| `/struk-pesanan/<seeded-token>` | `Receipt/Show` | receipt card, `No. Pesanan`, title `Struk ORD-...` |

The Inertia component is read from the server-rendered
`<script data-page="app">` payload. Visible UI is required because the React
root is empty until the `.tsx` module hydrates. The receipt token is the first
seeded `orders.receipt_token`, read with Node's built-in `node:sqlite` from the
same dedicated DB; no new npm dependency was added.

### `.github/workflows/ci.yml`

New `e2e` job:

- PHP 8.4 + Node 24, Composer/npm install, frontend build.
- Installs Chromium for push/PR/workflow_dispatch; installs Chromium, Firefox,
  and WebKit for the nightly schedule.
- `PLAYWRIGHT_WEB_SERVER=1`, base URL `http://127.0.0.1:8000`.
- PR/push: `npx playwright test --project=chromium`. Nightly:
  `npx playwright test` (all projects).
- Always uploads `tests/playwright/report` (HTML, JUnit, traces/screenshots).

## Commands and results

| # | Command | Exit | Result | Evidence |
| --- | --- | ---: | --- | --- |
| 1 | `npx playwright test --list` | 0 | 192 tests in 7 files | `playwright-list.txt` |
| 2 | `PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium` | 0 | **64 passed (3.0m)** | `playwright-chromium.log`, `playwright-junit.xml` (64 testcases) |
| 3 | `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/typescript-cutover.spec.ts --project=chromium` | 0 | 4 passed (18.1s) | `playwright-cutover-only.log` |
| 4 | `npx eslint playwright.config.ts` | 0 | no findings | console |
| 5 | `git diff --check -- playwright.config.ts .github/workflows/ci.yml` | 0 | no whitespace errors | console |
| 6 | Python `yaml.safe_load('.github/workflows/ci.yml')` | 0 | jobs: php-sqlite, static, node, e2e, python, security, turso, container-scan | console |
| 7 | `npx playwright install chromium` | 0 | Playwright 1.64.1 browser revision installed | console |

`actionlint` is not installed on this workstation, so workflow **semantics**
beyond YAML parsing were not linted. A real GitHub Actions run remains the
verification for the CI job itself.

## Flake / environment notes (actual history)

The final run is clean. Earlier attempts in this shared worktree were disturbed
by other active lanes and are recorded honestly:

1. **48 passed / 16 failed (aborted).** Another lane replaced `node_modules`
   during the run (`Cannot find module ...playwright/lib/worker/workerProcessEntry.js`,
   browser revision changed from 1.65.2 to 1.64.1). Infrastructure churn, not a
   failing application assertion.
2. **61 passed / 3 failed.** Two failures were login throttling caused by a
   persistent cache store plus 2 workers; one was a 30s test timeout. Fixed by
   `CACHE_STORE=array`, 1 worker, 45s timeout, and asserting the client-side
   login redirect after a full reload (the initial `data-page` script is not
   rewritten by an Inertia client visit).
3. **63 passed / 1 failed.** A concurrent `npm run build` emptied
   `public/build` at 18:47:29, producing a transient Vite-manifest 500 on one
   request. The single failed spec passed immediately on rerun. The final
   uninterrupted run was 64/64.

Lessons: do not run the E2E suite concurrently with a frontend build or
`npm install` in the same worktree; CI runs build before tests in one job.

## Scope / write audit

Files created or modified by P8-09:

- `playwright.config.ts` (modified)
- `tests/playwright/support/e2e-env.ts` (new)
- `tests/playwright/typescript-cutover.spec.ts` (new)
- `.github/workflows/ci.yml` (modified, additive `e2e` job only)
- `.omo/evidence/P8-09/**` (evidence)

The 6 existing specs were not edited. `database/playwright.sqlite` is an
untracked, git-ignored runtime file. Test-generated evidence under
`.omo/evidence/qa/` and `.omo/evidence/customer-menu/` is git-ignored and not
part of this commit.

## Status statement

- **P8-09 Chromium smoke/cutover: PASS** (64/64, exit 0).
- **CI workflow: configured and YAML-valid; not executed on GitHub Actions.**
- **Firefox/WebKit: not run locally; available via nightly CI.**
- Full P8 / G8 still needs the remaining lanes (P8-10..P8-15, P10/P11 gates).
