<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/testing.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Testing guide

This document is the source of truth for how MinePOS is tested, which gates
block a merge/release, and where evidence is stored.

## Test pyramid

| Layer | Tooling | Scope | Runs |
|---|---|---|---|
| Unit | PHPUnit (`tests/Unit`), pytest parity tests (`datamining/test_*_parity.py`) | Pure logic, parity against reference implementations | Every PR |
| Feature / integration | PHPUnit (`tests/Feature`) against PostgreSQL | HTTP + database + authorization invariants | Every PR |
| Database portability | PHPUnit matrix (PostgreSQL, SQLite, MySQL 8.4) | Migrations, Eloquent portability | Every PR |
| Contract / smoke | Playwright (`tests/playwright`) | Login entries, customer identity/menu, responsive layout | Nightly / manual |
| Load & soak | k6 (`k6/cashier`, `k6/customer`) | Latency and error budgets | Nightly (smoke/load), weekly (stress/spike/soak) |
| Security | Composer/npm/pip audit, Gitleaks, Semgrep, Trivy | Dependency CVEs, secrets, SAST, image CVEs | Every PR / manual image scan |

## Commands

```bash
# PHP
php artisan test
php artisan test --filter=Order
vendor/bin/pint --test

# Database matrix
# CI rewrites a generated phpunit.xml copy so DB_* force="true" values can be
# overridden for SQLite/MySQL; see .github/workflows/ci.yml.

# Python parity / portability
PYTHONPATH=datamining:. python -m pytest datamining -q

# Python module docstrings (pydocstyle D100; install with `pip install pydocstyle`)
pydocstyle --select=D100 datamining/src

# JavaScript
npm run lint
npm run build

# End-to-end smoke (requires a running app; PLAYWRIGHT_BASE_URL to override)
npm run test:e2e
PLAYWRIGHT_WEB_SERVER=1 npm run test:e2e
npm run test:e2e:ui

# Load
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/smoke.js
k6 run -e BASE_URL=http://localhost:8000 k6/customer/smoke.js

# Repository guards
bash tools/check-legacy-names.sh
bash tools/check-tests.sh
```

## Gates

| Gate | Blocks | Contents |
|---|---|---|
| PR | Merge | Pint, PHPStan/Larastan (when installed), ESLint, PHPUnit on PostgreSQL, SQLite/MySQL migration matrix, pytest parity, pydocstyle D100, build, dependency audits, Gitleaks, Semgrep |
| Nightly | Release | Matrix databases, Playwright smoke, k6 smoke/load |
| Weekly | Release | k6 stress/spike, dependency refresh review |
| Release | Deploy | All gates + Trivy image scan + evidence report |
| Post-deploy | Rollback decision | Health, login, order, debt, export, receipt, cache smoke |

A red PR gate must not be merged. Findings rated P0/P1 block release. Flaky
tests may be quarantined for at most 7 days and must not be deleted.

## Evidence locations

Store artefacts per run under `.omo/evidence/testing/<YYYY-MM-DD>/`:

- `phpunit-*.xml` (JUnit), coverage HTML
- `pytest.xml`
- Playwright report/trace/screenshots (`tests/playwright/report/`)
- k6 JSON output
- `semgrep.sarif`, `trivy-results.sarif`
- Backup/restore checksums and RPO/RTO notes

CI uploads JUnit/SARIF artefacts per job. Every gate summary must state
PASS/FAIL and link the corresponding artefact.

## Security scan evidence (2026-10-29)

Full report: `.omo/evidence/security/summary.md`. No application code was changed
by these scans (read-only run against `minepos-app-1`, port 8081).

