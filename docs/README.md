# Indeks dokumentasi MinePOS

Dokumen ini adalah indeks utama. Setiap dokumen aktif punya **owner**,
**status**, dan **last_verified**. Status bukan klaim live deploy.

## Legenda status

| Status | Arti |
|---|---|
| `current` | Isi sudah diselaraskan dengan kode/repo pada `last_verified` |
| `draft` | Target/runbook tersedia, belum diverifikasi live |
| `blocked` | Prasyarat kode/akses belum ada; jangan dipakai sebagai klaim PASS |
| `needs-review` | Masih aktif tetapi belum diaudit penuh oleh P9-01 |
| `historical` | Diarsipkan; bukan acuan operasional |

`UNVERIFIED LIVE` berarti belum ada deploy/uji live. `[PERLU VERIFIKASI]`
berarti klaim harus dibuktikan sebelum dipakai.

## Dokumen inti

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`docs/README.md`](README.md) | Tech Writer | current | 2026-12-31 | Indeks owner/status/last_verified; docs sync seeder password konstan/hardening env, QRIS deferred submit + bottom-only receipt nav, QRIS deferred-flow review fixes, canonical customer session identity, dan customer session low fixes (valid phone canonical, table mismatch guard, invalid cache/checkout validation, trim sync, exact discount fallback) 2026-12-31 |
| [`README.md`](../README.md) | Tech Writer | current | 2026-12-31 | Fakta stack, 3 profil, quickstart; route `/kasir/dasbor` dan halaman pesanan/struk publik `/pesanan/{public_id}`; cut Android `/pesanan/*`; seed demo lokal/testing memberi 4 akun demo password konstan `password` kecuali `DEMO_PASSWORD`, `ProductionSeeder` tetap wajib `MINE_OWNER_PASSWORD` |
| [`CLAUDE.md`](../CLAUDE.md) | Tech Writer | current | 2026-12-17 | Aturan proyek untuk agen/kontributor; cut Android `/pelanggan/*`, `/api/pesanan*`, `/pesanan/*`; status waiver profil |
| [`architecture.md`](architecture.md) | Tech Lead | current | 2026-12-31 | Ringkasan arsitektur + pintu masuk ADR dan dokumen detail; QRIS deferred submit (Draft sampai upload/skip), receipt navigation bottom-only + label **Kembali ke Riwayat**, QRIS deferred-flow review fixes, canonical customer session identity, dan customer session low fixes (phone valid `isValidPhone`/`hasIdentity`, invalid legacy Identity tanpa loop, exact discount fallback, table mismatch guard, invalid cache/checkout, trim sync); latest PHPUnit 1728/21345 di `4c2486fd` (memory 06:27.829, final file-DB clean rerun 05:17.365, memory 232.50 MB), Vitest 390/34 di `4c2486fd` (58.87s), Playwright 116/116 di `4c2486fd` (8.3m final rerun clean, CSS 20,540 B gzip, tanpa baseline berubah); sebelumnya lokal 1715/21207 di `490eea64` (memory 06:15.446, final file-DB 06:19.664, historis), 1697/20990 di `af876b6e` (memory 04:29.898, historis), 1697/20989 di `4d566515`/`70b0f382`, 1690/20832 di `3dad9df7`, 1688/20784 di `54499965`, 1686/20724 di `c92ff373` (historis), 1684/20642 di `757de2e4`/`4f782c77` (historis), 1674/20148 di `0afef8de` (historis), 1674/20148 di `6819403b` (historis), 1667/20069 di `1af814f9` (historis) |
| [`deployment/README.md`](deployment/README.md) | DevOps | current | 2026-12-17 | Indeks 3 profil; Vercel WAIVED — Hobby smoke only, Android WAIVED — testing only, VPS UNVERIFIED LIVE; catatan reset penuh batch single-UUID |
| [`deployment/vps.md`](deployment/vps.md) | DevOps | draft | 2026-12-17 | Runbook VPS; **UNVERIFIED LIVE**; env `LIMIT_CUSTOMER_HISTORY_PER_PAGE`, fresh reset batch UUID |
| [`deployment/vercel.md`](deployment/vercel.md) | DevOps | draft | 2026-12-17 | Hobby smoke dengan Turso; WAIVED — Hobby smoke only; export/mining sinkron; S3/R2, queue/scheduler, PITR belum; sampel ULID §7–§11 historis; reset penuh batch UUID |
| [`deployment/turso.md`](deployment/turso.md) | DevOps | draft | 2026-12-17 | Runbook operasi Turso: provisioning, rotasi, migrasi rilis, PITR, kuota, insiden; **UNVERIFIED TURSO CLOUD**; fresh reset batch UUID |
| [`deployment/android.md`](deployment/android.md) | Android + Security | draft | 2026-12-17 | WAIVED — testing only; release APK terverifikasi (v2→v3, 16 KB) di SM-T225; cut route `/pesanan/*`, `receipt_token` dihapus, fresh reset; kiosk/DPC, production keystore, lost-device procedure pending |
| [`deployment/datamining-api-security.md`](deployment/datamining-api-security.md) | Security | current | 2026-12-15 | Kontrak FastAPI stateless; mining Vercel sinkron |
| [`database-portability.md`](database-portability.md) | Backend | current | 2026-12-17 | SQLite/libSQL, PRAGMA, dialect; `public_id` UUID v4 36 karakter, `receipt_token` dihapus, fresh reset, driver Turso vendor + patch terpasang |
| [`migrations-baseline.md`](migrations-baseline.md) | DB Engineer | current | 2026-12-17 | B-clean 23 create-only + 6 additive = 29; `create_orders_table` tanpa `receipt_token`, `public_id` UUID 36, fresh reset tanpa data migration/legacy |
| [`backup-restore.md`](backup-restore.md) | DevOps + DB Engineer | draft | 2026-12-15 | RPO/RTO per profil; drill belum live; Turso PITR belum diuji |
| [`testing.md`](testing.md) | QA | current | 2026-12-31 | Perintah, CI, coverage, runtime, evidence, status guard; latest PHPUnit 1728/21345 di `4c2486fd` (6 skipped, memory 06:27.829, final file-DB clean rerun 05:17.365, memory 232.50 MB; run paralel transient 500 tidak terulang), Vitest 390/34 di `4c2486fd` (58.87s), Playwright 116/116 di `4c2486fd` (8.3m final rerun clean, CSS 20,540 B gzip, tanpa baseline berubah); check-docs di `4c2486fd` pre-docs-sync 60 active docs/374 links/453 inline paths dan docs sync 2026-12-31 60 active docs/374 links/453 inline paths, 105 template keys, 9 sensitive keys, 113 security env keys; sebelumnya lokal 1715/21207 di `490eea64` (memory 06:15.446, final file-DB 06:19.664, historis), 1697/20990 di `af876b6e` (memory 04:29.898, historis), 1697/20989 di `4d566515`/`70b0f382`, 1690/20832 di `3dad9df7`, 1688/20784 di `54499965`, 1686/20724 di `c92ff373` (historis), `757de2e4`/`4f782c77` (1684/20642, historis), `0afef8de` (1674/20148, historis), `6819403b` (1674/20148, historis), `1af814f9` (1667/20069, historis), 1663/20025 di `47cc7266` dan 1614/18999 di `a19552f0` historis; Playwright sebelumnya 116/116 di `4391f76e` (5.7m) dan 114/114 di `987b0b7b` (366.19 s, CSS 20,602 B gzip, 1 baseline historis); catatan seed demo password konstan `password` kecuali `DEMO_PASSWORD`, local/testing-only, env isolation/fallback test `3dad9df7`, coverage config `042de1b3` |
| [`acceptance.md`](acceptance.md) | Tech Lead + QA | blocked | 2026-12-31 | Release acceptance record: tabel audit 19 finding putaran 1 + 4 item putaran 2 (§5) + post-acceptance hardening 59 recorded commit (§12); bukti di `.omo/evidence/**` (gitignored, tidak ada di clean clone); 6 waiver eksplisit, 12 open risk; full suite lokal terbaru 1728 test / 21345 assertion (6 skipped, memory 06:27.829 di `4c2486fd`, final file-DB clean rerun 05:17.365, memory 232.50 MB; run paralel transient 500 tidak terulang), Vitest 390/34 di `4c2486fd` (58.87s), Playwright 116/116 di `4c2486fd` (8.3m final rerun clean, CSS 20,540 B gzip, tanpa baseline berubah); sebelumnya lokal 1715/21207 di `490eea64` (historis), 1697/20990 di `af876b6e` (historis), 1697/20989 di `4d566515`/`70b0f382`, 1690/20832 di `3dad9df7`, 1688/20784 di `54499965`, 1686/20724 di `c92ff373` (historis), `757de2e4`/`4f782c77` (1684/20642, historis), `0afef8de` (1674/20148, historis), `6819403b` (1674/20148, historis), `1af814f9` (1667/20069, historis), 1663/20025 di `47cc7266`, historis 1614/18999 di `a19552f0`; QRIS deferred submit + receipt bottom-only + label **Kembali ke Riwayat** + QRIS deferred-flow review fixes + canonical customer session identity + customer session low fixes (valid phone, table mismatch guard, invalid cache/checkout, trim sync, exact discount fallback) (`a0849669`..`4c2486fd`); demo seed local/testing-only password konstan `password` kecuali `DEMO_PASSWORD`, `ProductionSeeder` tetap wajib `MINE_OWNER_PASSWORD`; blok tanda tangan pemilik kosong — bukan klaim rilis |
| [`limit-runbook.md`](limit-runbook.md) | DevOps + Backend | current | 2026-12-15 | Mode degradasi per profil; Vercel queue/scheduler false |
| [`export.md`](export.md) | Backend | current | 2026-12-15 | Export streaming sinkron (path=null, 100k baris, 3/menit), retensi, draft & submitted dikecualikan |
| [`security-hardening.md`](security-hardening.md) | Security | current | 2026-12-07 | Header/CSP/env/container |
| [`security/secrets.md`](security/secrets.md) | Security + Tech Lead | current | 2026-12-31 | Matriks secret, rotasi, least privilege; baris `DEMO_PASSWORD` demo-only/local/testing (override saat seeding, kosong = `password`, bukan secret produksi); bukan rotasi live |
| [`security/threat-model.md`](security/threat-model.md) | Security + Tech Lead | draft | 2026-12-31 | Threat model 3 profil + PII/retensi; kapabilitas publik `public_id` UUID `/pesanan/{uuid}`; payload publik tanpa `phone` pelanggan maupun shared `customer` (hanya `customer.*`); identitas pelanggan server-session kanonik dengan phone valid 10–15 digit (invalid diabaikan/di-null, `has_identity=false`); exact discount fallback; cache invalid/table mismatch guard; history phone valid + `rememberedOrderIds`, `?phone` diabaikan; share WhatsApp/aksi QRIS mengikuti flag; status WAIVED; bukan audit live |
| [`security/risk-acceptance-android.md`](security/risk-acceptance-android.md) | Security + Tech Lead | blocked | 2026-12-09 | accepted-with-conditions — test use only until preconditions met; 12 risiko ACCEPTED (owner, 2026-12-09), berlaku s.d. 2027-06-09; §13.3 unsigned |
| [`security/incident-response.md`](security/incident-response.md) | Security + Tech Lead | draft | 2026-12-15 | Runbook insiden; drill belum |
| [`security/advisories.md`](security/advisories.md) | Security + Backend Lead | current | 2026-12-08 | Audit `b19b08d`: 0 advisory; Filament 5.12.5 dari re-resolve P7-00 (insidental) |
| [`operations/README.md`](operations/README.md) | DevOps + Tech Writer | draft | 2026-12-15 | Indeks operasi/on-call; **UNVERIFIED LIVE** |
| [`operations/runbook.md`](operations/runbook.md) | DevOps + Tech Writer | draft | 2026-12-15 | Health/log/alert/backup/WAL/disk/queue/insiden; statis |
| [`comment-style.md`](comment-style.md) | Backend Lead | needs-review | 2026-12-15 | Contoh lama; konsolidasi menyusul; contoh job diselaraskan ke RunDataMiningJob |
| [`design-system.md`](design-system.md) | Frontend Lead | needs-review | 2026-12-31 | Pure CSS + token; FilterChips, PasswordField, `.ds-pagination*` netral (tanpa `cashier-pagination` di nav; wrapper hanya OrderHistory), hierarki harga/keranjang mobile ringkas satu baris padding vertikal 8px/horizontal 12px + jarak nama→harga 4px (~95.84px diskon qty=2), halaman pesanan/struk terpadu `receipt-page` bottom-only (tanpa `.receipt-page__top`/`__back`; awaiting primary **Kembali ke Riwayat**; secondary Kembali pada rejected/completed; footer/token struk lama dihapus; WhatsApp/aksi QRIS mengikuti flag), stabilitas kartu menu, perataan header Riwayat/Tentang (gutter About di `responsive.css`), top nav tombol, scoping `.cashier-shell`; halaman Identity/Menu/Cart/History hydrate/sync identity server-session kanonik, `sessionStorage` cache/prefill; cache invalid/corrupt/empty-phone/table mismatch ditolak (clear cache+cart, redirect entry tanpa POST/reload), checkout wajib nama + phone valid, trim helper |
| [`design-system-cashier.md`](design-system-cashier.md) | Frontend Lead | needs-review | 2026-12-17 | Modul CSS kasir + login theme; scoping `.cart-item*` di bawah `.cashier-shell`; `Pagination` nav DS netral `.ds-pagination*` langsung di ActiveOrders/Receivables; `.cashier-pagination` wrapper (`__info/__actions/__link`) hanya OrderHistory |
| [`dependency-upgrades.md`](dependency-upgrades.md) | Backend Lead | current | 2026-12-08 | Versi current, upgrade ditunda, rollback |
| [`datamining/runtime-lazy-imports.md`](datamining/runtime-lazy-imports.md) | Data Mining | needs-review | 2026-12-07 (inventory) | Runtime/lazy import Python |

