# Testing guide

Dokumen ini adalah acuan perintah testing, gate merge/release, dan lokasi
evidence. Strategi lintas lapisan ada di
[`docs/architecture/testing.md`](architecture/testing.md). Status default:
**jangan mengklaim PASS tanpa perintah yang dijalankan dan artefak yang
disimpan.**

## 1. Test pyramid

| Layer | Tooling | Scope | Kapan |
|---|---|---|---|
| Unit PHP | PHPUnit `tests/Unit` | logika murni, dialect, payload, policy, helper | setiap PR |
| Feature/integration | PHPUnit `tests/Feature` | HTTP, database SQLite, auth, stok, order, piutang | setiap PR |
| SQLite contract | `phpunit.xml` (file, WAL) | PRAGMA, transaksi, migrasi, perilaku file nyata | setiap PR |
| SQLite memory | `phpunit.memory.xml` | testsuite Unit + Feature yang sama tanpa WAL | setiap PR (PHP 8.4) |
| Turso/libSQL contract | `phpunit.turso.xml` | transaksi order/stok/pembayaran di libSQL | nightly/manual; driver libSQL vendor + patch terpasang; butuh secret Turso; belum ada bukti PASS |
| Unit/component JS | Vitest + Testing Library | design system, layout, halaman, helper, store | lokal/PR target |
| Browser E2E | Playwright | smoke, visual, CSS budget, cutover TS, alur kasir/customer | PR Chromium; nightly semua browser |
| Load | k6 | latency/error budget | manual/terpisah; belum job CI |
| Security | Composer/npm/pip audit, Gitleaks, Semgrep, Trivy | CVE, secret, SAST, image | PR/manual |
| Docs | `tools/check-docs.sh` | link/path, istilah DB lama, indeks docs | setiap PR |

Tidak ada matrix database lain. Runtime hanya SQLite (file/memory) dan
libSQL/Turso. Jangan menambah job atau test yang mengasumsikan engine lain.

## 2. Perintah

```bash
# PHP — default file-backed SQLite (butuh database/testing.sqlite)
touch database/testing.sqlite
php artisan test
php artisan test --filter=Order

# PHP — runner in-memory (testsuite Unit + Feature yang sama)
vendor/bin/phpunit -c phpunit.memory.xml

# PHP — kontrak Turso (nightly/manual; driver vendor terpasang; butuh secret Turso)
vendor/bin/phpunit -c phpunit.turso.xml

# Composer scripts
composer test          # config:clear + artisan test
composer lint          # pint --test
composer lint:fix      # pint

# Frontend
npm run lint
npm run typecheck
npm run test:unit
npm run test:coverage
npm run build
npm run format:check
npm run stylelint

# E2E (butuh app berjalan; PLAYWRIGHT_BASE_URL untuk override)
npm run test:e2e
PLAYWRIGHT_WEB_SERVER=1 npm run test:e2e

# Python data mining (stateless, tanpa koneksi database)
PYTHONPATH=datamining/src:. python -m pytest datamining -q
pydocstyle --select=D100 datamining/src

# Load
k6 run -e BASE_URL=http://localhost:8080 k6/cashier/smoke.js
k6 run -e BASE_URL=http://localhost:8080 k6/customer/smoke.js

# Repository guards
bash tools/check-legacy-names.sh
bash tools/check-tests.sh
bash tools/check-docs.sh
bash tools/check-migrations.sh
bash tools/turso/check-install.sh
```

Test default `phpunit.xml` memakai `database/testing.sqlite` dan PRAGMA WAL,
busy timeout 5000, synchronous NORMAL, transaction IMMEDIATE. File database
tidak di-commit; buat dengan `touch` sebelum suite.

`phpunit.sqlite.xml` adalah alias legacy untuk `phpunit.memory.xml`. Perintah
baru memakai `phpunit.memory.xml`.

## 3. CI

`.github/workflows/ci.yml` menjalankan:

