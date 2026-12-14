# Playwright post-DemoCafeSeeder re-run and public-receipt stabilisation

- Date: 2026-12-15 (Asia/Jakarta)
- Branch: `modernization/integration`
- Base commit: `a3548832` (`refactor(seed): drive demo data through application use cases`)
- Workdir: `C:\dev\apps\Capstone2`

## 1. Reproduction before changes

Command: `PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium`

Result: **105 tests — 93 passed, 12 failed (6.3 min)**.

- 8 × `e2e-critical.spec.ts`: `net::ERR_CONNECTION_REFUSED` at
  `http://127.0.0.1:8010/...` (no server was started on 8010).
- 4 × `visual.spec.ts` `public-receipt` at 360 / 768 / 1024 / 1440 px:
  pixel diff ratios 5% / 3% / 2% / 2% (> 1% threshold). The 1440 px case now
  also failed even though it had passed within the tolerance before the
  seeder rewrite.

Cause: `firstReceiptToken()` in `visual.spec.ts` was already dynamic (it
reads the first non-null `orders.receipt_token` ordered by id from
`E2E_DB_FILE`). It does not use a hardcoded token. The baseline PNGs simply
encoded the old seeded order content. New seeded order id 1 is:

- Order code: `ORD-010926-0002`
- Customer: `Bahuwirya Budiyanto S.E.`
- Table: Meja 6
- Items: Es Lemon Tea ×2 (Rp14.000) + Kentang Goreng ×1 (Rp12.000)
- Total: Rp26.000 (Tunai)
- Receipt token: `7f658668-444a-4e0d-9d53-1a6bd807a5b8`

## 2. Changes

- `tests/playwright/__screenshots__/chromium/visual.spec.ts/public-receipt-{360,768,1024,1440}.png`
  regenerated with `--update-snapshots` for `--grep "public-receipt"`.
  No spec code change was needed for the receipt token.
- `playwright.config.ts`: when `PLAYWRIGHT_WEB_SERVER=1`, starts two seeded
  servers — main suite on `127.0.0.1:8000` using `E2E_DB_FILE`, and a dedicated
  `127.0.0.1:8010` server using `database/playwright-critical.sqlite` for
  `e2e-critical.spec.ts`. This fixes both the connection-refused failures and
  keeps critical-flow mutations (orders/payments/receivables) out of the
  visual baseline DB.
- `tests/playwright/support/e2e-env.ts`: added `E2E_CRITICAL_DB_FILE` /
  `E2E_CRITICAL_BASE_URL`; `e2eAppEnv(dbFile = E2E_DB_FILE)` now accepts the
  target DB file.
- `tests/playwright/e2e-critical.spec.ts`: defaults to the critical server on
  8010 and resolves the seeded table short code from
  `E2E_CRITICAL_DB_FILE` when `E2E_TABLE_CODE` is unset (the new seeder's
  short codes are deterministic but not `MEJA0001`).

## 3. Verification

### public-receipt baseline update + recheck

- `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts --project=chromium --grep "public-receipt" --update-snapshots`
  → 4 passed; 4 baselines regenerated (`public-receipt-update.log`).
- Second run without `--update-snapshots` (fresh `migrate:fresh --seed`)
  → 4 passed, all four `byte-identical (0 differing pixels)`
  (`public-receipt-recheck.log`).

### e2e-critical isolation

- `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium`
  → **8/8 passed (1.2 min)** (`e2e-critical-isolated.log`), including the QRIS
  flow using the dynamically resolved table code.

### Full Chromium suite

`PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium`
→ **105 passed / 0 failed / 0 skipped (6.8 min)** (`full-chromium.log`,
`full-chromium-junit.xml`).

- Visual axe scan across 32 scenarios: **0 critical, 0 serious**
  (29 moderate, 0 minor reported as annotations only).
- Static accessibility smoke: 0 findings across all 32 scenarios.
- Horizontal overflow assertion (`<= 1px`): passed in all 32 scenarios.
- Console-error assertion (`[]`): passed in all 32 scenarios.
- Visual diff: 24 snapshots byte-identical; 4 `public-receipt` snapshots
  byte-identical; 8 pre-existing `kasir-dashboard` / `kasir-create-order`
  snapshots differ in bytes but remain within the enforced <=1% pixel ratio
  (not regenerated; outside the receipt drift).
- CSS budget unchanged: 20,320 B gzip non-Filament (budgets 122,880 B total /
  61,440 B per route).

### Vitest + typecheck

- `npx vitest run` → **27 files / 239 tests passed** (`vitest.log`).
- `npm run typecheck` → passed (`typecheck.log`).