## Dokumen arsitektur

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`architecture/admin-lite.md`](architecture/admin-lite.md) | Filament Engineer + Product | draft | 2026-12-17 | Kontrak fallback admin-lite; ambang 3 GB proposal menunggu sign-off; `public_id` UUID tetap ada, `receipt_token` dihapus |
| [`architecture/profiles.md`](architecture/profiles.md) | Tech Lead + DevOps | current | 2026-12-31 | 3 profil, 13 capability, gate route cut `/pesanan/*` Android, order pelanggan draft/submitted + reaper, QRIS deferred submit (Draft sampai upload/skip), identitas pelanggan server-session kanonik + low fixes (`isValidPhone`/`hasIdentity` phone valid 10–15 digit, invalid legacy Identity tanpa loop, exact discount fallback, history invalid phone null; `customer.identity.submit` tetap 404 di Android), unified page bottom-only + **Kembali ke Riwayat**, flag `qris_proof`/`receipt_whatsapp`, status/gap |
| [`architecture/backend.md`](architecture/backend.md) | Backend Lead | current | 2026-12-31 | Layering Controller→FormRequest→Action→Service→Model, use case order request-free, draft/submitted + penerimaan kasir, QRIS deferred submit (`showChoose` Draft-only, `showQrisUpload` Draft pemilik, `UploadQrisProofAction` Draft upload-and-submit atomik), identitas pelanggan server-session kanonik (`CustomerSession`, `isValidPhone`/`hasIdentity` phone valid 10–15 digit, invalid legacy Identity tanpa loop, `showIdentity` redirect, `submitIdentity` JSON/redirect, shared `customer` hanya `customer.*` + `has_identity=false` untuk phone invalid, exact fallback checkout: nama/phone selalu server; discount payload ditimpa hanya bila `discountAccess() !== null`, fallback payload saat discount null/tanpa identity; history phone valid + `rememberedOrderIds`, invalid phone → null), `public_id` UUID v4 & `receipt_token`/`receipt_footer` dihapus, `Receipt/Show` bottom-only + **Kembali ke Riwayat** + flag `qrisProofEnabled`/`whatsappShareEnabled` (tanpa `phone`/`customer`), filter riwayat server-side, route Indonesia, cache menu v2 & halaman default 50 + fallback meja sesi, ownership, gap |
| [`architecture/frontend.md`](architecture/frontend.md) | Frontend Lead | current | 2026-12-31 | React/Inertia/TS strict, CSS token, QRIS deferred submit, receipt bottom-only tanpa `.receipt-page__top`/`__back`, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, Draft lifespan pilih QRIS/upload/skip, canonical customer identity + low fixes (server session kanonik; `sessionStorage.minepos_customer` cache/prefill; `hasCachedTableMismatch` guard, invalid/corrupt/empty-phone cache rejection, Cart redirect entry/no checkout, `CustomerCartPanel` checkout nama+phone valid, trim helpers, History `hasServerCustomerIdentity`; Identity/Menu/Cart/History hydrate/sync + reload); Vitest 390/34 di `4c2486fd` (58.87s), Playwright 116/116 di `4c2486fd` (8.3m final rerun clean, CSS 20,540 B gzip, tanpa baseline berubah) + previous 367/34 dan 116/116 (`490eea64`/`4391f76e`, historis) + previous 114/114 (`67f3921a`, `987b0b7b`, `757de2e4`, `0afef8de`, `6819403b`, historis) + historis 107/107 (`d09e9103`, `201e01ed`) & 105/105 (`a19552f0`), halaman terpadu publik/pemilik + shared `customer` hanya `customer.*` + flag QRIS/WhatsApp + filter riwayat server-side + `Pagination` `.ds-pagination*` netral, menu 50 default + cache/fast path + snapshot 60 detik, FilterChips, top nav ≥768px, cart mobile 4px + padding 8px/12px |
| [`architecture/database.md`](architecture/database.md) | DB Engineer | current | 2026-12-31 | SQLite/Turso, PRAGMA, 29 migrasi (23+6), `public_id` UUID 36, `receipt_token` dihapus, fresh reset, single-writer, siklus status order/draft/submitted dengan QRIS Draft upload-and-submit/skip, identitas pelanggan di Laravel session (tanpa skema baru; `isValidPhone`/`hasIdentity` phone valid 10–15 digit, invalid legacy Identity tanpa loop, exact discount fallback, history phone valid + remembered IDs, invalid phone → null), halaman terpadu + filter riwayat tanpa perubahan skema, gap |
| [`architecture/security.md`](architecture/security.md) | Security + Tech Lead | current | 2026-12-31 | Trust boundary, auth/session, secret, identitas pelanggan server-session kanonik + low fixes (phone valid 10–15 digit, invalid legacy Identity tanpa loop, exact discount fallback, shared `customer` hanya `customer.*` + `has_identity=false`, `?phone` diabaikan, cache invalid/table mismatch guard, sessionStorage cache/prefill), kapabilitas publik `public_id` `/pesanan/{order}`, payload publik tanpa `phone`/`customer`, share WhatsApp/aksi QRIS mengikuti flag, upload bukti Draft atomik/private disk, Android risk, gap |
| [`architecture/testing.md`](architecture/testing.md) | QA + Tech Lead | current | 2026-12-31 | Strategi test lintas lapisan, ownership, kondisi terukur (latest PHPUnit 1728/21345 di `4c2486fd` memory 06:27.829/final file-DB clean rerun 05:17.365/232.50 MB, run paralel transient 500 tidak terulang; sebelumnya 1715/21207 di `490eea64` memory 06:15.446/final file-DB 06:19.664 historis, 1697/20990 di `af876b6e`, 1697/20989 di `4d566515`/`70b0f382`, 1690/20832 di `3dad9df7` dan 1688/20784 di `54499965` historis; Vitest 390/34 di `4c2486fd` 58.87s (parallel final run 81.08s historical; previous 367/34 di `490eea64` 50.42s historis); Playwright 116/116 di `4c2486fd` 8.3m final rerun clean CSS 20,540 B gzip tanpa baseline berubah (previous 116/116 di `4391f76e` 5.7m historis)), gap |
| [`adr/README.md`](adr/README.md) | Tech Lead | current | 2026-12-15 | Indeks ADR MADR dan aturan keputusan |