| Job | Isi |
|---|---|
| `php-sqlite` | PHP 8.4 dan 8.5, file-backed SQLite + suite memory, JUnit artifact |
| `static` | legacy-name guard, stale-test guard, `composer validate`, Pint, PHPStan core |
| `docs` | `bash tools/check-docs.sh` |
| `backend-coverage` | PCOV, `phpunit.coverage.xml`, gate 80% critical path |
| `node` | Node 24, `npm ci`, lint, build (**belum** Vitest/coverage) |
| `e2e` | Playwright; PR Chromium, nightly Chromium + Firefox + WebKit |
| `python` | Python 3.15.1, import check, pydocstyle D100, pytest parity |
| `security` | Composer audit, npm audit high+, pip-audit, Gitleaks, Semgrep |
| `turso` | nightly/manual; driver libSQL vendor + patch terpasang; berjalan bila `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN` tersedia; tanpa itu bukan PASS |
| `container-scan` | manual; build image + Trivy |

Gate merge: job non-nightly harus hijau. Job Turso yang tidak menjalankan
kontrak (tanpa secret) bukan PASS dan tidak boleh dilaporkan sebagai PASS.
Container scan manual bukan pengganti scan rilis.

Gap CI saat ini:

- Vitest dan coverage frontend belum menjadi job CI, sehingga threshold
  `vitest.config.ts` baru menegakkan regresi saat dijalankan lokal.
- `phpunit.memory.xml` menjalankan Unit + Feature yang sama; ini bukan subset
  selektif, sehingga CI menjalankan dua suite penuh pada PHP 8.4.
- Job E2E menggunakan retries 1 di CI; flake belum diukur dengan retries 0.
- k6 dan race test belum memiliki job CI; keduanya masih target gate manual.

## 4. Database matrix

| Target | Config | Status |
|---|---|---|
| SQLite file | `phpunit.xml` | default, PR |
| SQLite memory | `phpunit.memory.xml` | PR PHP 8.4; testsuite sama |
| Turso/libSQL | `phpunit.turso.xml` | nightly/manual; driver vendor + patch terpasang; butuh secret Turso; belum ada bukti PASS |
| Android SQLite | test yang sama dengan SQLite; device test terpisah | release APK terverifikasi di SM-T225; status **WAIVED — testing only** |

Migrasi diuji sebagai **29 total = 23 create-only + 6 additive**, 0 data-writing,
0 legacy names (`check-migrations` exit 0). Test migrasi harus menolak
data-writing migration, SQL driver lama, dan schema drift. `create_orders_table`
tidak lagi membuat `receipt_token`; additive `2026_12_07_000002` memakai
`public_id` `string(36)` (UUID v4). Database existing sebelum batch single-UUID
wajib reset penuh `migrate:fresh --seed` (tanpa data migration/legacy). Detail:
[`docs/migrations-baseline.md`](migrations-baseline.md).

## 5. Coverage

### Frontend

Threshold aktif di `vitest.config.ts`:

| Scope | Lines |
|---|---:|
| Total `resources/js` | 60% |
| Design system `Components/ui/ds` | 80% |
| `lib` | 90% |
| Customer store | 90% |

