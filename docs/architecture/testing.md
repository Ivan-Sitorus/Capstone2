# Strategi testing

Dokumen ini menjelaskan strategi test lintas backend, frontend, database,
browser, dan data mining. Perintah operasional dan gate rilis ada di
[`docs/testing.md`](../testing.md). Tidak ada klaim PASS tanpa perintah yang
dijalankan dan artefak yang disimpan.

## 1. Lapisan test

| Lapisan | Tool | Cakupan | Frekuensi |
|---|---|---|---|
| Unit PHP | PHPUnit `tests/Unit` | Dialect, payload, policy, helper murni | Setiap PR |
| Feature PHP | PHPUnit `tests/Feature` | HTTP, auth, order, stok, piutang, export | Setiap PR |
| SQLite file | `phpunit.xml` | PRAGMA, WAL, transaksi, migrasi pada file nyata | Setiap PR |
| SQLite memory | `phpunit.memory.xml` | Suite yang sama tanpa file/WAL | PR PHP 8.4 |
| Migration contract | PHPUnit `tests/Feature/Migrations` | 23 create-only + additive, portability | Setiap PR |
| Turso/libSQL | `phpunit.turso.xml` | Transaksi/order/stok/pembayaran di libSQL | Nightly/manual, **BLOCKED** |
| Unit/component JS | Vitest + Testing Library | Design system, layout, halaman, helper, store | Lokal/PR target |
| Browser E2E | Playwright | Smoke, visual, CSS budget, cutover TS, alur kasir/customer | PR Chromium; nightly semua browser |
| Python mining | pytest | Kontrak stateless, payload v2 parity, keamanan API | Setiap PR |
| Load | k6 | Latency/error budget kasir/customer | Manual/terpisah; belum job CI |
| Security | Composer/npm/pip audit, Gitleaks, Semgrep, Trivy | CVE, secret, SAST, image | PR/manual |
| Docs | `tools/check-docs.sh` | Link/path, istilah DB lama, indeks docs | Setiap PR |

Tidak ada matrix database lain. Runtime hanya keluarga SQLite
(`sqlite`/`libsql`).

## 2. Kepemilikan test

| Area | Pemilik | Tanggung jawab |
|---|---|---|
| Action/Service/Model | Backend | Unit + feature behavior, transaksi, invariant |
| Controller/route | Backend | Status, validasi, otorisasi, response |
| Profil/capability | Backend + QA | Matrix, route gate, cut Android, fail closed |
| Design system/halaman | Frontend | Vitest/RTL, interaksi, guard |
| E2E/visual | Frontend + QA | Playwright, baseline, CSS budget |
| Migrasi/dialect | DB Engineer | Create-only, additive, portability |
| Turso contract | DB Engineer + DevOps | Driver, secret, transaksi remote |
| Data mining | Data Mining | Payload v2, stateless, parity |
| Gate rilis | QA + Tech Lead | Evidence, flaky audit, runtime budget |

## 3. Aturan test

- Test harus menguji perilaku, bukan nama kelas/cache key internal kecuali
  itu kontrak.
- Tidak ada `assertTrue(true)` atau assertion placeholder.
- Tidak ada skip tanpa issue ID dan tanggal kedaluwarsa.
- Jangan menghapus test gagal agar CI hijau; perbaiki kode atau ubah ekspektasi
  bila perubahan perilaku disengaja.
- Test yang bergantung pada proses/env harus berjalan di proses terpisah.
- Race test opt-in (`RUN_RACE_TESTS=1`) harus dijalankan nightly, bukan
  diabaikan.
- Test performa harus memiliki batas waktu dan tidak menjadi bagian yang
  membuat suite melewati runtime budget.
- Evidence disimpan per task di `.omo/evidence/<task>/`; ringkasan wajib
  menyebut perintah, runtime, dan path artefak.

## 4. Kontrak database

- Default `phpunit.xml` memakai `database/testing.sqlite` dengan WAL, busy
  timeout 5000, synchronous NORMAL, transaction IMMEDIATE.
- `phpunit.memory.xml` memakai `:memory:` dan menjalankan testsuite Unit +
  Feature yang sama; ini bukan subset selektif.
- `phpunit.turso.xml` menjalankan feature order/stok/pembayaran terhadap
  `libsql`. Tanpa driver + secret, hasilnya **BLOCKED**, bukan PASS.
