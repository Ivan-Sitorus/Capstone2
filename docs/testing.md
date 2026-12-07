# Testing guide

Dokumen ini adalah acuan testing MinePOS, gate merge/release, dan lokasi
evidence. Status default: **jangan mengklaim PASS tanpa perintah yang dijalankan
dan artefak yang disimpan.**

## 1. Test pyramid

| Layer | Tooling | Scope | Kapan |
|---|---|---|---|
| Unit | PHPUnit `tests/Unit` | logika murni, dialect, payload, policy | setiap PR |
| Feature/integration | PHPUnit `tests/Feature` | HTTP, database SQLite, auth, stok, order | setiap PR |
| SQLite contract | `phpunit.xml` (file, WAL) | PRAGMA, transaksi, migrasi, perilaku file nyata | setiap PR |
| SQLite memory | `phpunit.memory.xml` | subset cepat tanpa WAL | setiap PR (PHP 8.4) |
| Turso/libSQL contract | `phpunit.turso.xml` | transaksi order/stok/pembayaran di libSQL | nightly/manual; **BLOCKED** bila driver/secret belum ada |
| Browser smoke | Playwright | login, halaman kasir/pelanggan, responsive | nightly/manual |
| Load | k6 | latency/error budget | nightly/mingguan |
| Security | Composer/npm/pip audit, Gitleaks, Semgrep, Trivy | CVE, secret, SAST, image | PR/manual |

Tidak ada matrix database lain. Runtime hanya SQLite (file/memory) dan
libSQL/Turso. Jangan menambah job atau test yang mengasumsikan engine lain.

## 2. Perintah

```bash
# PHP — default file-backed SQLite (butuh database/testing.sqlite)
touch database/testing.sqlite
php artisan test
php artisan test --filter=Order

# PHP — subset in-memory cepat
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
npm run build
npm run format:check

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
| `php-sqlite` | PHP 8.4 dan 8.5, file-backed SQLite + subset memory, JUnit artifact |
| `static` | legacy-name guard, stale-test guard, `composer validate`, Pint, PHPStan core |
| `node` | Node 24, `npm ci`, lint, build |
| `python` | Python 3.15.1, import check, pydocstyle D100, pytest parity |
| `security` | Composer audit, npm audit high+, pip-audit, Gitleaks, Semgrep |
| `turso` | nightly/manual; hanya berjalan bila secret + extension + driver tersedia; jika tidak, **BLOCKED** |
| `container-scan` | manual; build image + Trivy |

Gate merge: job non-nightly harus hijau. Job Turso yang BLOCKED tidak boleh
dilaporkan sebagai PASS. Container scan manual bukan pengganti scan rilis.

## 4. Database matrix

| Target | Config | Status |
|---|---|---|
| SQLite file | `phpunit.xml` | default, PR |
| SQLite memory | `phpunit.memory.xml` | PR PHP 8.4 |
| Turso/libSQL | `phpunit.turso.xml` | nightly/manual, **BLOCKED** saat ini |
| Android SQLite | test yang sama dengan SQLite; device test terpisah | APK belum ada |

Migrasi diuji sebagai **23 create-only + additive**. Test migrasi harus
menolak data-writing migration, SQL driver lama, dan schema drift. Detail:
[`docs/migrations-baseline.md`](migrations-baseline.md).

## 5. Evidence

Simpan artefak per task di `.omo/evidence/<task>/`:

- `phpunit-*.xml` (JUnit), coverage HTML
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

## 6. Kebijakan test usang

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

## 7. Gate rilis

| Gate | Memblokir | Isi |
|---|---|---|
| PR | merge | Pint, PHPStan core, ESLint, PHPUnit SQLite file+memory, pytest parity, pydocstyle, build, audit, Gitleaks, Semgrep |
| Nightly | rilis | Turso contract (bila tersedia), Playwright smoke, k6 smoke/load |
| Weekly | rilis | k6 stress/spike, review dependency |
| Release | deploy | semua gate + Trivy image + evidence |
| Post-deploy | keputusan rollback | health, login, order, piutang, export, struk, cache, backup |

Temuan P0/P1 memblokir rilis. Test flaky boleh dikarantina maksimal 7 hari dan
tidak boleh dihapus.

## 8. Status saat ini

| Item | Status | Catatan |
|---|---|---|
| Suite PHP penuh | **TIDAK DIKLAIM** | P9-01 hanya dokumentasi |
| `phpunit.xml` SQLite file | Tersedia | butuh `database/testing.sqlite` |
| `phpunit.memory.xml` | Tersedia | subset cepat |
| Turso contract | **BLOCKED** | driver/secret belum ada |
| Playwright/k6 | Tersedia | butuh app berjalan + data uji |
| Security scans | Tersedia di CI | hasil terbaru lihat artefak CI |
| APK/device test | **BLOCKED** | belum ada build Android |

Untuk deployment, lihat [`docs/deployment/`](deployment/README.md). Untuk
database, lihat [`docs/database-portability.md`](database-portability.md).