Suite Vitest saat ini: **390 test di 34 file** (latest `4c2486fd`, 58.87s;
parallel final run 81.08s historical; typecheck pass; mencakup identity
server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard,
penolakan cache invalid/corrupt/empty-phone, validasi checkout nama + phone
valid, trim helper, hydration/sync Identity/Menu/Cart/History/Layout,
`customerSession` helpers, QRIS defer/upload/back/skip, bottom-only receipt
nav, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke
kasir setelah Anda menyelesaikan langkah pembayaran.`, `Receipt/Show`
publik/pemilik, `Payment/Choose` flag QRIS, filter status riwayat server-side,
`Pagination` DS, loading guard; sebelumnya 367/34 di `490eea64` 50.42s
historis, frontend lane prior run 58.39s historical/parallel, 333/32 di
`af876b6e` 67.66s historis, 74.24s di `1a26a4af`, 328/32 di `452ba01e`
historis, 323/32 di `757de2e4` historis, 317/33 di `0afef8de` historis,
313/33 di `6819403b` historis, dan 299/32 pada 2026-12-15 historis);
eslint/stylelint/prettier lulus per lane (hanya warning file ignored
pre-existing), dan peringatan stderr React `preserveScroll` sudah ada
sebelumnya (non-failing). Coverage terakhir terukur di `b7bb07b9`: total
lines **79,83%** dan design-system lines **100%** (belum diukur ulang setelah
gelombang ini). Angka ini evidence lokal di operator machine (gitignored),
bukan job CI.

### Backend

Gate coverage backend ada di `phpunit.coverage.xml` dan
`tools/coverage/check-coverage.php` (job CI `backend-coverage` memakai PCOV):
line coverage minimal **80%** untuk `app/Actions`, `app/Services`,
`app/Support`, dan `app/Http/Controllers`. Dokumen ini tidak mengklaim
persentase aktual; lihat artefak CI/evidence A5b.

## 6. Runtime dan performa

- Budget suite penuh: **900 detik**. Suite penuh lokal terbaru tercatat
  (2026-12-31, Debian PHP 8.4.27): **1728 test / 21345 assertion / 0 failure /
  0 error / 6 skipped** (semua
  `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
  `RUN_RACE_TESTS=1`): memory at `4c2486fd` **06:27.829** (387,829 s), memory
  232.50 MB; final file-DB clean rerun alone at `4c2486fd` **05:17.365**
  (317,365 s), memory 232.50 MB (run paralel pada HEAD yang sama sempat
  transient `AndroidBootstrapTest` 500 dan tidak terulang di isolasi/clean
  rerun; hasil clean rerun yang dicatat); targeted customer **69 test / 741
  assertion**, 13 test phone/invalid-session baru. Evidence lokal
  `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`,
  `.omo/evidence/ux/customer-session-lowfix/summary.md`, dan
  `.omo/evidence/final-suite-customer-session-lows-rerun/` (gitignored).
  Pengukuran lokal sebelumnya `490eea64` (historis): 1715 test / 21207
  assertion / 6 skipped, memory **06:15.446** (375,446 s), final file-DB
  **06:19.664** (379,664 s), memory 230.50 MB, berjalan saat spec Playwright
  uncommitted (backend unchanged)
  (`.omo/evidence/ux/customer-session-backend/phpunit-memory.log`,
  `.omo/evidence/final-suite-customer-session/`); `af876b6e` (historis): 1697
  test / 20990 assertion / 6 skipped, memory **04:29.898** (269,898 s), memory
  230.50 MB (`.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`);
  `4d566515`/`70b0f382` (historis): 1697 test / 20989 assertion / 6 skipped,
  memory **05:21.203** (321,203 s), final file-DB **12:02.052** (722,052 s),
  memory 230.50 MB
  (`.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`,
  `.omo/evidence/final-suite-qris-defer/phpunit.out`); `3dad9df7` (historis):
  1690 test / 20832 assertion / 6 skipped, memory **04:44.708** (284,708 s),
  memory 230.50 MB
  (`.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log`);
  `54499965` (historis): 1688 test / 20784 assertion / 6 skipped, memory
  **04:20.540** (260,540 s), memory 230.50 MB
  (`.omo/evidence/ux/demo-password-constant/phpunit-memory.log`); `c92ff373`
  (historis): 1686 test / 20724 assertion / 6 skipped, memory **05:47.382**
  (347,382 s), file-DB **07:28.716** (448,716 s; diukur saat CSS-only
  `452ba01e` mendarat di tengah run, dengan Vitest/typecheck di `452ba01e`),
  memory 228.50 MB (`.omo/evidence/final-suite-uuid-fixes/`,
  `.omo/evidence/ux/review-fix-backend/summary.md`); `757de2e4`/`4f782c77`
  (historis): 1684 test / 20642 assertion / 6 skipped, file-DB **05:35.029**
  (memory 230.50 MB), memory suite ±5m03s (`.omo/evidence/final-suite-uuid/`,
  `.omo/evidence/ux/uuid-unify-backend/summary.md`); `0afef8de` (historis):
  **06:16.911** (376,911 s) untuk 1674 test / 20148 assertion / 6 skipped,
  memory 228.50 MB (`.omo/evidence/final-suite-batch2-low/`, historis);
  `6819403b` (historis): **10:08.255** (608,255 s) untuk 1674 test / 20148
  assertion / 6 skipped, memory 230.50 MB
  (`.omo/evidence/final-suite-batch2/`, historis); `1af814f9` (historis):
  **04:21.285** (261,285 s) untuk 1667 test / 20069 assertion / 6 skipped,
  memory 230.50 MB (`.omo/evidence/final-suite-debian-4/`, historis);
  `47cc7266` (historis): **06:26.618** (386,618 s) untuk 1663 test / 20025
  assertion / 6 skipped, memory 228.50 MB
  (`.omo/evidence/final-suite-debian-2/`, historis). Hasil historis `a19552f0`
  tetap **12:44.708** (764,708 s) untuk 1614 test / 18999 assertion / 0 failure
  / 0 error / 19 skipped (`.omo/evidence/final-suite/`, historis).
