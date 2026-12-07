# P8-12b — axe accessibility verification for P8-12

- Date: 2026-12-08
- Branch: `modernization/integration`
- Commit subject: `test(e2e): add axe accessibility gate`
- Commit SHA: see the task report after commit (this file is part of that commit)
- Scope written: `package.json`, `package-lock.json`,
  `tests/playwright/visual.spec.ts`, `.omo/evidence/P8-12b/**`.
  No app, CSS, backend, docs, plan, or CI file was edited.

## Verdict

**Gate implemented. axe critical/serious = 0 is NOT met: 4 of 32 runs have a
serious violation.** This is the honest result of enabling the gate, not a
test defect. The app files needed to fix the findings are outside this task's
allowed scope, so they are reported below with exact selectors rather than
suppressed, excluded, or marked as expected failures.

- Dependency added: `@axe-core/playwright@^4.14.1` (resolves to 4.14.1, which
  bundles `axe-core@4.14.1`).
- The existing 32-cell matrix now runs a full axe scan after the visual
  snapshot assertion. Failures are limited to critical/serious impacts;
  moderate/minor findings are attached as `axe-report` annotations.
- Chromium project, `tests/playwright/visual.spec.ts`:
  **28 passed / 4 failed, exit 1, 2.2m.**
  - Visual snapshot assertion ran first in every test:
    **32/32 `visual-diff` annotations byte-identical (0 differing pixels)**
    against the committed baselines.
  - Horizontal overflow check: 0 findings in all 32 runs.
  - Static accessibility smoke: 0 findings in all 32 runs.
  - Browser console/page errors: 0 in all 32 runs.
- axe totals over the 32 runs: **0 critical, 4 serious, 29 moderate, 0 minor**
  (rule-level counts; 578 affected nodes, mostly `region` on menu/receipt
  pages). Per-run rules passed range: 15–39.
- This is **Chromium only**. Firefox and WebKit remain skipped by the existing
  `browserName !== 'chromium'` guard; no cross-browser visual or axe result is
  claimed.

## axe matrix (critical/serious/moderate/minor)

| Surface | 360 px | 768 px | 1024 px | 1440 px |
| --- | --- | --- | --- | --- |
| `kasir-login` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |
| `kasir-dashboard` | 0/1/0/0 | 0/1/0/0 | 0/1/0/0 | 0/0/0/0 |
| `kasir-create-order` | 0/0/1/0 | 0/0/1/0 | 0/0/1/0 | 0/0/1/0 |
| `customer-identity` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |
| `customer-menu` | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `customer-cart` | 0/1/3/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `public-receipt` | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `admin-login` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |

At 768/1024/1440 px the `/pelanggan/keranjang` scenario follows the app's real
redirect to `/pelanggan/menu` (the dedicated cart page is mobile-only), so its
axe result at those widths is the menu surface's result.

## Serious violations (gate failures) — real app bugs

### 1. `.cashier-table-wrap` is a scrollable region without keyboard access

- Rule: `scrollable-region-focusable`, impact **serious**
- Runs: `kasir-dashboard` @ **360, 768, 1024 px** (passes at 1440 px where the
  table no longer overflows)
- Element: `div.cashier-table-wrap` wrapping the "Transaksi Terbaru" table
- Reproduced outerHTML:

  ```html
  <div class="cashier-table-wrap"><table class="cashier-table"><thead>…</thead>
  <tbody><tr><td colspan="5" class="cashier-table__empty">Belum ada transaksi hari ini</td></tr></tbody></table></div>
  ```

- Cause: `resources/css/features/cashier/chrome.css` sets `overflow-x: auto`
  on `.cashier-table-wrap`, but the element has no `tabindex`, so keyboard-only
  users cannot reach/scroll the overflowing table.
- Source: `resources/js/features/cashier/pages/Dashboard.tsx:83`
  (`<div className="cashier-table-wrap">`).
- Not fixed here: app/CSS edits are outside this task's allowed files.

### 2. Bottom-nav cart link accessible name does not contain its visible text

- Rule: `label-content-name-mismatch`, impact **serious**
- Run: `customer-cart` @ **360 px** (the only cell where the dedicated cart page
  and its populated active nav item render)
- Element: `a[aria-current="page"]` in the mobile bottom navigation
- Reproduced outerHTML:

  ```html
  <a class="bottom-nav__link" aria-current="page" aria-label="Keranjang, 2 item"
     href="http://127.0.0.1:8000/pelanggan/keranjang">
  ```

- Cause: with 2 seeded cart items the visible text is "Keranjang 2" (label +
  badge) while the explicit `aria-label` is "Keranjang, 2 item". The comma
  breaks the contiguous visible-text match required by
  `label-content-name-mismatch`.
- Source: `resources/js/features/customer/components/BottomNav.tsx:43`
  (`aria-label={showBadge ? \`${label}, ${count} item\` : undefined}`).
- Not fixed here: app edits are outside this task's allowed files.

## Moderate / minor findings (reported, not gated)

No `minor` findings. The 29 moderate rule instances are documented in
`axe-reports.txt` and `playwright-axe.json`:

| Rule | Surface / widths | Notes |
| --- | --- | --- |
| `page-has-heading-one` | `kasir-create-order` @ all 4 widths | No `<h1>` on the create-order page. |
| `landmark-one-main` | `customer-menu`, `customer-cart`, `public-receipt` @ all 4 widths | No `<main>` landmark. |
| `region` | `customer-menu`, `customer-cart`, `public-receipt` @ all 4 widths | Menu cards/receipt/cart content outside landmarks; 578 nodes total, dominated by menu cards (e.g. `.menu-card__body > h3`, `.menu-card__price`, `.menu-page__group-head`, `#_r_0_`). |
| `heading-order` | `customer-cart` @ 360 px | `<h3>` used where heading order skips a level. |

These are genuine moderate findings; they are attached per run as
`axe-report` annotations but do not fail the gate because P8-12 acceptance is
critical/serious = 0.

## Test implementation

`tests/playwright/visual.spec.ts` now:

1. Runs the existing deterministic visual matrix unchanged (same 8 surfaces ×
   4 widths, fixed clock, Chromium guard).
2. Asserts overflow, static accessibility smoke, and console errors.
3. Captures/compares the screenshot and records the `visual-diff` annotation.
4. Runs `new AxeBuilder({ page }).analyze()` with the **full default axe rule
   set** (no rules disabled, no `withTags` narrowing, no exclusions).
5. Groups violations by impact:
   - `critical` + `serious` → hard assertion with rule id, help text, exact CSS
     selectors, and the first affected element's truncated outerHTML.
   - `moderate` + `minor` → `axe-report` annotations plus an `axe-summary`
     annotation on every run.
6. Emits an `axe-summary` annotation with counts, affected node count, and rules
   passed so a JSON reporter run preserves the result.

The placeholder static smoke's comment ("axe-core not installed") was updated;
the static checks remain as a cheap supplementary guard, not as axe parity.

## Commands and results

All commands run in `C:\dev\apps\Capstone2` unless noted.

| Command | Result |
| --- | --- |
| `npm install --save-dev @axe-core/playwright` | exit 0; added 2 packages; `@axe-core/playwright@4.14.1`, `axe-core@4.14.1` |
| `npm ci --dry-run` | exit 0 ("up to date in 1s") |
| `npm run typecheck` | exit 0 (`tsc --noEmit`) |
| `npm run build` | exit 0; unchanged CSS output `app-CB_kYmjk.css` 129.02 kB raw / 20.27 kB gzip |
| `npx tsc --noEmit --target ES2022 --lib ES2022,DOM,DOM.Iterable --module ESNext --moduleResolution Bundler --strict --skipLibCheck --types node tests/playwright/visual.spec.ts` | exit 0 |
| `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts --project=chromium --reporter=list,json` with `PLAYWRIGHT_JSON_OUTPUT_NAME=.omo/evidence/P8-12b/playwright-axe.json` | **exit 1: 28 passed, 4 failed, 2.2m** (all 4 failures are axe serious findings above) |
| `PLAYWRIGHT_WEB_SERVER=1 npx playwright test … --grep "kasir-dashboard @(360|768|1024)px\|customer-cart @360px"` | exit 1; same 4 failures with HTML diagnostics (see `axe-failures-detail.log`) |

The Playwright web server used the existing config path:
`php artisan migrate:fresh --seed --force` against `database/playwright.sqlite`
followed by `php artisan serve` on `127.0.0.1:8000`; no production database is
touched.

## Evidence files

| File | Contents |
| --- | --- |
| `playwright-axe-run.log` | Final 32-test Chromium run: 28 passed / 4 failed, full failure diffs |
| `playwright-axe.json` | Playwright JSON reporter output with all 32 `visual-diff`, `a11y-smoke`, `axe-summary`, and `axe-report` annotations |
| `axe-summaries.txt` | Extracted per-run axe counts |
| `axe-reports.txt` | Extracted moderate/minor findings with selectors |
| `axe-failures-detail.log` | Focused rerun of the 4 failing cells with exact outerHTML |
| `axe-probe.log` | Initial single-cell probe (`kasir-login @360px`, passed) |
| `npm-ci-dry-run.log` | `npm ci --dry-run` output |
| `typecheck.log` | `npm run typecheck` output |
| `build.log` | `npm run build` output |
| `tsc-tests.log` | Standalone TypeScript check of the updated spec (empty = success) |

## Limitations / not verified

- **Chromium only.** Firefox and WebKit are skipped by design; no cross-browser
  axe or visual result is claimed.
- **The gate is red.** P8-12 axe acceptance (critical/serious = 0) cannot be
  marked PASS until the two app issues above are fixed. Suppressing them would
  violate "do not paper over"; they remain failing assertions.
- The visual baselines remain the previously committed Windows Chromium
  snapshots; this task did not regenerate them. All 32 compared byte-identical
  on this run.
- axe is an automated rule engine; it does not replace manual keyboard/screen
  reader review.
- The full Playwright Chromium suite was not run; this task ran the P8-12
  visual/a11y spec containing the 32 axe cells.
