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
| Migration contract | PHPUnit `tests/Feature/Migrations` | 29 migrasi = 23 create-only + 6 additive, portability | Setiap PR |
| Turso/libSQL | `phpunit.turso.xml` | Transaksi/order/stok/pembayaran di libSQL | Nightly/manual; driver vendor + patch terpasang; butuh secret Turso; belum ada bukti PASS |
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
  `libsql`. Driver vendor + patch sudah terpasang; tanpa
  `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN` suite tidak dijalankan dan bukan PASS.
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

## 6. Kondisi terukur per 2026-12-31

Angka berikut berasal dari evidence lokal di operator machine (gitignored),
bukan dari run baru dokumen ini.

| Item | Hasil | Sumber |
|---|---|---|
| Vitest | **390 test di 34 file** (latest `4c2486fd`, 58.87s; parallel final run 81.08s historical; typecheck pass; mencakup identity server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard, penolakan cache invalid/corrupt/empty-phone, validasi checkout nama + phone valid, trim helper, hydration/sync Identity/Menu/Cart/History/Layout, `customerSession`, QRIS defer/upload/back/skip, bottom-only receipt nav, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, filter status server-side, `Pagination` DS, loading guard; sebelumnya 367/34 di `490eea64` 50.42s historis, frontend lane prior run 58.39s historical/parallel, 333/32 di `af876b6e` 67.66s historis, 74.24s di `1a26a4af`, 328/32 di `452ba01e` historis, 323/32 di `757de2e4` historis, 317/33 di `0afef8de` historis, 313/33 di `6819403b` historis, dan 299/32 pada 2026-12-15 historis); eslint/stylelint/prettier lulus per lane (hanya warning file ignored pre-existing); peringatan stderr React `preserveScroll` pre-existing/non-failing; coverage terakhir `b7bb07b9`: lines 79.83%, design system 100% | acceptance §4.1; `npx vitest run`; `.omo/evidence/ux/customer-session-lowfix/vitest.log`, `summary.md`; previous `.omo/evidence/final-suite-customer-session/vitest.log`, `summary.md`, `.omo/evidence/ux/customer-session-frontend/summary.md`; previous `.omo/evidence/ux/qris-defer-lowfix/vitest.log`, `summary.md`, `.omo/evidence/ux/qris-defer-submit-frontend/summary.md`, `.omo/evidence/ux/receipt-bottom-back/summary.md`, `.omo/evidence/final-suite-qris-defer/vitest.log`, `typecheck.log`; historical `.omo/evidence/final-suite-uuid-fixes/vitest.log`, `.omo/evidence/ux/review-fix-frontend/summary.md`, `.omo/evidence/ux/uuid-unify-frontend/summary.md`, `.omo/evidence/final-suite-batch2-low/vitest.log` |
| Vitest threshold | Aktif (total 60, DS 80, lib 90, store 90) | A5a |
| Export perf test | 16.4 s (dari 142.2 s) | A6 (riwayat) |
| Full suite PHP (lokal terbaru) | **1728 test / 21345 assertion / 0 failure / 0 error / 6 skipped** (memory at `4c2486fd` 06:27.829, memory 232.50 MB; final file-DB clean rerun alone at `4c2486fd` 05:17.365, memory 232.50 MB; run paralel sempat transient `AndroidBootstrapTest` 500, tidak terulang; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted customer 69 test / 741 assertion, 13 test phone/invalid-session baru | `4c2486fd`; acceptance §4.1; `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/` |
| Full suite PHP (previous lokal final, historis) | 1715 test / 21207 assertion / 0 failure / 0 error / 6 skipped (memory at `490eea64` 06:15.446, memory 230.50 MB; final file-DB at `490eea64` 06:19.664, memory 230.50 MB, berjalan saat spec Playwright uncommitted, backend unchanged; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted identity 48 test / 404 assertion, customer/order/payment/receipt 263/2815 | `490eea64`; acceptance §4.1; `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`; `.omo/evidence/final-suite-customer-session/` |
| Full suite PHP (previous lokal final, historis) | 1697 test / 20990 assertion / 0 failure / 0 error / 6 skipped (memory at `af876b6e` 04:29.898, memory 230.50 MB; file-DB terakhir di `70b0f382` 12:02.052, 1697/20989, historis/sebelumnya; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted `QrisProofUploadTest` 11 test / 78 assertion | `af876b6e`; acceptance §4.1; `.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `summary.md` |
| Full suite PHP (previous lokal final, historis) | 1697 test / 20989 assertion / 0 failure / 0 error / 6 skipped (memory at `4d566515` 05:21.203, memory 230.50 MB; final file-DB at `70b0f382` 12:02.052, memory 230.50 MB, paralel dengan Playwright; commit setelahnya JS/spec/docs only; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted QRIS/Owner 280 test / 3044 assertion | `70b0f382`/`4d566515`; acceptance §4.1; `.omo/evidence/final-suite-qris-defer/phpunit.out`, `junit.xml`; `.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log` |
| Full suite PHP (previous lokal final, historis) | 1690 test / 20832 assertion / 0 failure / 0 error / 6 skipped (memory at `3dad9df7` 04:44.708, memory 230.50 MB; file-DB belum dijalankan ulang setelah `3dad9df7`; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted seeding PHPUnit 20 test / 346 assertion / 0 failure / 0 error / 0 skipped (3 run; external env leak 5/128), `SecretsEnvMatrixTest` 8 test / 2284 assertion OK | `3dad9df7`; acceptance §4.1; `.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log`, `summary.md` |
| Full suite PHP (previous lokal final, historis) | 1688 test / 20784 assertion / 0 failure / 0 error / 6 skipped (memory at `54499965` 04:20.540, memory 230.50 MB; file-DB belum dijalankan ulang setelah `54499965`; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`; targeted seeding PHPUnit 18 test / 314 assertion / 0 failure / 0 error / 0 skipped | `54499965`; acceptance §4.1; `.omo/evidence/ux/demo-password-constant/phpunit-memory.log`, `summary.md` |
| Full suite PHP (previous lokal final, historis) | 1686 test / 20724 assertion / 0 failure / 0 error / 6 skipped (memory at `c92ff373` 05:47.382, file-DB at `c92ff373` 07:28.716 saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`; memory 228.50 MB; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `c92ff373`; acceptance §4.1; `.omo/evidence/final-suite-uuid-fixes/`; `.omo/evidence/ux/review-fix-backend/summary.md` |
| Full suite PHP (previous lokal final, historis) | 1684 test / 20642 assertion / 0 failure / 0 error / 6 skipped (file-DB at `757de2e4` 05:35.029, memory 230.50 MB; full memory suite at `4f782c77` ±5m03s; PHP 8.4.27 Debian); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `757de2e4`/`4f782c77`; acceptance §4.1; `.omo/evidence/final-suite-uuid/`; `.omo/evidence/ux/uuid-unify-backend/summary.md` |
| Full suite PHP (previous lokal final, historis) | 1674 test / 20148 assertion / 0 failure / 0 error / 6 skipped, 06:16.911 (PHP 8.4.27 Debian, memory 228.50 MB); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `0afef8de`; acceptance §4.1; `.omo/evidence/final-suite-batch2-low/` |
| Full suite PHP (previous lokal final, historis) | 1674 test / 20148 assertion / 0 failure / 0 error / 6 skipped, 10:08.255 (PHP 8.4.27 Debian, memory 230.50 MB); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `6819403b`; acceptance §4.1; `.omo/evidence/final-suite-batch2/` |
| Full suite PHP (previous lokal, historis) | 1667 test / 20069 assertion / 0 failure / 0 error / 6 skipped, 04:21.285 (PHP 8.4.27 Debian, memory 230.50 MB); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `1af814f9`; acceptance §4.1; `.omo/evidence/final-suite-debian-4/` |
| Full suite PHP (previous lokal, historis) | 1663 test / 20025 assertion / 0 failure / 0 error / 6 skipped, 06:26.618 (PHP 8.4.27 Debian, memory 228.50 MB); 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1` | `47cc7266`; acceptance §4.1; `.omo/evidence/final-suite-debian-2/` |
| Full suite PHP (historis) | 1614 test / 18999 assertion / 0 failure / 0 error / 19 skipped, 12:44.708 | `a19552f0`; acceptance §4.1; `.omo/evidence/final-suite/` |
| Playwright (lokal terakhir) | **116 passed / 0 failed / 0 skipped** Chromium di `4c2486fd` (**8.3m** final rerun clean; run paralel pertama 115/116 karena satu timeout screenshot visual 5000ms dengan baseline byte-identical, rerun final 116/116 0 flaky; targeted subset 9 passed; no spec/baseline changes); termasuk 2 regresi identity server-canonical (returning customer via Identity; cache-only sync di Riwayat; order lama muncul tanpa POST order baru) + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; axe 0 critical / 0 serious (32 skenario visual; 29 moderate); console errors kosong; CSS budget 20,540 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB); build succeeded | `4c2486fd`; acceptance §4.1; `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` |
| Playwright (previous lokal final, historis) | 116 passed / 0 failed / 0 skipped Chromium di `4391f76e` (5.7m), termasuk 2 regresi identity server-canonical (returning customer via Identity; cache-only sync di Riwayat; order lama muncul tanpa POST order baru) + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; 7 spec Playwright berubah; tidak ada baseline berubah (`visual diff` kosong); axe 0 critical / 0 serious (32 skenario visual; 29 moderate); console errors kosong; CSS budget 20,540 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB) | `4391f76e`; acceptance §4.1; `.omo/evidence/ux/playwright-customer-session/summary.md`, `full-chromium.log` |
| Playwright (previous lokal final, historis) | 114 passed / 0 failed / 0 skipped Chromium di `67f3921a` (7.7m), termasuk regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; spec berubah `e2e-critical.spec.ts` + `customer-menu-ux.spec.ts`; tidak ada baseline berubah (`public-receipt` 4/4 byte-identical); axe 0 critical / 0 serious (32 skenario visual; 29 moderate); console errors kosong; CSS budget 20,540 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB); build manifest `Show-CiBElHJ6.js`, CSS `app-BpA7Ysuo.css` | `67f3921a`; acceptance §4.1; `.omo/evidence/ux/playwright-qris-defer/summary.md`, `full-chromium-final.log` |
| Playwright (previous lokal final, historis) | 114 passed / 0 failed / 0 skipped Chromium di `987b0b7b` (366.19 s / 6.1m); e2e-critical 8/8 dalam full run; spec `customer-menu-ux.spec.ts` +11 baris (computed margin-bottom 4px, gap nama→harga 3.5–4.5px pada 360px, tinggi ≤100px); baseline berubah tepat 1: `customer-cart-360.png`; axe 0 critical / 0 serious (32 skenario visual); console errors kosong; CSS budget 20,602 B gzip (20.12 KB / 120 KB total; 20.12 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB) | `987b0b7b`; acceptance §4.1; `.omo/evidence/ux/playwright-review-fixes/` |
| Playwright (previous lokal final, historis) | 114 passed / 0 failed / 0 skipped Chromium di `757de2e4` (340 s / 5.6m); e2e-critical 8/8 (QRIS-first → halaman unggah → halaman terpadu pemilik → Kembali ke Riwayat → riwayat filter server); 8 baseline `customer-cart-{360,768,1024,1440}.png` dan `public-receipt-{360,768,1024,1440}.png` disegarkan; axe 0 critical / 0 serious (32 skenario visual); CSS budget 20,601 B gzip (20.12 KB / 120 KB total; 20.12 KB / 60 KB per route) | `757de2e4`; acceptance §4.1; `.omo/evidence/ux/playwright-final-unify/` |
| Playwright (previous lokal final, historis) | 114 passed / 0 failed / 0 skipped Chromium di `0afef8de` (~415 s / 6.9m); no spec/baseline changes; axe 0 critical / 0 serious (32 skenario visual); CSS budget 20,544 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route); e2e-critical alur QRIS/pembayaran terpadu lulus (termasuk guard disabled-during-navigation) | `0afef8de`; acceptance §4.1; `.omo/evidence/ux/playwright-batch2-final/` |
| Playwright (previous lokal final, historis) | 114 passed / 0 failed / 0 skipped Chromium di `6819403b` (~490 s / 8.1m); axe 0 critical / 0 serious (32 skenario visual); CSS budget 20,573 B gzip; 8 baseline disegarkan; e2e-critical diadaptasi ke alur status QRIS terpadu; test baru cart mobile/urutan harga, stabilitas kartu menu coarse, fallback meja sesi, perataan header Riwayat/Tentang, struk publik | `6819403b`; acceptance §4.1; `.omo/evidence/ux/playwright-batch2/` |
| Playwright (historis) | 107/107 Chromium di `d09e9103`; 107/107 di `201e01ed`; 105/105 di `a19552f0`; axe 0 critical/0 serious; e2e-critical 8/8 isolated port 8010 | `d09e9103`, `201e01ed`, `a19552f0`; acceptance §4.1 |
| Runtime budget | 900 s; suite lokal terbaru 387,829 s (06:27.829 memory `4c2486fd`) / final file-DB clean rerun 317,365 s (05:17.365 `4c2486fd`); sebelumnya lokal 375,446 s (06:15.446 memory `490eea64`, historis) / final file-DB 379,664 s (06:19.664 `490eea64`, historis); sebelumnya lokal 269,898 s (04:29.898 memory `af876b6e`, historis); sebelumnya lokal 321,203 s (05:21.203 memory `4d566515`) / final file-DB 722,052 s (12:02.052 `70b0f382`, paralel dengan Playwright, historis); sebelumnya lokal 284,708 s (04:44.708 memory `3dad9df7`, historis); sebelumnya lokal 260,540 s (04:20.540 memory `54499965`, historis); sebelumnya lokal terakhir 448,716 s (07:28.716 file-DB `c92ff373`) / 347,382 s (05:47.382 memory `c92ff373`, historis); sebelumnya lokal ±303 s (5m03s memory, `4f782c77`), 376,911 s (06:16.911) di `0afef8de`, 608,255 s (10:08.255) di `6819403b` dan 261,285 s (04:21.285) di `1af814f9`; historis 386,618 s (06:26.618) di `47cc7266` dan 764,708 s di `a19552f0` | acceptance §4.1 |
| Turso contract | Driver vendor + patch terpasang; belum ada bukti PASS kontrak remote | `phpunit.turso.xml`; butuh secret Turso |
| Backend coverage | Gate CI tersedia (PCOV, 80% critical path); angka aktual lihat artefak CI | `.github/workflows/ci.yml`; `tools/coverage/README.md` |
| Architecture test | Belum menjadi gate CI | A1/A4 |
| Guards (`check-tests`, `check-docs`, `check-migrations`, `tools/turso/check-install.sh`) | OK (exit 0); at `4c2486fd`: `check-tests` OK, `check-migrations` OK 29 migrations = 23 baseline + 6 additive, 0 data-writing, 0 legacy names, `check-docs` OK pre-docs-sync 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; `turso/check-install` exit 0; docs sync 2026-12-31 di `4c2486fd`: 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked | `4c2486fd`: `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/`; previous at `490eea64`: `.omo/evidence/final-suite-customer-session/summary.md`, `guard-*.log`, docs sync di `4391f76e` 453 inline paths; previous at `af876b6e`: 450 inline paths pre-docs dan 455 inline paths docs sync (`.omo/evidence/ux/qris-defer-lowfix/summary.md`); previous docs sync 2026-12-31 di `67f3921a`: 450 inline paths (`.omo/evidence/ux/docs-qris-defer/summary.md`); pre-docs-sync `70b0f382`: 454 inline paths (`.omo/evidence/final-suite-qris-defer/guard-*.log`); previous docs sync 2026-12-31 pada `3dad9df7` (454 inline paths) dan `54499965` (452 inline paths); sebelumnya 2026-12-17 pada `987b0b7b`: 439 inline paths pre-docs-sync dan 448 setelah docs sync (`.omo/evidence/final-suite-uuid-fixes/guard-*.log`, `.omo/evidence/ux/docs-review-fixes/summary.md`); historical `.omo/evidence/ux/docs-final/summary.md` dan `.omo/evidence/final-suite-batch2-low/check-*.log` |
| `tools/check-legacy-names.sh` | Gagal: exit 1, masih ada hit nama legacy | pemeriksaan 2026-12-15 |
| Android device test | Release APK terverifikasi di SM-T225; status **WAIVED — testing only** | deployment/android.md; acceptance |
| Demo seeder | 90 hari × 12 order/hari (default), lewat use case aplikasi dengan lifecycle `draft → submitted → pending → ...`; `DemoScenarioTest` memverifikasi submitted tunai/QRIS baru yang dipin dekat `runNow` bertahan dari reaper + request menu; akun demo password konstan `password` kecuali `DEMO_PASSWORD`, local/testing-only, `ProductionSeeder` tetap wajib `MINE_OWNER_PASSWORD`; `3dad9df7` menambah isolasi env `DEMO_PASSWORD` dan fallback standalone `DemoCafeSeeder`; `042de1b3` menambah `DEMO_PASSWORD=""` force di `phpunit.coverage.xml` (test-only); audit 0 High / 1 Medium (M11 factory-only) | `a3548832`, `79671eee`, `54499965`, `3dad9df7`, `042de1b3`; acceptance §12 |

