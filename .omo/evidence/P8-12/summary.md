# P8-12 — Visual regression 8 pages × 4 breakpoints + CSS budget

- Date: 2026-12-08
- Branch: `modernization/integration`
- Commit subject: `test(e2e): add visual regression and css budget`
- Commit SHA: recorded by the task report after commit (this file is part of that commit)
- Scope written: `playwright.config.ts`, `tests/playwright/visual.spec.ts`,
  `tests/playwright/css-budget.spec.ts`,
  `tests/playwright/__screenshots__/**`, `.omo/evidence/P8-12/**`.
  No app, CSS, `package.json`, docs, plan, or CI file was edited.

## Verdict

**P8-12 Chromium scope: PASS.** This is NOT a cross-browser PASS and does not
claim full P8 acceptance.

- `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts
  tests/playwright/css-budget.spec.ts --project=chromium`: **33/33 passed**
  (32 visual + 1 CSS budget), exit 0, 1.3m.
- Visual matrix: **8 surfaces × 4 widths = 32/32 passed** at 360/768/1024/1440 px.
- Second verification run: **32/32 baselines byte-identical** (SHA-256 match,
  0 differing pixels) via the `visual-diff` annotations in
  `playwright-verify.json`. Playwright's configured tolerance remains
  `maxDiffPixelRatio: 0.01`.
- No horizontal overflow >1 px in any of the 32 runs.
- No browser console errors or page errors in any of the 32 runs.
- Static accessibility smoke: **0 findings in all 32 runs**. axe-core is NOT
  installed, so axe critical/serious is **NOT VERIFIED / skipped** (adding the
  dependency would require editing `package.json`, outside this lane).
- CSS budget: **20,268 B gzip total** non-Filament CSS (19.79 KiB against the
  120 KiB budget) and **20,268 B gzip on every non-Filament route** (19.79 KiB
  against the 60 KiB per-route budget). PASS.

## Visual matrix

| Surface | Route | 360 | 768 | 1024 | 1440 |
| --- | --- | --- | --- | --- | --- |
| Cashier login | `/kasir/login` | PASS | PASS | PASS | PASS |
| Cashier dashboard | `/kasir/dashboard` | PASS | PASS | PASS | PASS |
| Cashier create order | `/kasir/pesanan-baru` | PASS | PASS | PASS | PASS |
| Customer identity | `/pelanggan?meja=MEJA0001` | PASS | PASS | PASS | PASS |
| Customer menu | `/pelanggan/menu?meja=MEJA0001` | PASS | PASS | PASS | PASS |
| Customer cart | `/pelanggan/keranjang` | PASS | PASS | PASS | PASS |
| Public receipt | `/struk-pesanan/<first seeded token>` | PASS | PASS | PASS | PASS |
| Admin login | `/admin/login` | PASS | PASS | PASS | PASS |

Baselines: `tests/playwright/__screenshots__/chromium/visual.spec.ts/` (32 PNGs,
6.9 MB). Snapshots are viewport captures (width × 900), not full-page captures.
The browser clock is fixed at `2026-09-05T10:30:00+07:00`, color scheme is
light, reduced motion is enabled, and screenshots disable animations/caret.

### Cart breakpoint behaviour

`/pelanggan/keranjang` is intentionally mobile-only: below 768 px it renders the
cart page; at 768/1024/1440 px the app replaces it with `/pelanggan/menu`, whose
desktop aside is the full cart surface. The test asserts that real redirect and
snapshots the resulting desktop cart aside. The 360 px baseline is the dedicated
cart page.

## CSS budget

`tests/playwright/css-budget.spec.ts` reads `public/build/manifest.json` and
gzip-compresses the built CSS files the browser actually downloads. It resolves
static imports per route, ignores dynamic imports, and excludes the Filament
theme per plan §11.6 ("Budget CSS non-Filament").

| Measurement | Value | Budget | Result |
| --- | ---: | ---: | --- |
| Non-Filament total | 20,268 B gzip | 122,880 B (120 KiB) | PASS |
| Max non-Filament route | 20,268 B gzip | 61,440 B (60 KiB) | PASS |
| Filament admin theme (excluded) | 69,830 B gzip | not budgeted (non-Filament) | informational |

Every SPA route resolves the shared `assets/app-*.css`. `/admin/login` is the
Filament theme only and is therefore reported as 0 B in the non-Filament route
table; the theme is listed separately. If Filament were included, its 69,830 B
gzip theme would exceed 60 KiB per route — the plan explicitly scopes the budget
to non-Filament CSS, so this is recorded as a note, not a hidden pass.

Fresh `npm run build` output confirms the same assets:
`app-CB_kYmjk.css` 129.02 kB raw / 20.27 kB gzip and `theme-C0_TjgXm.css`
691.20 kB raw / 69.83 kB gzip.

## Evidence files

| File | Contents |
| --- | --- |
| `build.log` | `npm run build` output |
| `playwright-baseline-update.log` | first run with `--update-snapshots`; 33/33 passed, 32 baselines written |
| `playwright-final-chromium.log` | final run against committed baselines; 33/33 passed |
| `playwright-verify.json` | JSON reporter output with 32 `visual-diff: byte-identical` and 32 `a11y-smoke: 0 static findings` annotations |
| `css-budget-run.log` | standalone CSS budget test output |
| `tsc-tests.log` | `tsc --noEmit` for the two new specs, exit 0 |

## Commands

```bash
npm run build
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts tests/playwright/css-budget.spec.ts --project=chromium --update-snapshots
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts --project=chromium --reporter=json
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts tests/playwright/css-budget.spec.ts --project=chromium
npx tsc --noEmit --target ES2022 --lib ES2022,DOM,DOM.Iterable --module ESNext --moduleResolution Bundler --strict --skipLibCheck --types node tests/playwright/visual.spec.ts tests/playwright/css-budget.spec.ts
```

All Playwright runs use the existing webServer path: `migrate:fresh --seed`
against `database/playwright.sqlite`, never production data. The receipt token
and Meja 1 identity come from seeded rows (`MEJA0001`, first receipt token).

## Limitations / not verified

- **Chromium only.** Firefox and WebKit skip the visual matrix by design; no
  cross-browser visual or axe result is claimed.
- **axe-core not installed.** Static accessibility checks (title, `lang`,
  duplicate IDs, image alt text, form-control names, button/link names) passed,
  but axe critical/serious = 0 is **not verified**. `package.json` was out of
  scope, so adding axe was intentionally avoided.
- **Baselines are platform-sensitive.** They were generated on Windows
  Chromium with self-hosted Inter. A Linux CI job may need its own baseline
  regeneration if font rasterisation exceeds the 1% pixel tolerance.
- **Viewport snapshots.** Lower-page content is not covered by these baselines;
  the tests cover the first 900 px of each surface at each breakpoint.
- `customer-identity` uses the deterministic seeded table `MEJA0001` rather than
  an empty `?meja=`, so the identity form itself is captured instead of the
  no-table scan state.