## Architecture Decision Records

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`adr/0001-one-codebase-three-profiles.md`](adr/0001-one-codebase-three-profiles.md) | Tech Lead | current | 2026-12-08 | ADR accepted: satu codebase, tiga profil |
| [`adr/0002-sqlite-turso-family.md`](adr/0002-sqlite-turso-family.md) | Tech Lead + DB Engineer | current | 2026-12-15 | ADR accepted: keluarga SQLite + Turso/libSQL |
| [`adr/0003-b-clean-23-create-only.md`](adr/0003-b-clean-23-create-only.md) | Tech Lead + DB Engineer | current | 2026-12-08 | ADR accepted: B-clean 23 create-only + additive |
| [`adr/0004-datamining-payload-v2.md`](adr/0004-datamining-payload-v2.md) | Tech Lead + Data Mining | current | 2026-12-08 | ADR accepted: payload v2 data-only |
| [`adr/0005-typescript-strict.md`](adr/0005-typescript-strict.md) | Frontend Lead + Tech Lead | current | 2026-12-08 | ADR accepted: TypeScript strict |
| [`adr/0006-native-css-tokens.md`](adr/0006-native-css-tokens.md) | Frontend Lead + Tech Lead | current | 2026-12-08 | ADR accepted: CSS native/token; Tailwind hanya Filament |
| [`adr/0007-android-13-no-login-risk.md`](adr/0007-android-13-no-login-risk.md) | Security + Tech Lead | current | 2026-12-15 | ADR accepted: Android 13+ tanpa login (risiko diterima) |
| [`adr/0008-customer-server-only.md`](adr/0008-customer-server-only.md) | Tech Lead + Backend Lead | current | 2026-12-17 | ADR accepted: fitur pelanggan server-only; cut `/pelanggan/*`, `/api/pesanan*`, `/pesanan/{order}` |
| [`adr/0009-filament-whitelist-admin-lite.md`](adr/0009-filament-whitelist-admin-lite.md) | Tech Lead + Filament Engineer | current | 2026-12-08 | ADR accepted: Filament whitelist + admin-lite |
| [`adr/0010-vps-single-writer.md`](adr/0010-vps-single-writer.md) | Tech Lead + DB Engineer | current | 2026-12-15 | ADR accepted: VPS single-writer |
| [`adr/0011-vercel-daemons-turso-blocked.md`](adr/0011-vercel-daemons-turso-blocked.md) | Tech Lead + DevOps | current | 2026-12-15 | ADR accepted (historis); status kini Vercel **WAIVED — Hobby smoke only** |
| [`adr/0012-retention.md`](adr/0012-retention.md) | Product + Security | current | 2026-12-08 | ADR accepted: retensi dan pruning; PII Q11 pending |
| [`adr/0013-turso-driver-php-patches.md`](adr/0013-turso-driver-php-patches.md) | Tech Lead + DB Engineer | current | 2026-12-15 | ADR accepted: driver Turso vendor + patch terpasang (G1 PASS); Vercel **WAIVED — Hobby smoke only** |

