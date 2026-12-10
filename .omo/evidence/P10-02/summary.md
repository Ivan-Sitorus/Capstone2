# P10-02 — Codify critical cashier/admin flows as a Playwright spec (vps profile)

- Date: 2026-12-10 (Asia/Jakarta)
- Workdir: `C:\dev\apps\Capstone2`
- Branch: `modernization/integration`
- Base commit: `d9ad5caaa3cda39523bdf1dde1d5ba2ff6de77d1`
- Scope: repeatable Playwright spec against a local `vps`-profile server plus evidence only.
- Not claimed: this was **not** run against the Vercel deployment. It is a local run only.
- No `composer` command, app code, `composer.json`/`composer.lock`, `vendor/`, `resources/js/**`, or production Vercel deployment was touched.

## 1. Spec

File: `tests/playwright/e2e-critical.spec.ts`

Environment-driven inputs (all optional except the local run's `BASE_URL`):

| Variable | Default | Purpose |
|---|---|---|
| `BASE_URL` / `PLAYWRIGHT_BASE_URL` | `http://127.0.0.1:8010` | App under test |
| `E2E_CASHIER_EMAIL` | `kasir@minepos.com` | Cashier login |
| `E2E_CASHIER_PASSWORD` | `password` | Cashier login |
| `E2E_ADMIN_EMAIL` | `admin@minepos.com` | Filament admin login |
| `E2E_ADMIN_PASSWORD` | `DEMO_PASSWORD` or `password` | Filament admin login |
| `E2E_TABLE_CODE` | `MEJA0001` | Seeded customer table for the QRIS flow |

Tests (all assert real UI state, not HTTP 200 alone):

1. **Cashier login (valid)** — submits the login form, lands on `/kasir/pesanan-baru`, verifies the order page, menu search and cart surface.
2. **Cashier login (invalid)** — submits a wrong password, asserts the visible `Email atau kata sandi salah` alert and stays on `/kasir/login`.
3. **Cash order with 2 items** — clicks two cashier menu tiles, fills the customer name, selects `Cash`, submits, dismisses the success popup, then verifies the newest `.order-card` in `/kasir/pesanan-aktif` is pending/cash and opens its detail to verify the customer name and both menu lines.
4. **QRIS proof** — customer screen: binds identity to `?meja=<E2E_TABLE_CODE>`, adds two menu items, creates the order, chooses QRIS and uploads a generated 1×1 PNG proof. Cashier screen: searches the generated order code in Pesanan Aktif, opens `Lihat Bukti`, asserts the signed proof URL responds `200 image/png` and the `<img>` decodes (`naturalWidth = 1`), accepts the proof, asserts the card becomes `processing`, then opens the detail and marks it `Selesai`.
5. **Receivable / pay-later** — creates a pay-later order, searches it in `/kasir/piutang`, records a partial payment via the payment modal, then re-reads the table cells and asserts `Dibayar = partial`, `Sisa = total - partial`, still `Belum Lunas`, and the payment history shows the partial amount.
6. **Sales export** — Filament admin logs in, opens `/admin/ekspor-laporan`, triggers the first (Penjualan) `Download Excel`, and asserts a real download: filename `penjualan_<from>_<to>.xlsx`, HTTP 200 export response with `content-disposition: attachment; ... .xlsx`, and the downloaded file starts with the ZIP/XLSX magic bytes `PK` and is >1 KB.
7. **Mining snapshot page** — admin opens `/admin/snapshot-data-mining` and asserts HTTP 200 plus the snapshot heading/empty-or-summary state. **This flow fails on `vps` (404)**; see finding below.

## 2. Local `vps` environment

Temporary env file `.env.e2e-p10` was copied from `.env` (then deleted). The relevant overrides:

```dotenv
APP_PROFILE=vps
APP_ENV=e2e-p10          # custom env name so `php artisan serve` reloads this file
DB_CONNECTION=sqlite
DB_DATABASE=database/e2e-p10.sqlite
QUEUE_CONNECTION=sync
CACHE_STORE=array
SESSION_DRIVER=file
SESSION_ENCRYPT=false
SESSION_SECURE_COOKIE=false
DEMO_PASSWORD=password
SEED_START_DATE=2026-09-01
SEED_END_DATE=2026-09-05
SEED_ORDERS_PER_DAY=3
```

Commands:

```bash
touch database/e2e-p10.sqlite
php artisan migrate:fresh --force --no-interaction --env=e2e-p10
APP_ENV=local APP_PROFILE=vps DB_CONNECTION=sqlite DB_DATABASE=database/e2e-p10.sqlite \
  DEMO_PASSWORD=password SEED_START_DATE=2026-09-01 SEED_END_DATE=2026-09-05 \
  SEED_ORDERS_PER_DAY=3 php artisan db:seed --force --no-interaction
php artisan serve --host=127.0.0.1 --port=8010 --env=e2e-p10
BASE_URL=http://127.0.0.1:8010 \
  npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium
```

The `db:seed` invocation runs `DatabaseSeeder` (users, settings, `DemoCafeSeeder`); the seed window was bounded to five days (2026-09-01..2026-09-05) at three orders/day. `DemoCafeSeeder` completed in ~0.11 s. The final DB state used by the run had 18 orders / 70 order items / 3 payments / 1 report-export row.

> Note: `php artisan serve` passes `APP_ENV` through to the PHP server child. Using the repo's existing `.env.local` (which lacks `APP_KEY`) caused `MissingAppKeyException`. The custom `--env=e2e-p10` file makes the server load a complete app key and all overrides; it was removed after the run.

## 3. Final run — per-test result

Command (exact task command):

```bash
BASE_URL=http://127.0.0.1:8010 npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium
```

Raw output: `final-run.log`. Result: **6 passed, 1 failed (5.7 min, 1 worker)**.

| # | Flow | Result | Wall time |
|---|---|---|---|
| 1 | Cashier login with valid credentials | PASS | 15.8 s |
| 2 | Invalid credentials show an error | PASS | 16.8 s |
| 3 | Cash order with 2 items appears in Pesanan Aktif | PASS | 49.5 s |
| 4 | QRIS proof upload → accept → processing → completed | PASS | 1.5 min |
| 5 | Pay-later partial payment + remaining balance | PASS | 52.2 s |
| 6 | Sales export XLSX attachment | PASS | 1.2 min |
| 7 | Mining snapshot page renders | **FAIL — HTTP 404 on vps** | 46.8 s |

Relevant evidence:
- In test 4 the spec asserted the signed QRIS proof response was `200 image/png` and the proof `<img>` decoded (`naturalWidth = 1`); after accept the card changed to `processing` and the detail page accepted `Tandai Selesai`.
- In test 6 the spec asserted the export response was HTTP 200 with a `content-disposition: attachment; ... .xlsx` header, the suggested filename matched `penjualan_<from>_<to>.xlsx`, and the downloaded file begins with `PK`.

## 4. Finding — mining snapshot page is absent on the `vps` profile

**Real failure, not a weakened assertion.** `GET /admin/snapshot-data-mining` returns **404** with the app 404 page after a successful Filament admin login.

- Failure message: `expect(response.status()).toBe(200)` → received `404`.
- Screenshot: `.omo/evidence/P10-02/mining-snapshot-404.png`
- Error context: `.omo/evidence/P10-02/mining-snapshot-404.error-context.md`
- Route probe (`route-vps-snapshot.txt`):

  ```
  $ php artisan route:list --env=e2e-p10 --path=snapshot-data-mining
  ERROR  Your application doesn't have any routes matching the given criteria.
  ```

Root cause is the existing profile contract, not a regression in this task:

- `App\Filament\Pages\DataminingSnapshotPage` sets `$isDiscovered = false`.
- `AdminPanelProvider` registers it only in `ANDROID_PAGES`; `serverComponents()` (vps/vercel) uses auto-discovery, which skips it.
- `tests/Feature/Admin/DataminingSnapshotPageTest::test_server_profiles_do_not_register_the_snapshot_page` explicitly asserts that `vps` and `vercel` must **not** register the page; P4-12 evidence also records the route absent for those profiles.

So the P10-02 acceptance list's "mining snapshot page renders" (on `vps`) conflicts with the current Android-only design. The spec keeps the expected `200` assertion; fixing this requires a product decision or an app-code change (out of scope for P10-02), not an assertion change.

## 5. Cleanup proof

- Server process on port 8010 stopped: `netstat -ano | grep ':8010.*LISTENING'` → no rows (“port 8010 closed”).
- Temporary DB `database/e2e-p10.sqlite` deleted.
- Temporary env `.env.e2e-p10` deleted.
- `git status --short -- tests/playwright` → only:

  ```
  ?? tests/playwright/e2e-critical.spec.ts
  ```

- No changes to `playwright.config.ts`; the existing Chromium project and env-based `baseURL` were sufficient.
- Old P10-02 asset-republish summary was preserved as `summary-republish-assets.md` (same evidence directory) so this task's `summary.md` can describe the new spec.