| Scan | Command | Result |
|---|---|---|
| Composer audit | `docker exec minepos-app-1 composer audit --locked --format=json` | PASS: 0 advisories (3 abandoned, no CVE) |
| npm audit | `npm audit --audit-level=high --json` | PASS: 0 high/critical/moderate |
| pip-audit | `docker run --rm --entrypoint sh minepos-datamining:latest -c "pip install -q pip-audit; pip-audit -r /app/requirements.txt --format=json"` | PASS: 0 vulnerabilities (40 pinned) |
| Gitleaks | `docker run --rm -v "$PWD:/repo:ro" zricethezav/gitleaks:latest detect --source=/repo --config=/repo/.gitleaks.toml --report-format=json --report-path=/out/gitleaks.json --exit-code=0` | FAIL (historical): 1 XSRF token in deleted `.sisyphus/ralph-loop.local.md` (commit `4e21d47`), redacted in evidence |
| Semgrep | `docker run --rm -v "$PWD:/src:ro" -v "$PWD/.omo/evidence/security:/out" -w /src semgrep/semgrep:latest semgrep scan --config=p/php --config=p/javascript --config=p/python --config=p/secrets --config=p/owasp-top-ten --json --output=/out/semgrep.json --metrics=off --timeout=30 --exclude=vendor --exclude=node_modules --exclude=venv --exclude=storage --exclude=.git --exclude=public/build --exclude=.omo --exclude=docs .` | PASS with findings: 2 ERROR (Dockerfile runs as root), 4 MEDIUM (dependabot config), 24 WARNING (22 mutable GH Actions tags, datamining wildcard CORS, 1 vendored-JS false positive) |
| Trivy `minepos-pos:latest` | `docker run --rm -v /var/run/docker.sock:/var/run/docker.sock -v "$PWD/.omo/evidence/security:/out" aquasec/trivy:latest image --scanners vuln,secret --severity HIGH,CRITICAL --format json --output /out/trivy-pos.json minepos-pos:latest` | FAIL (fixable): 0 critical, 2 high — `CVE-2026-92392` curl/libcurl 8.22.0-r0 -> 8.23.0-r0 |
| Trivy `minepos-datamining:latest` | same, `--output /out/trivy-datamining.json minepos-datamining:latest` | FAIL (mostly no-fix): 0 critical, 49 high (44 Debian OS no-fix, 5 from pip's vendored SBOM) |
| ZAP baseline | `docker run --rm --network host -v "$PWD/.omo/evidence/security/zap-login:/zap/wrk:rw" zaproxy/zap-stable:latest zap-baseline.py -t http://localhost:8081/kasir/login -J zap.json -r zap.html -w zap.md -m 3 -T 5 -I` | PASS with warnings: 0 fail, 9 warn, 59 pass; medium = CSP missing |
| Runtime smoke | see `.omo/evidence/security/curl-runtime.txt` | PASS: invalid/numeric short codes and receipt ids -> 404; valid receipt token public 200; QRIS proof 302 + `ValidateSignature`; foreign Origin 403; throttle 429 after 60/min |

Release blockers from this run: `CVE-2026-92392` (high, fixable by image rebuild) and the
missing CSP (medium). Everything else is hardening or no-fix tracking.

## Stale-test policy

- No `assertTrue(true)` or equivalent placeholder assertions. A test must assert
  observable behaviour mapped to an acceptance criterion.
- No `markTestSkipped` (or Python `skip`/`skipTest`) without an issue ID and an
  expiry date in the surrounding comment, e.g.
  `// issue: #123 expires: 2026-12-31`.
- Delete tests for removed features instead of skipping them.
- Do not delete a failing test to make CI green; fix the code or update the
  expectation when the behaviour change is intentional.
- Do not assert internal cache keys or class names unless they are a contract.
- Coverage on critical paths (order, debt, stock, QRIS) must not drop after
  test removal; replace removed tests with behavioural coverage.
- `tools/check-tests.sh` enforces the placeholder/skip rules in CI.
- `tools/check-legacy-names.sh` blocks versioned/temporal names (`_v2`,
  `legacy`, `_old`, `_final`, `_copy`) in app-owned paths, with an explicit
  allowlist for vendor code and the settings-table rename migration.

## Browser QA run — 2026-10-29

Environment: `docker compose up -d app` (`minepos-app-1`) plus
`minepos-pgsql-1` (dev; `docker-compose.override.yml` dimuat otomatis). `GET /up`
returned 200. Six pending migrations were applied
inside the container (`php artisan migrate --force`) because `app_settings` did
not exist yet and every Inertia page returned 500.

### Commands and results

| Command | Result |
|---|---|
| `npx playwright test --list` | PASS — 63 tests in 2 files (3 browser projects) |
| `BASE_URL=http://127.0.0.1:8081 npx playwright test --project=chromium` | PASS — 6/6 smoke tests |
| `BASE_URL=http://127.0.0.1:8081 npx playwright test --project=chromium tests/playwright/qa-evidence.spec.ts` | PASS — 15/15 (menu, cart, cashier login/dashboard, admin login × 360/768/1024) |
| `k6 run -e BASE_URL=http://127.0.0.1:8081 -e TABLE_CODES=VBJtWDan,Sdhr2xk3,ra6NqmBf -d 20s k6/customer/smoke.js` | PASS — 90/90 checks, 0% failed requests, p95 227 ms |
| `k6 run -e BASE_URL=http://127.0.0.1:8081 -d 45s k6/cashier/smoke.js` | PASS — 108/109 checks, 0% failed requests, p95 384 ms |

`playwright.config.ts` now accepts `BASE_URL` as an alias for
`PLAYWRIGHT_BASE_URL` so Playwright and k6 can share one variable.

### Evidence

Stored in `.omo/evidence/qa/`:

- `customer-menu-{360,768,1024}.png`, `customer-cart-{360,768,1024}.png`
- `cashier-login-{360,768,1024}.png`, `cashier-dashboard-{360,768,1024}.png`
- `admin-login-{360,768,1024}.png`
- `axe-customer-{menu,cart}-{360,768,1024}.json`
- `k6-customer-smoke.log`, `k6-customer-summary.json`,
  `k6-cashier-smoke.log`, `k6-cashier-summary.json`

Every screenshot assertion also checked two invariants: horizontal overflow
≤ 1 px (`scrollWidth - innerWidth`) and zero console/page errors. Both held at
all three widths.

### Accessibility (axe-core 4.14.0, WCAG 2.0/2.1 A + AA)

Customer menu and cart: **0 violations** at 360/768/1024. `color-contrast`
returned `incomplete` (100 nodes) because menu cards use layered gradients and
background images that axe cannot resolve; treat as a manual-review item, not a
pass. No critical or serious violations were reported.

### Load notes

- Cashier: one cold hit to `/kasir/pesanan-aktif` took 9.9 s (first request after
  container start); every warm request stayed under 3 s, so it is a cache/warm-up
  outlier rather than a steady-state regression.
- Customer smoke writes real orders. Use a throwaway database or prune the orders
  created with the seeded table codes.

### Stale test fixes (test-only, no application code touched)

- `tests/playwright/smoke.spec.ts`: the customer menu page is guarded client-side
  by `sessionStorage.minepos_customer` and redirected to `/pelanggan/identitas`
  when absent. The menu test now seeds that identity before navigating.
- `k6/customer/*`: table identifiers are 8-character short codes, not numeric
  ids, and customer routes live under `/pelanggan`; the status endpoint now uses
  the returned `order_id` and the VU's session cookie.
- `k6/cashier/*`: routes moved from `/login` and `/cashier/*` to `/kasir/login`
  and `/kasir/*`; the login POST no longer sends `X-Inertia` (it produced a 409
  on the auth redirect).

## Cleanup pass — 2026-10-29 (Phase 7)

Scope: formatting, comment language, proven-dead artifacts, Docker image size.
No application behaviour or feature was changed.

### Formatting

- `vendor/bin/pint app routes database tests config` auto-fixed 58 app-owned
  PHP files (whitespace, import order, quote style, empty bodies, unused imports).
- Follow-up `vendor/bin/pint --test` (default Pint scope) reports **PASS**; no
  app-owned formatting debt remains. Vendor and generated assets were not
  touched.

### Comment language

- 170 non-obvious comment blocks across 59 app-owned PHP/JS/Python files were
  translated to Indonesian: actions, models, services, support classes,
  controllers, middleware, route files, migrations, seeders, tests, and
  Playwright specs.
- Code strings, identifiers, docblock type annotations, and logic were not
  changed. Obvious one-word comments, vendor comments, and generated files were
  left alone.

### Removed artifacts (proof of non-use)

- `lang/vendor/**`: removed 298 locale directories other than `id` and `en`
  (5 packages × ~60 locales), shrinking the tree from ~18 MB to ~672 KB.
  Verification after removal:
  - `APP_LOCALE=id` and `APP_FALLBACK_LOCALE=en` are the only configured
    locales; no `setLocale()`/`->locale()` call exists in app-owned code.
  - Filament 5 registers package translations from `vendor/filament/*/resources/lang`
    and only loads JSON overrides from `lang/vendor/*`; the deleted files were
    PHP group translations, not JSON overrides.
  - `trans('filament-actions::create.single.label')` still returns `Buat :label`
    (`id`) and `New :label` (`en`), and
    `trans('filament-panels::pages/dashboard.title')` returns `Dasbor`.
- Deleted `.phpunit.result.cache` (gitignored) and empty directories
  `app/Filament/Resources/StockReportResource*`, `tests/Support`, `tests/Traits`.
- No unreferenced app-owned CSS was found: every file under `resources/css` is
  imported by Vite, `app.jsx`, `CashierLayout.jsx`, or `AppServiceProvider`.
  `public/css/app/financial-table.css` is a gitignored generated copy of
  `resources/css/filament/financial-table.css` and is served by
  `FilamentAsset`, so it was kept; `public/build` is the current build output.

### Repository guards

- `bash tools/check-legacy-names.sh` — **PASS**.
- `bash tools/check-tests.sh` — **PASS** (not weakened).

### Docker image

- Before: `minepos-pos:latest` = **1.55 GB** (single stage).
- Change: build dependencies and PHP-extension compilation now run in the same
  `RUN` layer as `apk del`, so the compiler toolchain (`$PHPIZE_DEPS`) and
  `*-dev` headers no longer remain in the final filesystem. Runtime libraries
  are still installed explicitly in the earlier layer.
- After: `minepos-pos:cleanup` = **445 MB** (~1.10 GB smaller).
- Runtime check on the new image: all required extensions load
  (`pdo_pgsql`, `pgsql`, `pdo_mysql`, `pdo_sqlite`, `gd`, `bcmath`, `zip`,
  `intl`, `exif`, `pcntl`), PHP 8.5.12, and `nginx -t` passes.
- `Dockerfile.vercel` was not slimmed in this pass (different deployment target).

### Test stabilization (test-only)

- `tests/Feature/QrTableTest.php::test_qr_url_is_derived_from_short_code`
  previously asserted that the QR URL never contains the table's numeric id
  string. Because the short code is random base62, that assertion failed
  whenever the 8-character code happened to contain the id digit (about 12% of
  runs for id `1`). It now parses the query string and asserts the `table`
  parameter equals the short code, which is stronger and deterministic.
- No application behaviour changed.

### Verification

| Check | Result |
|---|---|
| `php -l` on changed PHP (202 files) | PASS |
| `npm run build` | PASS |
| `vendor/bin/pint --test` | PASS |
| PostgreSQL full suite | **237/237 passed** (966 assertions) |
| SQLite full suite (`phpunit.sqlite.xml`) | **237/237 passed** (966 assertions) |
| `tools/check-legacy-names.sh` / `tools/check-tests.sh` | PASS |

### Remaining cleanup gaps

- Vendor and generated assets remain outside Pint scope by design.
- `Dockerfile.vercel` was not slimmed; only the production `Dockerfile` was
  changed.
- The new image was validated by extension/nginx checks, not a full HTTP smoke
  against PostgreSQL; the application suite ran on the existing bind-mounted
  container before the image change.
- `lang/vendor/{id,en}` were kept as harmless override files even though
  Filament 5 currently resolves PHP group translations from the package
  directories.

### Blocked / not covered

- Firefox and WebKit projects were not executed (task scoped to Chromium).
- k6 customer smoke requires `TABLE_CODES` with real short codes; without it the
  script fails fast with an explicit message instead of issuing 404s.
- Admin panel screens beyond `/admin/login`, and cashier order mutation flows,
  were not exercised in this run.

## Guard/limit integration — 2026-10-29

Scope: wiring `Feature`, `LimitGuard`, and `QueryGuard` into real call sites
(routes, Filament actions, jobs) and proving the wiring with HTTP-level tests.
No UI or business behaviour changed while all flags/modes stay at their
defaults.

### New tests

| File | Coverage |
|---|---|
| `tests/Feature/GuardIntegrationTest.php` | READ_ONLY returns 503 + `Retry-After: 60` on `POST /api/pesanan`; NORMAL returns 201; READ_ONLY lets read-only GET through; disabled `customer_web` returns 404; customer history range over `customer_history_max_days` returns 422 and a range at the limit renders |
| `tests/Feature/Admin/ExportReportsTest.php` | Export range limit is read from `limits.report_max_days` (config changed to 30 in the test); export is deferred with a notification outside `NORMAL` |
| `tests/Feature/DataminingRunnerTest.php` | Forecast/training ranges use their configured limits; disabled `datamining`/`prophet` flags reject dispatch; `CONSERVE` rejects heavy data mining |

### Commands and results

| Command | Result |
|---|---|
| `docker compose exec -T app php artisan test` | **PASS — 250 tests, 994 assertions** (PostgreSQL) |
| `docker compose exec -T app php artisan test --configuration=phpunit.sqlite.xml` | **PASS — 250 tests, 994 assertions** |
| `docker run --rm --network host -v "$PWD:/var/www/html" -w /var/www/html --entrypoint php minepos-pos:latest artisan test --configuration=phpunit.mysql.xml --filter='GuardIntegrationTest\|DataminingRunnerTest\|ExportReportsTest'` | **PASS — 31 tests, 126 assertions** (MySQL 8.4, host port 3307) |
| `php -l` on every changed PHP file | PASS |
| `vendor/bin/pint --test` on changed files | PASS |

Focused PostgreSQL selection before the full run:
`--filter='GuardIntegrationTest|DataminingRunnerTest|ExportReportsTest|QrisOptionalFlowTest|CustomerApiSecurityTest'`
-> 40 tests, 160 assertions, PASS.

### Integration points to keep in mind when adding routes

- `system.writable` belongs on every new state-changing business route; do not
  put it on login/logout or read-only GET routes.
- `feature:<flag>` uses a 404 so cut features do not advertise themselves.
- `QueryGuard::assertDateRange()` throws `QueryTooLargeException` (422 for JSON
  requests, field error for Livewire).
- Filament writes must check `LimitGuard::allowsWrites()` in the action closure
  as well as hiding the button, because a page can stay open while the mode
  changes.

## Forecast selection UI and cache invalidation — T17 (2026-10-30)

Scope: Filament multi-select/horizon controls, selection + horizon in
`datamining_runs.parameters` and the `/run` body, and a Laravel cache key that
can no longer serve a previous selection's payload. Python pipeline math is
unchanged (T16 owns it).

### New tests

| File | Coverage |
|---|---|
| `tests/Feature/DataminingForecastSelectionTest.php` | Legacy/selected/horizon cache-key shape; shared Python vectors; selection stored in parameters and forwarded to the job; changing the selection never reuses the cached payload; job sends `menu_ids`/`ingredient_ids`/`horizon_days` and adopts `X-Datamining-Cache-Key`; >10 items, mixed item kinds, and horizon 8 are rejected |
| `tests/Feature/DataminingResourceTest.php` | Prediction/clustering actions forward selection + horizon; clustering list omits the horizon column; 11 items and horizon 8 show form errors and create no run; detail page shows selection/horizon; daily 7-day table and backtest widget render |
| `tests/Unit/DataminingParametersTest.php` | Parameter labels: menu/ingredient counts, legacy runs default to 2 days, out-of-range horizon falls back to 2 |
| `datamining/test_forecast_selection.py` | Cache-key vectors shared with PHP (fixture `datamining/fixtures/cache_key_vectors.json`) |

### Commands and results

| Command | Result |
|---|---|
| `vendor/bin/phpunit -c phpunit.sqlite.xml` on the Datamining feature suite + `PredictionSummaryWidgetTest` + `DataminingParametersTest` | **PASS — 51 tests, 144 assertions** (SQLite in-memory) |
| `docker run -w /app/datamining minepos-datamining:latest python -m unittest test_pipeline_parity test_forecast_selection test_forecast_pipeline` | **PASS — 32 tests** (Python 3.15.1; frozen-dataset parity unchanged) |
| `php -l` / `vendor/bin/pint --test` on every changed PHP file | PASS |
| `profile_pipeline.py --dataset synthetic --menus 15 --days 180 --type prediction --repeat 1` | wall **4.455 s** (warm-up 11.776 s; model share 100%) |
| Direct 15-menu/180-day run, horizon 2 vs 7 | prediction **4.6 s** for 7 days after warm-up (2-day cold run 9.9 s includes Stan compilation); bahan baku **~4.4-4.8 s** either horizon, so a longer horizon adds rows, not another model fit |