## Dokumen fitur

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`about.md`](about.md) | Product | needs-review | 2026-12-07 (inventory) | Halaman tentang kafe |
| [`agentation.md`](agentation.md) | Tooling | needs-review | 2026-12-07 (inventory) | Integrasi agentation |
| [`cafe-profile.md`](cafe-profile.md) | Product | needs-review | 2026-12-17 | Profil kafe; `cafe_whatsapp` dipakai tombol struk bila `whatsappShareEnabled` true |
| [`customer-security.md`](customer-security.md) | Security | needs-review | 2026-12-31 | Keamanan pelanggan; alur order draft/submitted + QRIS deferred submit (Draft upload atomik/skip) + penerimaan kasir/TTL; halaman pesanan/struk terpadu `/pesanan/{order}` publik/pemilik (UUID `public_id`) bottom-only + **Kembali ke Riwayat**, payload tanpa `phone`, share WhatsApp flag `receipt_whatsapp`, route Indonesia; katalog menu 50 default, fallback meja sesi, cache v2, snapshot ID; identitas pelanggan server-session kanonik (`CustomerSession`, `isValidPhone`/`hasIdentity` phone valid 10–15 digit, invalid legacy Identity tanpa loop, shared `customer` hanya `customer.*` + `has_identity=false`, exact discount fallback, `?phone` diabaikan, cache invalid/table mismatch guard, `sessionStorage` cache/prefill) |
| [`discount.md`](discount.md) | Product | needs-review | 2026-12-31 | Diskon; `has_discount_access` server-session kanonik saat checkout dengan aturan fallback persis: identity ada → nama/phone selalu server, discount payload ditimpa hanya bila `discountAccess() !== null` (eksplisit false preserved); identity ada + discount null → payload discount fallback dan di-bind; tanpa identity → payload identity/discount dipakai dan di-bind |
| [`password-reset-recovery.md`](password-reset-recovery.md) | Security | needs-review | 2026-12-15 | Reset/pemulihan akun; queue VPS vs notifyNow Vercel |
| [`qris.md`](qris.md) | Product | needs-review | 2026-12-31 | QRIS manual + deferred submit (Option A): Choose QRIS proof-enabled langsung ke halaman unggah `/pelanggan/pesanan/{order}/pembayaran/qris` dengan order tetap Draft; upload bukti = upload-and-submit atomik Draft→Submitted (TTL reset); skip Draft = `qris-init`; Submitted/Pending upload/resubmit mempertahankan TTL (max 3); flag false = `qris-init` lalu `/pesanan/{order}`; `showChoose` Draft-only, `showQrisUpload` Draft pemilik; halaman terpadu `Receipt/Show` bottom-only + **Kembali ke Riwayat**, tanpa layar sukses terpisah, route Indonesia, flag WhatsApp; review fixes `af876b6e`; verifikasi lokal terbaru 1728/21345 `4c2486fd` (memory 06:27.829, final file-DB clean rerun 05:17.365), Vitest 390/34 `4c2486fd` (58.87s), Playwright 116/116 `4c2486fd` (8.3m final rerun clean) |
| [`receipt.md`](receipt.md) | Product | needs-review | 2026-12-31 | Halaman pesanan/struk terpadu `/pesanan/{order}` publik/pemilik; `public_id` UUID v4, `receipt_token`/`receipt_footer` dihapus; props tanpa `phone`, flag `qrisProofEnabled`/`whatsappShareEnabled`; publik read-only tanpa back/aksi pemilik/polling (opsional share WhatsApp sesuai flag+nomor), pemilik navigasi/aksi bottom-only tanpa `.receipt-page__top`/`__back` (awaiting primary **Kembali ke Riwayat**, secondary Kembali pada rejected/completed, polling 15s, aksi QRIS mengikuti flag, fallback rejected); ownership `isOwner` server-side; catatan luar tetap, WhatsApp kondisional, baris Status selalu, `No. Pesanan` reguler, padding 5px; tanpa shared `customer` di publik; update verifikasi `4c2486fd` (previous `490eea64`/`4391f76e` historical) |
| [`receivables.md`](receivables.md) | Product + Backend | needs-review | 2026-12-15 | Piutang; draft bukan piutang |