- Baseline A4 (1.051,7 s) dan A6 (test export 590k → 50k baris, 142,2 s →
  16,4 s) adalah riwayat; full suite historis tercatat dijalankan ulang di
  `a19552f0`, pengukuran lokal sebelumnya di `47cc7266`, `1af814f9`,
  `6819403b`, dan `0afef8de`, sebelumnya lokal final di `757de2e4`/`4f782c77`,
  sebelumnya final lokal di `c92ff373`, sebelumnya lokal di `54499965`,
  `3dad9df7`, `4d566515`/`70b0f382`, `af876b6e` (memory), dan `490eea64`
  (memory dan final file-DB), dan pengukuran lokal terbaru di `4c2486fd`
  (memory dan final file-DB).
- Test tunggal tidak boleh >60 s tanpa waiver/perf group.
- `SeedCorrectnessTest` pernah menggantung; watchdog/time limit belum menjadi
  jaminan.
- Playwright `timeout` 45 s per test; `expect` 5 s.

## 7. Evidence

Simpan artefak per task di `.omo/evidence/<task>/`:

- `phpunit-*.xml` (JUnit), coverage HTML/JSON
- `vitest-*`/coverage JSON
- `pytest.xml`
- Playwright report/trace/screenshot
- k6 JSON/log
- `semgrep.sarif`, `trivy-results.sarif`, `gitleaks.json`
- checksum/manifest backup dan catatan RPO/RTO

Setiap ringkasan gate harus menyebut PASS/FAIL, perintah, versi runtime, dan
path artefak. Jangan menulis “full suite PASS” tanpa file JUnit yang sesuai.
Hasil test pra-modernisasi diarsipkan di
[`docs/archive/testing-history.md`](archive/testing-history.md); angka di sana
bukan bukti current.

Evidence task arsitektur/test terbaru:

- `.omo/evidence/A1/` — audit arsitektur dan kualitas test.
- `.omo/evidence/A4/` — audit test, runtime, coverage frontend awal.
- `.omo/evidence/A5a/` — coverage Vitest dan threshold.
- `.omo/evidence/A6/` — runtime export test.
- `.omo/evidence/A7/` — ringkasan dokumentasi arsitektur/ADR.

## 8. Kebijakan test usang

- Tidak ada `assertTrue(true)` atau assertion placeholder.
- Tidak ada `markTestSkipped` (atau `skip`/`skipTest` Python) tanpa issue ID
  dan tanggal kedaluwarsa di komentar, mis.
  `// issue: #123 expires: 2026-12-31`.
- Hapus test untuk fitur yang dihapus; jangan skip.
- Jangan menghapus test gagal agar CI hijau. Perbaiki kode atau ubah ekspektasi
  bila perubahan perilaku disengaja.
- Jangan menguji nama kelas atau cache key internal kecuali itu kontrak.
- Coverage jalur kritis (order, piutang, stok, QRIS) tidak boleh turun setelah
  test dihapus; ganti dengan cakupan perilaku.
- `tools/check-tests.sh` menegakkan aturan placeholder/skip.
- `tools/check-legacy-names.sh` menolak nama versi/temporal di path aplikasi.