## 7. Gap yang diketahui

- Full-suite JUnit terbaru (`4c2486fd`, `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`,
  `.omo/evidence/ux/customer-session-lowfix/summary.md`,
  `.omo/evidence/final-suite-customer-session-lows-rerun/`) dan sebelumnya
  (`490eea64`, `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`,
  `.omo/evidence/final-suite-customer-session/`; `af876b6e`,
  `.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `summary.md`;
  `70b0f382`/`4d566515`, `.omo/evidence/final-suite-qris-defer/phpunit.out`,
  `junit.xml`, `.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`;
  `3dad9df7`, `.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log`;
  `54499965`, `.omo/evidence/ux/demo-password-constant/phpunit-memory.log`;
  `c92ff373`, `.omo/evidence/final-suite-uuid-fixes/` dan
  `.omo/evidence/ux/review-fix-backend/summary.md`), sebelumnya lokal
  (`757de2e4`/`4f782c77`, `0afef8de`, `6819403b`, `1af814f9`, `47cc7266`), dan
  historis (`a19552f0`) ada di operator machine dan gitignored; clean clone
  hanya bisa menjalankan ulang perintahnya, bukan membaca log asli.
- Full suite lokal terbaru memory 06:27.829 / final file-DB clean rerun
  05:17.365 (`4c2486fd`, run paralel sempat transient `AndroidBootstrapTest`
  500 yang tidak terulang); sebelumnya lokal memory 06:15.446 / final file-DB
  06:19.664 (`490eea64`, historis); sebelumnya lokal memory 04:29.898
  (`af876b6e`, historis);
  sebelumnya lokal memory 05:21.203 (`4d566515`) / final file-DB 12:02.052
  (`70b0f382`, paralel dengan Playwright, historis); sebelumnya lokal 04:44.708
  memory (`3dad9df7`, historis); file-DB 07:28.716 (`c92ff373`, diukur saat
  CSS-only `452ba01e` mendarat di tengah run, historis); sebelumnya lokal
  04:20.540 memory (`54499965`, historis) dan 05:47.382 memory (`c92ff373`,
  historis); sebelumnya lokal 05:35.029/±5m03s
  (`757de2e4`/`4f782c77`), 06:16.911, 10:08.255, 04:21.285, dan 06:26.618, dan
  historis 12:44.708 berada di bawah budget 900 s, tetapi durasi bisa berubah;
  ukur ulang setelah perubahan besar.
- `phpunit.memory.xml` menjalankan suite yang sama, sehingga CI menjalankan
  dua suite penuh pada PHP 8.4.
- Belum ada job Vitest/coverage di CI; threshold hanya berlaku saat perintah
  dijalankan lokal.
- Belum ada architecture test yang menjadi gate CI untuk menolak pelanggaran
  layering.
- Coverage backend diukur oleh job CI `backend-coverage` (PCOV, 80% untuk
  Actions/Services/Support/Controllers); angka aktual tidak diclaim di dokumen
  ini.
- Kontrak Turso remote belum punya bukti PASS; Android device test sudah
  dijalankan untuk release APK tetapi kiosk/DPC, production keystore, dan
  lost-device procedure belum ada (WAIVED — testing only).
- Empat guard (`check-tests`, `check-docs`, `check-migrations`, `turso/check-install`) sudah hijau per 2026-12-31 di `4c2486fd` (pre-docs-sync `check-docs` 453 inline paths; docs sync `453` inline paths); sebelumnya `490eea64`/docs sync `4391f76e` (453 inline paths), `af876b6e`, `70b0f382`, docs sync `67f3921a`, `3dad9df7`, `54499965`, dan 2026-12-17 di `987b0b7b`; `check-legacy-names` masih exit 1.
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