## Plan

| Dokumen | Owner | Status | Catatan |
|---|---|---|---|
| [`plan/minepos-sqlite-modernization.md`](plan/minepos-sqlite-modernization.md) | Orchestrator | approved (frozen) | **Jangan diedit** kecuali diminta eksplisit |

## Arsip historis

Dokumen berikut tidak berlaku untuk arsitektur current. Jangan menautkannya
sebagai prosedur aktif. Lihat [`archive/README.md`](archive/README.md).

| Arsip | Digantikan oleh |
|---|---|
| `archive/deployment-lan-vps.md` | `deployment/vps.md` |
| `archive/deployment-lite-sqlite.md` | `deployment/vps.md` |
| `archive/deployment-vercel-legacy.md` | `deployment/vercel.md` |
| `archive/deployment-database-backup-restore.md` | `backup-restore.md` |
| `archive/nativephp-cut-features.md` | `deployment/android.md` |
| `archive/testing-history.md` | `testing.md` |
| `archive/database-portability-three-engines.md` | `database-portability.md` |
| `archive/migrations-baseline-2026-10.md` | `migrations-baseline.md` |
| `archive/backup-restore-2026-10.md` | `backup-restore.md` |
| `archive/limit-runbook-cloud-legacy.md` | `limit-runbook.md` |
| `archive/overhaul-status.md` | tidak ada; sejarah |
| `archive/datamining-optimization-wave3a.md` | `architecture.md` + payload v2 |
| `archive/datamining/*` | `datamining/runtime-lazy-imports.md`; benchmark historis |