Status guard 2026-12-31 di `4c2486fd`: `check-tests` OK, `check-docs` OK
pre-docs-sync (60 active docs, 374 links, 0 broken, 453 inline paths; 105
template keys, 9 sensitive keys, 0 undocumented, 113 security env keys
checked), `check-migrations` OK (29 migrations = 23 baseline + 6 additive, 0
data-writing, 0 legacy names), `turso/check-install` exit 0; docs sync
2026-12-31 di `4c2486fd`: `check-docs` 60 active docs, 374 links, 0 broken,
453 inline paths; 105 template keys, 9 sensitive keys, 0
undocumented, 113 security env keys checked; evidence
`.omo/evidence/ux/customer-session-lowfix/summary.md`. Sebelumnya status
guard/docs sync 2026-12-31 di `490eea64`/`4391f76e`: `check-tests` OK,
`check-docs` OK 60 active docs, 374 links, 0 broken, 455 inline paths
pre-docs-sync, 453 inline paths setelah docs sync; 105 template keys, 9
sensitive keys, 0 undocumented, 113 security env keys checked; evidence
`.omo/evidence/final-suite-customer-session/summary.md`. Sebelumnya docs sync
2026-12-31 di `af876b6e`: `check-docs` 60 active docs, 374 links, 0 broken, 455
inline paths; evidence `.omo/evidence/ux/qris-defer-lowfix/summary.md`.
Sebelumnya docs sync 2026-12-31 di `67f3921a`: `check-docs` 60 active docs, 374
links, 0 broken, 450 inline paths; 105 template keys, 9 sensitive keys, 0
undocumented, 113 security env keys checked; evidence
`.omo/evidence/ux/docs-qris-defer/summary.md`. Sebelumnya pre-docs-sync di
`70b0f382` keempat guard (`tools/check-tests.sh`, `tools/check-docs.sh`,
`tools/check-migrations.sh`, `tools/turso/check-install.sh`) exit 0
(`check-docs`: 60 active docs, 374 links, 0 broken, 454 inline paths; 105
template keys, 9 sensitive keys, 0 undocumented, 113 security env keys
checked; `check-migrations`: 29 migrations = 23 baseline + 6 additive, 0
data-writing, 0 legacy names; evidence
`.omo/evidence/final-suite-qris-defer/guard-*.log`). Sebelumnya docs sync
2026-12-31 di `3dad9df7`: `check-docs` 60 active docs, 374 links, 0 broken, 454
inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security
env keys checked. Sebelumnya docs sync 2026-12-31 di `54499965`: `check-docs`
60 active docs, 374 links, 0 broken, 452 inline paths. Sebelumnya 2026-12-17 di
`987b0b7b` (pre-docs-sync): keempat guard exit 0 (evidence
`.omo/evidence/final-suite-uuid-fixes/guard-*.log`; `check-docs` pre-docs-sync:
60 active docs, 374 links, 0 broken, 439 inline paths; `check-migrations`: 29
migrations = 23 baseline + 6 additive, 0 data-writing, 0 legacy names). Docs
sync re-run 2026-12-17: `bash tools/check-docs.sh` exit 0 (60 active docs, 374
links, 0 broken, 448 inline paths), dicatat di
`.omo/evidence/ux/docs-review-fixes/summary.md`. Historical evidence
`.omo/evidence/final-suite-batch2-low/`, `.omo/evidence/ux/docs-final/summary.md`.
`tools/check-legacy-names.sh` masih exit 1 (masih ada hit nama legacy,
pemeriksaan 2026-12-15); ini pekerjaan terpisah dan tidak diklaim hijau.

## 9. Gate rilis

| Gate | Memblokir | Isi |
|---|---|---|
| PR | merge | Pint, PHPStan core, ESLint, PHPUnit SQLite file+memory, pytest parity, pydocstyle, build, audit, Gitleaks, Semgrep, docs guard |
| Nightly | rilis | Turso contract (bila tersedia), Playwright semua browser, k6 smoke/load, race tests (target gate; k6/race belum job CI) |
| Weekly | rilis | k6 stress/spike, review dependency, flake audit |
| Release | deploy | semua gate + Trivy image + evidence |
| Post-deploy | keputusan rollback | health, login, order, piutang, export, struk, cache, backup |

Temuan P0/P1 memblokir rilis. Test flaky boleh dikarantina maksimal 7 hari dan
tidak boleh dihapus. ADR dan dokumen arsitektur final juga menjadi bagian gate
G9.

## 10. Status saat ini