- Migration test harus menolak data-writing migration, SQL driver lama, dan
  schema drift.
- Test SQLite tidak boleh dipakai sebagai bukti perilaku libSQL.

## 5. Frontend dan browser

- Vitest + jsdom + Testing Library untuk komponen dan helper.
- Coverage threshold di `vitest.config.ts`:
  - total lines >= 60%,
  - design system >= 80%,
  - `resources/js/lib` >= 90%,
  - customer store >= 90%.
- Playwright memakai `PLAYWRIGHT_WEB_SERVER=1` untuk `migrate:fresh --seed`
  pada database E2E sekali pakai dan `php artisan serve`.
- PR menjalankan Chromium; nightly menjalankan Chromium, Firefox, dan WebKit.
- Visual regression memakai `maxDiffPixelRatio` 1%; baseline harus direview.
- CSS budget test menjaga ukuran CSS tetap terkendali.

## 6. Kondisi terukur per 2026-12-08

Angka berikut berasal dari evidence task, bukan dari run baru dokumen ini.

| Item | Hasil | Sumber |
|---|---|---|
| Vitest | 26 file / 231 test; lines 79.83%, branches 70.22% | A5a |
| Vitest threshold | Aktif (total 60, DS 80, lib 90, store 90) | A5a |
| Export perf test | 16.4 s (dari 142.2 s) | A6 |
| Full suite PHP | **TIDAK DIKLAIM**; snapshot A4 belum punya JUnit current | A4 |
| Runtime budget | 900 s; baseline A4 1.051,7 s melewati budget | A4 |
| Turso contract | **BLOCKED** | A4/CI |
| Backend coverage | Tidak terukur (tanpa PCOV/Xdebug) | A4 |
| Architecture test | Belum menjadi gate CI | A1/A4 |
| `tools/check-tests.sh` | Gagal: 6 pelanggaran (placeholder/skip tanpa issue) | pemeriksaan 2026-12-08 |
| `tools/check-legacy-names.sh` | Gagal: exit 1, ratusan hit nama legacy | pemeriksaan 2026-12-08 |
| Android device test | **BLOCKED** (belum ada APK) | deployment |
| Playwright run | Tersedia; bukan bukti run terbaru | konfigurasi |

## 7. Gap yang diketahui

- Tidak ada full-suite JUnit pada HEAD saat A4; jangan memakai baseline lama
  sebagai gate current.
- Runtime suite masih berisiko melewati budget 900 s; A6 hanya memperbaiki
  test export, bukan seluruh suite.
- `phpunit.memory.xml` menjalankan suite yang sama, sehingga CI menjalankan
  dua suite penuh pada PHP 8.4.
- Belum ada job Vitest/coverage di CI; threshold hanya berlaku saat perintah
  dijalankan lokal.
- Belum ada architecture test yang menjadi gate CI untuk menolak pelanggaran
  layering.
- Coverage backend belum dapat diukur; target critical-path belum diverifikasi.
- Turso contract dan Android device test belum berjalan.
- Guard test dan legacy name masih merah; perbaikan test bukan bagian task
  dokumentasi ini.
- Playwright flake belum diukur dengan retries 0 selama beberapa run.
- k6 dan race test belum menjadi job CI; keduanya masih dijalankan manual.
- Duplikasi test dan shared SQLite isolation masih menjadi risiko (lihat
  evidence A4).

## 8. Evidence

- `.omo/evidence/A1/` — audit arsitektur/test.
- `.omo/evidence/A4/` — audit kualitas test, runtime, coverage frontend awal.
- `.omo/evidence/A5a/` — coverage Vitest dan threshold.
- `.omo/evidence/A6/` — runtime export test.
- `.omo/evidence/A7/` — ringkasan dokumentasi arsitektur/ADR.

Evidence tidak boleh memuat secret atau data pelanggan.

## 9. Referensi

- [`docs/testing.md`](../testing.md)
- [ADR-0002: SQLite/Turso](../adr/0002-sqlite-turso-family.md)
- [ADR-0003: B-clean](../adr/0003-b-clean-23-create-only.md)
- [`docs/architecture/database.md`](database.md)
- [`docs/architecture/frontend.md`](frontend.md)