## Aturan dokumentasi

1. Satu topik, satu dokumen aktif; jangan menyimpan dua prosedur yang
   bertentangan.
2. Setiap dokumen aktif wajib punya owner/status/`last_verified` di tabel ini.
3. Klaim live hanya dengan bukti deploy/uji; selain itu tulis `UNVERIFIED LIVE`,
   `WAIVED` beserta alasan, atau `BLOCKED` hanya untuk prasyarat yang belum ada.
4. Dokumen historis pindah ke `docs/archive/` dan diberi banner.
5. Jangan menulis jumlah migrasi pra-B-clean atau data migration sebagai current.
6. Jangan mengedit plan yang disetujui dari task dokumentasi.
7. Perintah di dokumen harus dapat dijalankan atau ditandai prasyaratnya.

## Verifikasi dokumentasi

- Inventaris dokumen aktif dan arsip: lengkap di atas; setiap dokumen aktif
  punya owner/status/`last_verified`.
- `bash tools/check-docs.sh` memeriksa link/path relatif, anchor, istilah
  database lama, klaim stack/profil usang, metadata indeks, dan secret
  placeholder. Guard ini berjalan di job CI `docs`.
- Hasil pemeriksaan A7 (2026-12-08): `check-docs: OK`, 0 link rusak, 0
  forbidden database term, 0 stale stack/profile claim. Recon 2026-12-15:
  `bash tools/check-docs.sh` exit 0. Recon 2026-12-17: `bash tools/check-docs.sh`
  exit 0 (60 active docs, 374 links, 0 broken, 448 inline paths; pre-docs-sync
  `987b0b7b`: 439 inline paths). Docs sync 2026-12-31 at `54499965`:
  `bash tools/check-docs.sh` exit 0 (60 active docs, 374 links, 0 broken, 452
  inline paths). Docs sync 2026-12-31 at `3dad9df7`: `bash tools/check-docs.sh`
  exit 0 (60 active docs, 374 links, 0 broken, 454 inline paths; 105 template
  keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked). Docs
  sync 2026-12-31 at `67f3921a`: `bash tools/check-docs.sh` exit 0 (60 active
  docs, 374 links, 0 broken, 450 inline paths; 105 template keys, 9 sensitive
  keys, 0 undocumented, 113 security env keys checked). Docs sync 2026-12-31 at
  `af876b6e`: `bash tools/check-docs.sh` exit 0 (60 active docs, 374 links, 0
  broken, 455 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented,
  113 security env keys checked). Docs sync 2026-12-31 at `4391f76e`:
  `bash tools/check-docs.sh` exit 0 (60 active docs, 374 links, 0 broken, 453
  inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113
  security env keys checked). Docs sync 2026-12-31 at `4c2486fd`:
  `bash tools/check-docs.sh` exit 0 (60 active docs, 374 links, 0 broken,
  453 inline paths; 105 template keys, 9 sensitive keys, 0
  undocumented, 113 security env keys checked).
- Bukti audit/pengukuran ada di `.omo/evidence/A1/`, `.omo/evidence/A4/`,
  `.omo/evidence/A5a/`, `.omo/evidence/A6/`, dan `.omo/evidence/A7/`; angka
  di evidence bukan klaim deployment live.
- Runbook operasi/observability P9-05 ada di
  [`operations/README.md`](operations/README.md) dan
  [`operations/runbook.md`](operations/runbook.md); statusnya draft dan bukan
  klaim live.
