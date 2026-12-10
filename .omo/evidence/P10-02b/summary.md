# P10-02b — correct the vps datamining assertion, keep the Android-only contract explicit

- Date: 2026-12-10 (Asia/Jakarta)
- Workdir: `C:\dev\apps\Capstone2`
- Branch: `modernization/integration`
- Base commit: `4975d7e2` (`test(e2e): codify critical cashier and admin flows`)
- Scope: Playwright spec correction plus evidence only. No app code, config,
  capability, or panel registration was changed.

## 1. Why the old case was wrong

`GET /admin/snapshot-data-mining` is an Android-only surface:

- `App\Filament\Pages\DataminingSnapshotPage` sets `$isDiscovered = false`.
- `AdminPanelProvider` registers it only in `ANDROID_PAGES`.
- On `vps`/`vercel`, `serverComponents()` uses auto-discovery, which skips the
  page, so the route does not exist and the URL must return 404.

The P10-02 spec asserted HTTP 200 on `vps`, which contradicted the real design.
The vps datamining surface is the five auto-discovered Filament resources plus
`DataminingRunAction`; this spec now exercises that surface directly.

## 2. Spec changes — `tests/playwright/e2e-critical.spec.ts`

Removed:

- `mining snapshot page renders without running an analysis` (expected 200 on vps).

Added:

1. `datamining resource index renders with its table on the vps profile`
   - logs in as the seeded Filament admin;
   - opens the real slug `/admin/prediksi-menu` (from
     `PrediksiMenuResource::$slug = 'prediksi-menu'`, singular);
   - asserts HTTP 200 and the `/admin/prediksi-menu` URL;
   - asserts the level-1 heading `Prediksi Menu`;
   - asserts `table.fi-ta-table` is visible with the `Waktu Run` and
     `Jumlah Menu` column headers;
   - asserts the `Buat Prediksi Menu` header action is present.
2. `snapshot data mining page is absent on the vps profile (android-only)`
   - logs in as the seeded Filament admin;
   - navigates to `/admin/snapshot-data-mining` and asserts HTTP **404**;
   - comment records that the Android coverage remains in
     `tests/Feature/Admin/DataminingSnapshotPageTest` and
     `tests/Feature/Android/AndroidExportCutTest`.

No other cases were changed. The Android assertion was not deleted or weakened;
it lives in the PHPUnit files above, while this Playwright case now guards the
server-profile side of the same contract.

## 3. Local vps environment

Separate database and port, as required:

- Temp env file: `.env.e2e-p10b` (deleted after the run)
- DB: `database/e2e-p10b.sqlite` (deleted after the run)
- Server: `php artisan serve --host=127.0.0.1 --port=8012 --env=e2e-p10b`
- `APP_PROFILE=vps`, `APP_ENV=e2e-p10b`, `QUEUE_CONNECTION=sync`,
  `CACHE_STORE=array`, seed window 2026-09-01..2026-09-05, 3 orders/day.

Setup commands:

```bash
touch database/e2e-p10b.sqlite
php artisan migrate:fresh --force --no-interaction --env=e2e-p10b
APP_ENV=local APP_PROFILE=vps DB_CONNECTION=sqlite \
  DB_DATABASE=database/e2e-p10b.sqlite DEMO_PASSWORD=password \
  SEED_START_DATE=2026-09-01 SEED_END_DATE=2026-09-05 SEED_ORDERS_PER_DAY=3 \
  php artisan db:seed --force --no-interaction
```

Route probes against the same profile:

- `route-vps-prediksi.txt`: `admin/prediksi-menu` index + view routes exist.
- `route-vps-snapshot.txt`: no routes match `snapshot-data-mining`.

## 4. Final run

Command (exact task command):

```bash
BASE_URL=http://127.0.0.1:8012 npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium
```

Raw output: `final-run.log`. Result: **8 passed, 0 failed (6.7 min, 1 worker)**.

| # | Flow | Result | Wall time |
|---|---|---|---|
| 1 | Cashier logs in with valid credentials | PASS | 16.0 s |
| 2 | Invalid cashier credentials show an error | PASS | 14.6 s |
| 3 | Cash order with 2 items appears in Pesanan Aktif | PASS | 46.8 s |
| 4 | QRIS proof upload → accept → processing → completed | PASS | 1.5 min |
| 5 | Pay-later partial payment + remaining balance | PASS | 51.8 s |
| 6 | Sales export XLSX attachment | PASS | 1.2 min |
| 7 | Datamining resource index renders with its table (vps) | PASS | 1.1 min |
| 8 | Snapshot data mining page is 404 on vps (android-only) | PASS | 42.5 s |

The 404-on-vps assertion is now explicit and independent from the positive
datamining-resource case, so a future regression in either direction fails a
named test.

## 5. Cleanup proof

- Server stopped: `netstat -ano | grep ':8012.*LISTENING'` → no rows
  (“port 8012 closed”).
- `database/e2e-p10b.sqlite` deleted.
- `.env.e2e-p10b` deleted.
- `git status --short -- tests/playwright` shows only:

  ```
   M tests/playwright/e2e-critical.spec.ts
  ```

- `git status --short -- database .env.e2e-p10b` is empty.
