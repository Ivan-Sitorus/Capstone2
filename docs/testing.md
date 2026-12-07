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
| Turso/libSQL contract | `phpunit.turso.xml` | transaksi order/stok/pembayaran di libSQL | nightly/manual; **BLOCKED** bila driver/secret belum ada |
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

# PHP — kontrak Turso (nightly/manual; BLOCKED tanpa secret + driver)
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
| `node` | Node 24, `npm ci`, lint, build (**belum** Vitest/coverage) |
| `e2e` | Playwright; PR Chromium, nightly Chromium + Firefox + WebKit |
| `python` | Python 3.15.1, import check, pydocstyle D100, pytest parity |
| `security` | Composer audit, npm audit high+, pip-audit, Gitleaks, Semgrep |
| `turso` | nightly/manual; hanya berjalan bila secret + extension + driver tersedia; jika tidak, **BLOCKED** |
| `container-scan` | manual; build image + Trivy |

Gate merge: job non-nightly harus hijau. Job Turso yang BLOCKED tidak boleh
dilaporkan sebagai PASS. Container scan manual bukan pengganti scan rilis.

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
| Turso/libSQL | `phpunit.turso.xml` | nightly/manual, **BLOCKED** saat ini |
| Android SQLite | test yang sama dengan SQLite; device test terpisah | APK belum ada |

Migrasi diuji sebagai **23 create-only + additive**. Test migrasi harus
menolak data-writing migration, SQL driver lama, dan schema drift. Detail:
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

Hasil A5a: 26 file / 231 test, total lines **79,83%**, branches **70,22%**.
Ini evidence task A5a, bukan klaim suite penuh atau CI.

### Backend

Belum ada PCOV/Xdebug di lingkungan audit dan belum ada `<coverage>` threshold
di konfigurasi PHPUnit. Target coverage critical-path backend **belum
terverifikasi**; jangan mengklaim persentase backend sampai alat dan artifact
tersedia.

## 6. Runtime dan performa

- Budget suite penuh: **900 detik**.
- Baseline A4 (1.051,7 s) melewati budget; angka itu bukan hasil suite current.
- A6 menurunkan test export 590k → 50k baris dan wall time 142,2 s → 16,4 s
  untuk single test, tetapi **full suite tidak dijalankan ulang**.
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

Status guard per 2026-12-08: `tools/check-tests.sh` masih melaporkan 6
pelanggaran (1 placeholder, 5 skip tanpa issue) dan
`tools/check-legacy-names.sh` masih exit 1. Keduanya harus hijau sebelum gate
G9; dokumentasi ini tidak memperbaikinya.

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
| Suite PHP penuh | **TIDAK DIKLAIM** | A4 tidak memiliki JUnit current; A6 tidak menjalankan full suite |
| `phpunit.xml` SQLite file | Tersedia | butuh `database/testing.sqlite` |
| `phpunit.memory.xml` | Tersedia | testsuite Unit + Feature yang sama |
| Turso contract | **BLOCKED** | driver/secret belum ada |
| Vitest/RTL | 231 test, 79,83% lines | A5a; threshold aktif; belum job CI |
| Playwright | Tersedia | butuh app berjalan + data uji; bukan bukti run terbaru |
| k6 | Tersedia | manual/terpisah; belum job CI |
| Security scans | Tersedia di CI | hasil terbaru lihat artefak CI |
| `check-tests` / `check-legacy-names` | **GAGAL** | 6 stale-test + ratusan nama legacy per 2026-12-08 |
| `check-docs` | OK | dijalankan 2026-12-08 untuk docs A7 |
| APK/device test | **BLOCKED** | belum ada build Android |

Untuk deployment, lihat [`docs/deployment/`](deployment/README.md). Untuk
database, lihat [`docs/database-portability.md`](database-portability.md).
Untuk strategi test, lihat
[`docs/architecture/testing.md`](architecture/testing.md).