| Item | Status | Catatan |
|---|---|---|
| Suite PHP penuh | **TERUKUR (lokal terbaru)** | 2026-12-31: **1728 test / 21345 assertion / 0 failure / 0 error / 6 skipped** (memory at `4c2486fd` 06:27.829 (387,829 s), memory 232.50 MB; final file-DB clean rerun alone at `4c2486fd` 05:17.365 (317,365 s), memory 232.50 MB; run paralel sempat transient `AndroidBootstrapTest` 500, tidak terulang; PHP 8.4.27 Debian; 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`); targeted customer 69 test / 741 assertion, 13 test phone/invalid-session baru; evidence `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/` (lokal operator, gitignored). Sebelumnya lokal `490eea64` (historis): 1715 test / 21207 assertion / 6 skipped, memory 06:15.446, final file-DB 06:19.664, memory 230.50 MB; targeted identity 48/404, targeted customer/order/payment/receipt 263/2815; evidence `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`, `.omo/evidence/final-suite-customer-session/`. Sebelumnya lokal `af876b6e` (historis): 1697 test / 20990 assertion / 6 skipped, memory 04:29.898, memory 230.50 MB; targeted `QrisProofUploadTest` 11/78 (`.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`). Sebelumnya lokal `4d566515`/`70b0f382` (historis): 1697 test / 20989 assertion / 6 skipped, memory 05:21.203, final file-DB 12:02.052, memory 230.50 MB; targeted QRIS/Owner 280/3044 (`.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`, `.omo/evidence/final-suite-qris-defer/phpunit.out`). Sebelumnya lokal `3dad9df7` (historis): 1690 test / 20832 assertion / 6 skipped, memory 04:44.708, memory 230.50 MB; targeted seeding 20/346, `SecretsEnvMatrixTest` 8/2284 (`.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log`). Sebelumnya lokal `54499965` (historis): 1688 test / 20784 assertion / 6 skipped, memory 04:20.540, memory 230.50 MB, file-DB tidak dijalankan ulang; targeted seeding 18 test / 314 assertion (`.omo/evidence/ux/demo-password-constant/phpunit-memory.log`). Sebelumnya lokal `c92ff373` (historis): 1686 test / 20724 assertion / 6 skipped, memory 05:47.382, file-DB 07:28.716 saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`; memory 228.50 MB (`.omo/evidence/final-suite-uuid-fixes/`, `.omo/evidence/ux/review-fix-backend/summary.md`). Sebelumnya lokal `757de2e4`/`4f782c77` (historis): 1684 test / 20642 assertion / 6 skipped, file-DB 05:35.029, memory 230.50 MB, memory suite ±5m03s (`.omo/evidence/final-suite-uuid/`, `.omo/evidence/ux/uuid-unify-backend/summary.md`). Sebelumnya lokal `0afef8de` (historis): 1674 test / 20148 assertion / 6 skipped, 06:16.911, memory 228.50 MB (`.omo/evidence/final-suite-batch2-low/`). Sebelumnya lokal `6819403b` (historis): 1674 test / 20148 assertion / 6 skipped, 10:08.255, memory 230.50 MB (`.omo/evidence/final-suite-batch2/`). Sebelumnya lokal `1af814f9` (historis): 1667 test / 20069 assertion / 6 skipped, 04:21.285, memory 230.50 MB (`.omo/evidence/final-suite-debian-4/`). Sebelumnya lokal `47cc7266`: 1663 test / 20025 assertion / 6 skipped, 06:26.618, memory 228.50 MB (`.omo/evidence/final-suite-debian-2/`, historis). Historis `a19552f0`: 1614 test / 18999 assertion / 0 failure / 0 error / 19 skipped, 12:44.708 (`.omo/evidence/final-suite/`). Bukan klaim rilis |
| `phpunit.xml` SQLite file | Tersedia | butuh `database/testing.sqlite` |
| `phpunit.memory.xml` | Tersedia | testsuite Unit + Feature yang sama |
| Turso contract | Belum ada bukti PASS kontrak remote | `phpunit.turso.xml` ada; driver libSQL vendor + patch terpasang; butuh `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN` |
| Vitest/RTL | **390 test di 34 file** (latest `4c2486fd`, 58.87s; parallel final run 81.08s historical; typecheck pass; mencakup identity server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard, penolakan cache invalid/corrupt/empty-phone, validasi checkout nama + phone valid, trim helper, hydration/sync Identity/Menu/Cart/History/Layout, `customerSession`, QRIS defer/upload/back/skip, bottom-only receipt nav, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, `Receipt/Show` publik/pemilik, `Payment/Choose` flag QRIS, filter status server-side, `Pagination` DS, loading guard; sebelumnya 367/34 di `490eea64` 50.42s historis, frontend lane prior run 58.39s historical/parallel, 333/32 di `af876b6e` 67.66s historis, 74.24s di `1a26a4af`, 328/32 di `452ba01e` historis, 323/32 di `757de2e4` historis, 317/33 di `0afef8de` historis, 313/33 di `6819403b` historis, dan 299/32 historis); eslint/stylelint/prettier lulus per lane (hanya warning file ignored pre-existing); peringatan stderr React `preserveScroll` pre-existing/non-failing; coverage terakhir `b7bb07b9`: 79,83% lines, design system 100% | `npx vitest run`; `.omo/evidence/ux/customer-session-lowfix/vitest.log`, `summary.md`; previous `.omo/evidence/final-suite-customer-session/vitest.log`, `summary.md`, `.omo/evidence/ux/customer-session-frontend/summary.md`; previous `.omo/evidence/ux/qris-defer-lowfix/vitest.log`, `summary.md`, `.omo/evidence/ux/qris-defer-submit-frontend/summary.md`, `.omo/evidence/ux/receipt-bottom-back/summary.md`, `.omo/evidence/final-suite-qris-defer/vitest.log`, `typecheck.log`; historical `.omo/evidence/final-suite-uuid-fixes/vitest.log`, `.omo/evidence/ux/review-fix-frontend/summary.md`, `.omo/evidence/ux/uuid-unify-frontend/summary.md`, `.omo/evidence/final-suite-batch2-low/vitest.log`; coverage evidence `.omo/evidence/P10-01/vitest.log`; threshold aktif; belum job CI |
| Playwright | Lokal terakhir: **116 passed / 0 failed / 0 skipped** Chromium di `4c2486fd` (**8.3m** final rerun clean; run paralel pertama 115/116 karena satu timeout screenshot visual 5000ms dengan baseline byte-identical, rerun final 116/116 0 flaky; targeted subset 9 passed; no spec/baseline changes), termasuk 2 regresi identity server-canonical (returning customer via Identity; cache-only sync di Riwayat; order lama muncul tanpa POST order baru) + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; axe 0 critical / 0 serious (32 skenario visual; 29 moderate), console errors kosong, CSS budget 20,540 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB); build succeeded; evidence `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml`. Previous lokal `4391f76e` (historis): 116/116 (5.7m), 2 regresi identity server-canonical, 7 spec berubah, CSS 20,540 B gzip, tanpa baseline berubah; evidence `.omo/evidence/ux/playwright-customer-session/summary.md`, `full-chromium.log`. Previous lokal `67f3921a` (historis): 114/114 (7.7m), QRIS defer-upload/back ke Choose + bottom-only receipt nav, CSS 20,540 B gzip. Previous lokal `987b0b7b` (historis): 114/114 (366.19 s / 6.1m), e2e-critical 8/8 dalam full run, baseline berubah tepat 1 `customer-cart-360.png`, axe 0 critical / 0 serious (32 skenario visual), console errors kosong, CSS budget 20,602 B gzip; evidence `.omo/evidence/ux/playwright-review-fixes/`. Previous lokal `757de2e4` (historis): 114/114 (340 s / 5.6m), e2e-critical 8/8 (QRIS-first → halaman unggah → halaman terpadu pemilik → riwayat filter server), 8 baseline `customer-cart-{360,768,1024,1440}.png` dan `public-receipt-{360,768,1024,1440}.png` disegarkan, axe 0 critical / 0 serious (32 skenario visual), CSS budget 20,601 B gzip; evidence `.omo/evidence/ux/playwright-final-unify/`. Previous lokal `0afef8de` (historis): 114/114 (~415 s / 6.9m), no spec/baseline changes, CSS budget 20,544 B gzip, e2e-critical alur QRIS/pembayaran terpadu lulus; evidence `.omo/evidence/ux/playwright-batch2-final/`. Historis `6819403b`: 114/114 (~490 s / 8.1m), CSS budget 20,573 B gzip, 8 baseline disegarkan, e2e-critical diadaptasi ke alur status QRIS terpadu; evidence `.omo/evidence/ux/playwright-batch2/`. Historis: 107/107 di `d09e9103` dan `201e01ed`, 105/105 di `a19552f0`; e2e-critical 8/8 terisolasi di `127.0.0.1:8010` dengan `database/playwright-critical.sqlite` | `PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium`; PR Chromium, nightly semua browser |
| k6 | Tersedia | manual/terpisah; belum job CI |
| Security scans | Tersedia di CI | hasil terbaru lihat artefak CI |
| `check-tests` / `check-docs` / `check-migrations` | OK (exit 0) | dijalankan 2026-12-31 pada `4c2486fd`: `check-tests` OK, `check-migrations` OK 29 migrations = 23 baseline + 6 additive, 0 data-writing, 0 legacy names, `check-docs` OK pre-docs-sync 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; `tools/turso/check-install.sh` exit 0; docs sync 2026-12-31 di `4c2486fd`: `check-docs` 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; evidence `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/`. Sebelumnya 2026-12-31 pada `490eea64`: `check-tests`/`check-migrations` OK, `check-docs` pre-docs-sync 455 inline paths, `turso/check-install` exit 0, docs sync di `4391f76e` 453 inline paths; evidence `.omo/evidence/final-suite-customer-session/summary.md`, `guard-*.log`. Sebelumnya 2026-12-31 pada `af876b6e`: `check-docs` 60 active docs, 374 links, 0 broken, 450 inline paths pre-docs dan 455 inline paths docs sync; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; evidence `.omo/evidence/ux/qris-defer-lowfix/summary.md`. Sebelumnya docs sync 2026-12-31 di `67f3921a`: `check-docs` 60 active docs, 374 links, 0 broken, 450 inline paths; evidence `.omo/evidence/ux/docs-qris-defer/summary.md`. Sebelumnya 2026-12-31 pada `70b0f382` (pre-docs-sync): keempat guard exit 0; `check-docs` 60 active docs, 374 links, 0 broken, 454 inline paths; evidence `.omo/evidence/final-suite-qris-defer/guard-*.log`. Sebelumnya docs sync 2026-12-31 pada `3dad9df7`: `check-docs` 60 active docs, 374 links, 0 broken, 454 inline paths. Sebelumnya docs sync 2026-12-31 pada `54499965`: `check-docs` 60 active docs, 374 links, 0 broken, 452 inline paths. Sebelumnya 2026-12-17 pada `987b0b7b` (pre-docs-sync): `check-docs` 60 active docs, 374 links, 0 broken, 439 inline paths; evidence `.omo/evidence/final-suite-uuid-fixes/guard-*.log`; docs sync re-run 2026-12-17: `check-docs` 60 active docs, 374 links, 0 broken, 448 inline paths, `.omo/evidence/ux/docs-review-fixes/summary.md` |
| `check-legacy-names` | **GAGAL** (exit 1) | masih ada hit nama legacy per 2026-12-15 |
| APK/device test | **WAIVED — testing only** | release APK terverifikasi di SM-T225 (16 KB aligned); kiosk/DPC, production keystore, lost-device procedure belum ada |
| Demo seeder | 90 hari × 12 order/hari (default) | dijalankan lewat use case aplikasi dengan lifecycle `draft → submitted → pending → ...` (`a3548832`, `79671eee`); UUID v4 deterministik lewat `Str::createUuidsUsing(fn () => $this->nextUuid())`; audit **0 High / 1 Medium** (M11 factory-only); akun demo (`admin@minepos.com`, `kasir@minepos.com`, `siti@minepos.com`, `budi@minepos.com`) memakai password konstan `password` kecuali `DEMO_PASSWORD` diatur saat seeding; demo seeders local/testing-only; `ProductionSeeder` tetap wajib `MINE_OWNER_PASSWORD` dan menolak default; `gc_collect_cycles()` sebelum RNG seeding `DemoCafeSeeder` menjaga replay RNG deterministik; `3dad9df7` menambah isolasi `DEMO_PASSWORD` di `$_SERVER`/`$_ENV`/`putenv`, force-empty di semua varian phpunit xml, fallback standalone `DemoCafeSeeder` (default + override) dengan source guard no `Str::password`, dan `.env.example` `DEMO_PASSWORD=` (kosong = `password`); `042de1b3` menambah `DEMO_PASSWORD=""` force di `phpunit.coverage.xml` (test-only); evidence lokal `.omo/evidence/ux/seed-audit/report.md` |

Untuk deployment, lihat [`docs/deployment/`](deployment/README.md). Untuk
database, lihat [`docs/database-portability.md`](database-portability.md).
Untuk strategi test, lihat
[`docs/architecture/testing.md`](architecture/testing.md).
