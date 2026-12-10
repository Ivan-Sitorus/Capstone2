# MinePOS — Rencana Modernisasi SQLite/Turso (VPS, Vercel, Android)

> **Status:** Draft for review — belum disetujui, belum dieksekusi
>
> **Base commit:** `2e353030`. **Tanggal:** 2026-12-06. **Owner plan:** Orchest.
>
> **Sifat dokumen:** plan-only. Dokumen ini tidak mengubah kode aplikasi, config, tes, atau dokumen lain. Implementasi hanya boleh dimulai setelah approval checklist di bagian akhir ditandatangani.

## Daftar isi

- [0. Document control and approval block](#0-document-control-and-approval-block)
- [1. Ringkasan eksekutif](#1-ringkasan-eksekutif)
- [2. Tujuan, non-goal, constraint, dan asumsi](#2-tujuan-non-goal-constraint-dan-asumsi)
- [3. Keputusan terkunci D1–D15 dan sub-keputusan](#3-keputusan-terkunci-d1d15-dan-sub-keputusan)
- [4. Current state berbasis bukti](#4-current-state-berbasis-bukti)
- [5. Arsitektur target](#5-arsitektur-target)
- [6. Strategi database](#6-strategi-database)
- [7. Profil deployment: vps, vercel, android](#7-profil-deployment-vps-vercel-android)
- [8. Feature scope dan master capability matrix](#8-feature-scope-dan-master-capability-matrix)
- [9. Struktur dan kualitas kode](#9-struktur-dan-kualitas-kode)
- [10. Migrasi TypeScript](#10-migrasi-typescript)
- [11. Strategi CSS](#11-strategi-css)
- [12. Keamanan dan risiko offline](#12-keamanan-dan-risiko-offline)
- [13. Testing dan quality gates](#13-testing-dan-quality-gates)
- [14. Dokumentasi](#14-dokumentasi)
- [15. Rencana implementasi](#15-rencana-implementasi)
  - [15.10 Phase 11 — Architecture & Test Quality Audit](#1510-phase-11--architecture--test-quality-audit)
- [16. Risiko dan mitigasi](#16-risiko-dan-mitigasi)
- [17. Rollback](#17-rollback)
- [18. Acceptance / definition of done](#18-acceptance--definition-of-done)
- [19. Open decisions dan asumsi yang perlu review](#19-open-decisions-dan-asumsi-yang-perlu-review)
- [20. Appendices](#20-appendices)
- [Approval checklist](#approval-checklist)

## 0. Document control and approval block

| Field | Isi |
|---|---|
| Status dokumen | **Draft for review — belum disetujui, belum dieksekusi** |
| Versi | 1.13 (Phase 11 — Architecture & Test Quality Audit; gate G9; 121 tasks) |
| Tanggal | 2026-12-06 |
| Base commit | `2e353030` (detached HEAD saat verifikasi) |
| Owner plan | Orchest |
| Cakupan | Satu rencana final untuk satu codebase Laravel dengan tiga profil: `vps`, `vercel`, `android` |
| Bahasa | Indonesia untuk prosa; identifier, path, route, env, dan perintah tetap bahasa Inggris |
| Aturan bukti | Setiap angka harus punya path, perintah, atau dokumen sumber. Klaim yang belum dijalankan ditandai `[PERLU VERIFIKASI: owner, gate]`; keputusan yang belum diambil ditandai `[PERLU KEPUTUSAN: owner, gate/ID]` |
| Aturan eksekusi | Tidak ada implementasi sebelum approval checklist di akhir dokumen disetujui. Plan ini tidak mengubah kode, config, tes, atau dokumen lain |
| Sumber | `docs/plan/_draft/00-context.md`, `01-architecture.md`, `02-quality.md`, `03-execution.md`; draft tidak dihapus dan tidak lagi menjadi acuan setelah plan ini disetujui |

### 0.1 Cara review

1. Pastikan checkout di `2e353030` dan `git status --short` hanya memuat draft plan dan file plan ini.
2. Cocokkan D1–D15 §3 dengan authoritative reconciliation decisions; jangan membuka ulang keputusan terkunci tanpa approver.
3. Spot-check evidence §4 pada `composer.json`, `config/database.php`, `phpunit.xml`, `Dockerfile`, `Dockerfile.vercel`, `vercel.json`, `routes/console.php`, `app/Support/DbDialect.php`, `app/Providers/Filament/AdminPanelProvider.php`, `app/Models/Order.php`, dan `database/migrations/`; verifikasi angka §4.0 dan §4.5–4.6.
4. Pastikan hanya `vps`/`vercel`/`android` sebagai target; cut Android mencakup `/pelanggan/*` dan `/api/pesanan*`; exception no-login tercatat sebagai risiko, bukan kontrol keamanan.
5. Baca §15.5 (gate), §16 (risiko), §19 (open decisions), dan approval checklist; perubahan keputusan lewat change log §0.3.

### 0.2 Approval block

Plan ini belum disetujui. Approval diberikan per baris, bukan sebagai satu blok kosong.

| Approval | Cakupan | Approver | Status | Tanggal |
|---|---|---|---|---|
| A1 | Approve plan final dan urutan gate G0–G9 | Product Owner + Tech Lead | Pending | — |
| A2 | Approve exception Android tanpa login aplikasi (D8) | Product Owner + Security | Pending | — |
| A3 | Approve kompatibilitas PHP 8.4 dan perubahan `composer.json` ke `^8.4` | Tech Lead + Security | Pending | — |
| A4 | Approve plan Vercel: Pro sebagai default deployment selalu-on dengan dua daemon; Hobby hanya pilot **satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work` ≤9 hari** (420 GB-hours + 5 Active CPU-hours/bulan; dua 2 GiB daemon hanya ~4,4 hari), dan Vercel Daemons | Product Owner + DevOps | Pending | — |
| A5 | Approve provider object storage Vercel (R2/S3) | DevOps + Product Owner | Pending | — |
| A6 | Approve pemotongan **UI** export/import Android v1 (Q1); CLI export/import masuk v1 dengan import di VPS | Product Owner | Pending | — |
| A7 | Approve spesifikasi VPS minimum/rekomendasi | DevOps + Product Owner | Pending | — |
| A8 | Approve cut list fitur Android (customer, mining, upload gambar, struk, user management) dan target **Android 13+ (API 33+)** | Product Owner | Pending | — |
| A9 | Approve keputusan Android 10–12: tetap **tidak didukung/blocked** atau perluasan target dengan uji perangkat | Product Owner + Android | Pending | — |

**Aturan:** implementasi hanya dimulai setelah A1–A9 berstatus Approved dan approval checklist di akhir dokumen ditandatangani. Approval bersifat tertulis (issue/PR/berkas tanda tangan), bukan asumsi dari diskusi.

### 0.3 Change log

| Versi | Tanggal | Author | Perubahan | Status |
|---|---|---|---|---|
| 0.1 | 2026-11-14 | Orchest | Empat draft section 00–03 | Draft |
| 1.0 | 2026-11-14 | Orchest | Konsolidasi menjadi satu plan; rekonsiliasi 31 keputusan authoritative; satu matriks kapabilitas, satu tabel gate, satu tabel risiko, satu env matrix, satu task table | Draft for review |
| 1.1 | 2026-11-14 | Orchest | Review fixes P0/P1/P2: lock matrix single-owner, shared files contract, backup path `/data/database.sqlite`, urutan P7 preflight/install, G8 cycle, export/import scope, Vercel image defaults, Hobby quota, APP_KEY Android, auto-lock, CSS budget, shims glob, baseline command | Draft for review |
| 1.2 | 2026-11-14 | Orchest | Review fixes lanjutan: P8-07 read-only, P0-07/P0-08 acceptance, P4-02/P4-08 dan P7-00/P7-02 cycle, scheduler/prune ownership (P1-15/P3-12/P4-11/P5-09), public_id model owner (P2-11/P4-09), Hobby 2 GiB math, O8–O10 naming, lock globs | Draft for review |
| 1.3 | 2026-12-06 | Orchest | Chart data mining menjadi data-only spec JSON di `datamining_runs.payload`; disk `datamining` dan env disk mining dihapus; payload caps; gate render widget Filament (P4-13); Android snapshot tanpa gambar chart | Draft for review |
| 1.4 | 2026-12-06 | Orchest | Review fixes P1/P2: task P4-13 L-FILAMENT untuk render 22 widget mining dari `charts`; P4-04 menjadi payload-contract only dan bergantung `P2-11`; `options` JSON-safe; `all_items` 44-subplot dipecah; P4-03/P4-11 fake/local disk + smoke S3 nyata di P6-04; React chart discope keluar dari data mining v1 | Draft for review |
| 1.5 | 2026-12-06 | Orchest | Review fix P4-13: P4-04 memiliki `app/Support/DataminingSummary.php` dan kontrak kanonis `summary`/`tables`; P4-13 menguji chart + summary/stat/preprocessing widget; default `all_items` 44-subplot = split per panel/series ≤20; `payload_schema_version` 2 | Draft for review |
| 1.6 | 2026-12-06 | Orchest | Option B — fallback mining v1 dihapus; 26 migration dipertahankan saat itu (direvisi 1.7: 23 create-only + 3 data migration dihapus/diarsipkan); dev reset `migrate:fresh --seed`; v2-only | Draft for review |
| 1.7 | 2026-12-06 | Orchest | B-clean: 23 create-only migration dipertahankan; 3 data migration dihapus/diarsipkan; data fix di seeder/command; dev `migrate:fresh --seed`; tanpa squash | Draft for review |
| 1.8 | 2026-12-06 | Orchest | Review fixes P1/P2: public_id backfill via command + additive unique-index migration; 22-widget inventory + 7 table widgets; optional `summary.horizon_days`; P2-02/P2-06 split; P3-12 deps; date 2026-12-06 | Draft for review |
| 1.9 | 2026-12-06 | Orchest | P2 cleanup: P3-12 deps/mermaid, P2-09 -> P2-11, public_id deploy order + NULL guard, summary run-type matrix (horizon_days required prediction/null otherwise), add/modify vs destructive gate | Draft for review |
| 1.10 | 2026-12-06 | Orchest | P2 final: public_id command release B before backfill, null summary keys not rendered as 0, unique-index migration idempotent/down/NULL abort tests | Draft for review |
| 1.11 | 2026-12-06 | Orchest | P0-06 reconciliation: NativePHP 4.9.0/PHP 8.4.28 + mobile-ui/axios/ICU, Android 13+; Vercel Hobby one 1 GiB daemon + mining binding; Turso candidate B only; Blob docs correction | Draft for review |
| 1.12 | 2026-12-06 | Orchest | P0-03 profile/capability contract: allowlist 6 flags, `customer_api` added, `receipt_whatsapp` share-only + public receipt capability, `prophet` removed as deployment flag, 13 capability keys | Draft for review |
| 1.13 | 2026-12-06 | Orchest | Phase 11 Architecture & Test Quality Audit: P11-01..P11-07, gate G9, task count 121, G8 requires G9 | Draft for review |

### 0.4 Konvensi penanda

| Penanda | Arti | Format wajib |
|---|---|---|
| `[PERLU VERIFIKASI: owner, gate]` | Klaim eksternal/runtime yang belum diuji | Harus menyebut owner dan gate/ID |
| `[PERLU KEPUTUSAN: owner, ID]` | Keputusan produk/teknis yang belum diambil | Harus menyebut owner dan Q-ID/gate |
| `UNVERIFIED LIVE` | Belum dijalankan di host/perangkat nyata | Tidak boleh diubah menjadi PASS tanpa bukti |
| `Gate PASS` | Hanya setelah evidence §13.5 tersedia | Tidak ada PASS sebagian tanpa waiver §15.9 |

## 1. Ringkasan eksekutif

MinePOS saat ini adalah aplikasi Laravel 13 + Filament 5 + Inertia/React 19 dengan empat nama profil deployment yang saling tumpang tindih (`prod-postgres`, `prod-tidb`, `lite-sqlite`, `nativephp-lite`). Runtime database masih mencakup PostgreSQL, MySQL/TiDB, SQLite, dan sisa konfigurasi MariaDB/SQL Server/Redis. `phpunit.xml` default ke PostgreSQL. Frontend masih 100% JavaScript/JSX tanpa typecheck. VPS belum diprovision. Android belum dibangun dan NativePHP belum terpasang.

Targetnya satu basis kode Laravel dengan **tepat tiga profil**:

| Profil | Runtime | Database | File persisten | Queue/scheduler | Cakupan |
|---|---|---|---|---|---|
| `vps` | NGINX + PHP-FPM, PHP 8.5.12 (image `Dockerfile` existing) | `sqlite` file di disk persisten | Ya, volume VPS | Worker queue + `schedule:work` | Semua fitur server |
| `vercel` | Container FrankenPHP (`Dockerfile.vercel` + `vercel.json`) | `libsql` remote Turso | Tidak ada; object storage | Vercel Daemons `worker` + `scheduler` (public beta; Pro default untuk selalu-on) | Fitur server yang lulus gate G6 |
| `android` | NativePHP for Mobile 4.9.0, PHP 8.4.28 bundled, satu tablet Android 13+ | `sqlite` file aplikasi | Ya, di perangkat | Tidak ada; `sync` queue | Kasir inti + Filament whitelist; tanpa customer, mining run, upload gambar, cetak struk, dan login aplikasi v1 |

### 1.1 Key findings from verification

Temuan berikut mengubah draft dan menjadi dasar rekonsiliasi:

1. **Vercel Daemons adalah public beta sejak 15 Oktober 2026** dan menjalankan container worker selalu-on. Target `vercel` karena itu memakai `worker` daemon (`queue:work --queue=default,exports,datamining`) dan `scheduler` daemon (`schedule:work`), bukan lagi “Vercel tidak punya worker”. Pro default untuk produksi; Hobby hanya pilot satu 1 GiB daemon + Supervisor `queue:work` + `schedule:work` ≤9 hari (dua 2 GiB daemon menghabiskan 420 GB-hours ~4,4 hari). Batas beta: production only, tanpa autoscale, fixed instances, storage ephemeral, kuota Hobby/Pro. `[PERLU VERIFIKASI: DevOps, G6]` untuk perilaku aktual pada akun Vercel yang dipakai.
2. **NativePHP for Mobile v4.x membawa PHP 8.4.x**, sedangkan server VPS/Vercel tetap PHP 8.5.12. P0-06 mencatat `nativephp/mobile` 4.9.0 → binary release 4.2.2 → **PHP 8.4.28**, di atas fixed 8.4.27; CVE-2026-109618/109619 bukan blocker pada manifest, tetapi artefak terpasang tetap wajib diverifikasi P7-01. Karena itu `composer.json` berubah ke `php: ^8.4` dan `config.platform.php` ke patch 8.4 terbaru; lock harus resolve di 8.4 dan 8.5; kode aplikasi wajib 8.4-compatible. Gerbang Android adalah **8.4 compatibility + exact-artifact security patch gate**; target Android 13+ (API 33+).
3. **Runtime VPS existing adalah NGINX + PHP-FPM**, bukan FrankenPHP (`Dockerfile`). VPS v1 tetap memakai image itu; FrankenPHP hanya untuk Vercel. Migrasi VPS ke FrankenPHP menjadi non-goal v1.
4. **`phpunit.xml` default memaksa PostgreSQL** (`DB_HOST=pgsql`, port 5432, database `minepos_testing`), sedangkan `phpunit.sqlite.xml` adalah SQLite in-memory. Target default adalah SQLite file-backed, ditambah subset memory dan kontrak Turso nightly.
5. **Filament memiliki 14 resource, 5 page, dan 27 widget** (22 widget mining + 5 widget dashboard). Auto-discovery di `AdminPanelProvider` harus diganti registry eksplisit di Android.
6. **CSS commit berjumlah 7.704 baris** (7.685 tanpa theme Filament): `tokens.css` 288, `primitives.css` 878, `customer.css` 2.335, `cashier.css` 3.758, `app.css` 81, `cashier-mobile.css` 121, `typography.css` 132, `financial-table.css` 92, `filament/admin/theme.css` 19.
7. **Frontend 105 file / 8.667 LOC / 0 TypeScript**: 89 `.jsx` + 16 `.js`, 20 halaman Inertia, 18 shim dua baris, 61 inline style di 8 file.
8. **Migrasi 26 file existing**: 23 schema create-only + 3 data. Hanya `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` yang memakai `Storage`/`Cache`; dua migrasi data lain hanya menulis DB.
9. **Kode pesanan memakai `MAX(SUBSTR(...))` + retry**, bukan `COUNT`; `StockReconciliationService::generateAdjustmentCode()` yang memakai `COUNT(*) + 1`. Format `ORD-DDMMYY-NNNN` dipertahankan.
10. **526 test method terdaftar** (`grep -rn "public function test" tests`), 80 file Feature, 16 file Unit (14 PHP + 2 JS). Tidak ada `vendor/` di worktree ini, sehingga suite tidak dijalankan pada sesi verifikasi; baseline PASS/FAIL **belum diketahui** sampai P0-02 dijalankan dengan `phpunit.sqlite.xml`. Jangan mengklaim 526 method lulus. `[PERLU VERIFIKASI: QA, G0]`

### 1.2 Perubahan inti

1. Konsolidasi database ke satu keluarga SQLite: `sqlite` untuk `vps`, `android`, dan tes; `libsql`/Turso untuk `vercel`. Tidak ada PostgreSQL, MySQL, TiDB, MariaDB, SQL Server, atau database keempat.
2. Vercel memakai container FrankenPHP existing; runtime komunitas `vercel-php` tidak dipakai. Image Vercel dibersihkan dari driver database mati dan diberi driver libSQL yang dipilih lewat spike.
3. Turso adalah libSQL remote. **Candidate A `turso/libsql-laravel` v0.2.0 ditolak untuk Laravel 13** karena `illuminate/database ^11|^12`; hanya **candidate B `tursodatabase/turso-driver-laravel` v1.7.1** yang masuk spike G1. Klaim Laravel 13/PHP 8.5 B tetap harus dibuktikan di codebase ini, bukan hanya README. `[PERLU VERIFIKASI: DB Engineer, G1]`
4. Android memakai NativePHP for Mobile v4.x (pin ≥4.6.1; target 4.9.0), satu tablet **Android 13+ (API 33+)**, tanpa sinkronisasi multi-tablet, dengan PHP 8.4.28 bundled dan exact-artifact security patch gate.
5. Admin Android memakai Filament whitelist eksplisit: 7 resource (2 read-only), 3 page + 1 snapshot page, 5 widget; 7 resource, 2 page, dan 22 widget mining dipotong.
6. Fitur pelanggan tetap di `vps`/`vercel` dan dipotong di `android`; `customer_web` dan `customer_api` adalah flag terpisah, dan `/api/pesanan*` diblokir eksplisit di Android (flag `customer_web` existing tidak mencakup API).
7. Data mining menjadi **stateless compute**: Laravel memegang database dan batas data; FastAPI menerima dataset terbatas dan mengembalikan `summary`/`tables` + chart spec (JSON); tidak ada gambar chart. Payload kanonis **v2-only** memuat `summary`/`tables`/`charts`; payload v1 lama tidak didukung. Data dev direset dengan `migrate:fresh --seed`; tidak ada fallback/purge/backfill. Python tidak punya akses DB, tidak punya adapter Turso, dan tidak menulis tabel aplikasi.
8. Frontend dimigrasikan penuh ke TypeScript strict dalam gelombang per direktori; CSS cashier/customer memakai CSS native + design token; Tailwind hanya untuk panel Filament.
9. Vercel memakai cookie session + array cache + database queue; throttling memakai tabel `rate_limits` atau WAF, bukan array cache.

### 1.3 Outcome yang dituju

| Outcome | Target terukur | Diverifikasi di |
|---|---|---|
| Database | 1 keluarga, 2 driver (`sqlite`, `libsql`), 0 driver lain di runtime | §6, G1 |
| Profil | 3 profil persis: `vps`, `vercel`, `android`; `APP_PROFILE` wajib | §5, G3 |
| Migrasi | 23 create-only baseline dipertahankan; 3 legacy data migration dihapus/diarsipkan; additive schema migration boleh (nullable column/index; unique index setelah backfill command); 0 data migration (data-writing), backfill via command; data fix di seeder/command; backfill command tested; 0 squash | §6.7, G2 |
| VPS | NGINX + PHP-FPM + SQLite persisten + worker + scheduler + backup drill | §7.1, G5 |
| Vercel | Turso + object storage + Daemons + cookie session + rate limit DB; Pro default dua daemon; Hobby pilot satu 1 GiB daemon + Supervisor ≤9 hari | §7.2, G6 |
| Android | Build NativePHP 4.9.0/PHP 8.4.28 dengan exact-artifact patch CVE, Android 13+, mobile-ui/ICU/axiosAdapter, SQLite lokal, whitelist, no-login sign-off | §7.3, G7 |
| Frontend | 105 file menjadi TypeScript strict; 0 `.jsx`/`.js`; `tsc --noEmit` di CI | §10, G8 |
| Data mining | Server run + `summary`/`tables`/`charts` spec yang dirender widget Filament chart dan summary/stat (P4-13); payload **v2-only** (`payload_schema_version` 2); payload v1 lama tidak didukung; dev reset `migrate:fresh --seed`; `all_items` 44-subplot dipecah ≤20 series sebagai default; tanpa file gambar | §6.11, §8.5, G4 |
| Tes | 526 method tetap relevan; default SQLite file-backed; matrix 8.4 + 8.5 | §13, G8 |
| Docs | 0 referensi runtime ke PostgreSQL/MySQL/TiDB/MariaDB/SQL Server di dokumen aktif | §14, G8 |

### 1.4 Yang eksplisit tidak dibangun

- Multi-tenant, multi-cabang, multi-tablet sync, outbox, dan conflict resolution.
- Customer web, QR meja, akun pelanggan, customer order/payment API, bukti QRIS, dan struk publik di Android.
- Upload gambar menu/cafe dan cetak struk di Android.
- UI data mining run dan Python/Chaquopy on-device.
- Migrasi VPS ke FrankenPHP di v1.
- Migrasi data lama dari PostgreSQL/MySQL/TiDB. Data saat ini seed-only; reset schema + seed.
- Database keempat atau runtime `vercel-php` komunitas.
- Rewrite CSS panel Filament ke CSS native; Filament tetap Tailwind.
- Enkripsi SQLCipher sebagai requirement v1 (spike opsional; lihat §12.4).

### 1.5 Status eksekusi

Belum ada kode yang diubah, belum ada server yang diprovision, belum ada APK yang dibangun, belum ada deployment Vercel yang dijalankan, dan belum ada restore drill yang dieksekusi. Semua status runtime adalah `UNVERIFIED`. Rencana ini adalah bahan review, bukan laporan hasil.

## 2. Tujuan, non-goal, constraint, dan asumsi

### 2.1 Goals

| ID | Goal | Ukuran selesai | Gate |
|---|---|---|---|
| G1 | Satu basis kode Laravel, tiga profil; database satu keluarga SQLite | Hanya `vps`/`vercel`/`android`; config hanya `sqlite` + `libsql`; env/CI/docs bersih | G1/G3 |
| G3 | `vps` siap produksi | NGINX + PHP-FPM + SQLite persisten; worker + scheduler; backup/restore drill | G5 |
| G4 | `vercel` dapat deploy tanpa FS lokal | Turso terhubung; file ke object storage; cookie session; Daemons mengonsumsi job | G6 |
| G5 | `android` v1 offline satu tablet | Build NativePHP 4.9.0/PHP 8.4.28 lulus exact-artifact security patch gate; Android 13+; mobile-ui/ICU/axiosAdapter; SQLite lokal; tanpa server | G7 |
| G6 | Pemotongan fitur Android benar di route dan UI | `/pelanggan/*` dan `/api/pesanan*` 404; tidak ada customer/mining/upload/print | G3/G7 |
| G7 | Admin Android terkendali | Whitelist eksplisit; performance gate; fallback `admin-lite` disiapkan | G7 |
| O8 | Frontend TypeScript strict | 105 file `.ts`/`.tsx`; `tsc --noEmit`; tidak ada `any` implisit | G8 |
| O9 | Tes relevan dan cepat | 526 method terdaftar dijalankan di SQLite file setelah baseline P0-02 dicatat; subset memory; kontrak Turso nightly | G8 |
| O10 | Docs satu sumber kebenaran | Tidak ada instruksi PostgreSQL/MySQL/TiDB di dokumen aktif; runbook per profil | G8 |
| G11 | Keamanan server dipertahankan; exception Android terdokumentasi | Auth server tetap; risk acceptance Android ditandatangani | G7 |
| G12 | Retensi dan backup jelas | Data bisnis/finansial permanen; data operasional dipangkas; backup diuji | G5/G6 |

Catatan: O8–O10 adalah outcome (goal), bukan gate; gate final tetap G8 dengan G9 (Quality Audit) sebagai prasyarat. ID G11/G12 tidak bertabrakan dengan gate dan dipertahankan.

### 2.2 Non-goals

| ID | Non-goal | Alasan | Konsekuensi |
|---|---|---|---|
| N1 | Multi-tenant/SaaS | Tidak ada kebutuhan produk; menambah isolasi data dan biaya | Tidak ada tenant_id/global scope |
| N2 | Sinkronisasi multi-tablet | D15: satu tablet, satu penulis, tanpa outbox | Tidak ada sync engine |
| N3 | Customer features di Android | D6: butuh server, HTTPS, dan banyak perangkat | Route diblokir eksplisit |
| N4 | Python/data mining run di perangkat | D7: berat, RAM/APK, pipeline Python tidak portabel | Hanya snapshot read-only |
| N5 | Cetak struk fisik di Android | D12: tidak ada integrasi printer v1 | Struk digital server-only |
| N6 | Migrasi data lama | D13: data seed-only | Reset schema + seed |
| N7 | Database keempat | D1: satu keluarga SQLite | Driver lain dihapus |
| N8 | Rewrite CSS Filament | D11: Filament tetap Tailwind | `@tailwindcss/vite` dipertahankan untuk Filament |
| N9 | Migrasi VPS ke FrankenPHP v1 | Runtime VPS existing NGINX + PHP-FPM stabil dan cukup; FrankenPHP hanya Vercel | `Dockerfile` VPS dipertahankan |
| N10 | Feature parity Android dengan server | Android adalah mode kasir inti, bukan server mini | Cut list §8.4 |
| N11 | Enkripsi SQLCipher sebagai requirement v1 | Belum terbukti untuk PHP 8.4/NativePHP; risiko diterima dengan FBE + backup terenkripsi | Spike opsional, bukan gate rilis |
| N12 | 2FA admin sebagai requirement v1 | Belum ada kebutuhan produk; kompleksitas Filament 5 | ADR sebelum panel publik luas |

### 2.3 Constraints

| ID | Constraint | Bukti/dampak | Verifikasi |
|---|---|---|---|
| C1 | Server VPS/Vercel PHP 8.5.12 | `Dockerfile` `php:8.5.12-fpm-alpine3.24`; `Dockerfile.vercel` `frankenphp:1.13.3-php8.5.12`; `php -v` lokal 8.5.12 | P1-11, G1 |
| C2 | Android NativePHP `mobile` 4.9.0 → binary 4.2.2 → PHP 8.4.28 | P0-06 registry/manifest; belum terpasang di repo; exact artifact P7-01 | P7-01, G7 |
| C3 | `composer.json` saat ini `^8.5`, platform `8.5.12` | `composer.json` | P1-11 |
| C4 | Vercel ephemeral filesystem | `Dockerfile.vercel`; tidak ada volume persisten | G6 |
| C5 | Turso remote, ada network latency | D3; driver dan transaksi harus diuji | G1 |
| C6 | Android 13+ (API 33+), RAM 4 GB | D5; NativePHP support policy; performance gate dan fallback `admin-lite` | G7 |
| C7 | Satu tablet, satu penulis | D15; SQLite WAL + `busy_timeout`; tanpa outbox | G7 |
| C8 | Data seed-only | `database/seeders/DatabaseSeeder.php` demo-only | G2 |
| C9 | VPS belum diprovision | Tidak ada server/DNS/TLS/backup target | G5 |
| C10 | 526 test method existing | `grep -rn "public function test" tests` | G0 |
| C11 | Docs berbahasa Indonesia | Nama identifier/path tetap English | G8 |
| C12 | Tidak ada DB ketiga | D1; semua solusi memakai `sqlite` atau `libsql` | G1 |
| C13 | Vercel Daemons public beta | Production only, tanpa autoscale, fixed instances, kuota plan; daemon berhenti saat kuota habis. Hobby = 420 GB-hours + 5 Active CPU-hours/bulan; Hobby pilot memakai satu 1 GiB daemon + Supervisor | G6 |
| C14 | Vercel Cron per menit butuh Pro; Hobby sekali/hari | Deployment selalu-on sebulan wajib Pro dua daemon. Hobby hanya pilot satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work`, konservatif ≤9 hari (cap teoretis ~17,5 hari); dua 2 GiB daemon hanya ~4,4 hari dan tidak dipakai | Q2, G6 |

### 2.4 Asumsi

| ID | Asumsi | Dampak jika salah | Verifikasi |
|---|---|---|---|
| A1 | Turso dapat diakses dari Vercel dengan latensi/stabilitas yang dapat diterima | `vercel` tidak layak | P1-10, G1 |
| A2 | NativePHP `mobile` 4.9.0 → binary 4.2.2 → PHP 8.4.28 (≥ fixed 8.4.27) dapat dibangun; exact installed artifact diverifikasi P7-01 | Android diblokir jika artifact < 4.6.1/< 8.4.27 atau berbeda dari manifest | P7-01, G7 |
| A3 | Tablet Android 13+ (API 33+)/4 GB tersedia untuk uji fisik | Performance gate tidak dapat dijalankan; Android 10–12 tidak didukung tanpa keputusan A9 | P7-05, G7 |
| A4 | Object storage S3-compatible (R2/S3) tersedia untuk `vercel`; Vercel Blob **bukan** S3-compatible dan tidak dipakai; `.env.vercel.example`/`docs/deployment/tidb-vercel.md` dikoreksi di P9-01 | Upload/export tidak dapat dipakai; perlu adapter terpisah | P6-04, P9-01, G6 |
| A5 | FastAPI stateless dapat mengembalikan payload v2 (`summary`/`tables`/`charts` spec JSON) dalam batas durasi/memori Vercel | Mining Vercel dimatikan, VPS-only | P4-05/P4-06, G4/G6 |
| A6 | SQLite WAL pada disk VPS stabil untuk satu penulis | Korupsi/lock | P5-06 soak + drill, G5 |
| A7 | Satu tablet Android 13+ cukup untuk operasi cafe target | Butuh multi-tablet | D15 review produk |
| A8 | Auth server existing dipertahankan di `vps`/`vercel` | Perubahan scope keamanan | P9-02, G8 |
| A9 | Reset schema + seed dapat diterima karena tidak ada data produksi | Butuh migrasi data | Konfirmasi Product Owner, A1 |
| A10 | Dokumentasi lama boleh ditulis ulang tanpa komitmen eksternal | Docs drift berlanjut | P9-01, G8 |
| A11 | Vercel Daemons Pro (dua daemon) atau Hobby satu 1 GiB daemon + Supervisor tersedia dalam kuota; Hobby dua 2 GiB hanya ~4,4 hari | Queue/scheduler gagal; perlu worker eksternal | P6-05, G6 |

## 3. Keputusan terkunci D1–D15 dan sub-keputusan

**Status:** D1–D15 adalah keputusan yang sudah dikunci pada brief. Kolom “Status” menunjukkan keputusan tidak dibuka ulang tanpa approver; plan ini hanya merekonsiliasi detail implementasi.

### 3.1 Keputusan inti

| ID | Keputusan | Rasional | Konsekuensi | Owner | Status |
|---|---|---|---|---|---|
| D1 | Konsolidasi ke keluarga SQLite: `sqlite` untuk `vps`, `android`, tes; `libsql`/Turso untuk `vercel`. Hapus PostgreSQL, MySQL, TiDB, MariaDB, SQL Server dari runtime/config/docs. Tidak ada DB ketiga. | Satu dialek SQL, operasional lebih sederhana, menghapus matrix driver yang tidak terpakai | Hapus koneksi/dependensi; CI matrix berubah; semua SQL diuji SQLite; Turso butuh G1 | Orchest | Terkunci |
| D2 | `vercel` memakai container FrankenPHP (`Dockerfile.vercel` + `vercel.json`), bukan runtime komunitas `vercel-php`. `vps` tetap memakai `Dockerfile` NGINX + PHP-FPM. | Repo sudah punya dua image yang tepat; kontrol PHP/ekstensi; menghindari migrasi runtime VPS tanpa manfaat | Vercel: pertahankan service container, hapus `pdo_pgsql`/`pdo_mysql`. VPS: tidak migrasi ke FrankenPHP | Orchest | Terkunci |
| D3 | Turso adalah libSQL remote, bukan file lokal. **Candidate A `turso/libsql-laravel` v0.2.0 ditolak** (butuh `illuminate/database ^11\|^12`; tidak mendukung Laravel 13). **Candidate B `tursodatabase/turso-driver-laravel` v1.7.1** adalah satu-satunya kandidat spike G1; klaim Laravel 13/PHP 8.5 diverifikasi di codebase. | Vercel tidak punya disk persisten; hanya B yang kompatibel dengan Laravel 13 dari registry saat ini | Spike G1 B-only; tidak ada kode yang mengasumsikan driver sebelum lulus; fallback bukan DB ketiga | Orchest | Terkunci |
| D4 | `android` memakai NativePHP for Mobile v4.x (pin ≥4.6.1; target 4.9.0), satu tablet **Android 13+ (API 33+)**, tanpa server, tanpa sinkronisasi multi-tablet, dengan PHP 8.4.28 bundled. | Mode offline satu cafe/tablet; Android 13+ adalah support policy NativePHP v4; PHP 8.4 adalah runtime yang tersedia | Gate 8.4 compatibility + exact-artifact security patch; build APK; tanpa multi-tablet; Android 10–12 blocked until Product A9 | Orchest | Terkunci |
| D5 | Admin Android mendekati penuh lewat Filament whitelist eksplisit (7 resource, 2 read-only), bukan auto-discovery. Performance gate Android 13+ (API 33+)/4 GB; fallback `admin-lite`. | Auto-discovery membawa 14 resource/5 page/27 widget; tidak semua layak di tablet; Android 13+ adalah baseline resmi | Daftar resource/page/widget per profil; uji performa; siapkan `admin-lite`; Android 10–12 `[PERLU KEPUTUSAN: Product, A9]` | Orchest | Terkunci |
| D6 | Customer features (customer web, QR meja, akun pelanggan, customer order/payment API, bukti QRIS, struk publik) tetap di `vps`/`vercel`, dipotong di `android`. `customer_web` dan `customer_api` adalah flag terpisah; route `/api/pesanan*` diblokir eksplisit. | Fitur pelanggan butuh server, HTTPS, dan banyak perangkat | Route group/API diblokir di Android; UI customer tidak dirender; tes 404 | Orchest | Terkunci |
| D7 | Data mining tetap di `vps` + `vercel`; `android` hanya membaca snapshot kecil atau tanpa mining. Python on-device keluar. | Pipeline Python/Prophet berat; payload besar; tablet tidak layak | Snapshot read-only dengan batas ukuran; tanpa UI mining run; tanpa Chaquopy | Orchest | Terkunci |
| D8 | Android v1 tidak punya login/PIN aplikasi; keamanan mengandalkan kunci perangkat Android. Exception keamanan sementara, risiko diterima dan didokumentasikan. | Mengurangi friksi operasional tablet tunggal; perangkat dikendalikan fisik | Threat model + risk acceptance; kunci perangkat wajib; tidak ada auth server di perangkat | Orchest | Terkunci |
| D9 | Data bisnis/finansial disimpan tanpa batas; data operasional (session, cache, log, failed jobs) boleh dipangkas. | Kewajiban arsip bisnis; data operasional tidak perlu permanen | Pruning hanya data operasional; audit kredensial butuh retensi khusus | Orchest | Terkunci |
| D10 | Pertahankan **23 create-only migration** baseline; hapus/arsipkan **3 data migration** (`2026_10_30_000001_normalize_ingredient_batch_codes.php`, `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php`, `2026_10_31_000002_backfill_menu_ingredient_units.php`) ke `database/migrations-archive/`; data fix dipindah ke seeder/command; jangan squash 23 create-only; **future non-destructive add/modify migrations boleh** (kolom/tabel/index baru, nullable/default, backfill via command); **destructive changes** (drop, rename, type change, destructive alter) butuh gate/rollback plan terpisah. | Riwayat schema create-only tetap auditabel; data dummy tidak butuh backfill; migrasi data lama tidak portabel dan membawa side effect Storage/Cache; "no destructive alter" bukan larangan semua future modify | 23 create-only tetap; 3 data migration dihapus/diarsipkan; seed/command menghasilkan data benar; reset hanya seed-only; future add/modify non-destruktif terpisah dari destructive gate | Orchest | Terkunci |
| D11 | Frontend migrasi penuh ke TypeScript strict (105 file; 89 `.jsx` + 16 `.js`; 0 TS). CSS memakai CSS native + design token untuk cashier/customer; Filament tetap Tailwind. | Type safety, konsistensi token, pemisahan styling admin vs POS | Rename bertahap per direktori; `tsconfig`; typecheck CI; hapus duplikasi `theme.js` | Orchest | Terkunci |
| D12 | Android tidak punya cetak struk. `vps`/`vercel` tetap memakai jalur struk digital existing. | Tidak ada integrasi printer v1; struk digital sudah ada di server | Sembunyikan pengaturan/cetak struk di Android; tidak ada driver printer | Orchest | Terkunci |
| D13 | Data saat ini seed-only; tidak ada migrasi data legacy. Reset schema + seed. `offline:export`/`offline:import` CLI masuk v1 untuk upgrade tablet→VPS; UI Android cut. | Tidak ada data produksi; reset paling aman | Tidak ada konversi PostgreSQL/MySQL; command export/import punya format/versi | Orchest | Terkunci |
| D14 | VPS belum diprovision; plan harus memuat spesifikasi dan runbook. | Produksi `vps` belum ada; tanpa runbook risiko operasional tinggi | Deliverable: spec, provision, TLS, backup/restore, scheduler, monitoring, drill | Orchest | Terkunci |
| D15 | Satu tablet, satu penulis; tidak ada outbox/conflict resolution di v1. | SQLite lokal tidak punya replikasi; konflik tulis sulit | Tidak ada sync dua arah; export/import hanya jalur upgrade; WAL + busy timeout | Orchest | Terkunci |

### 3.2 Sub-keputusan

| ID | Sub-keputusan | Alasan/implikasi | Pemilik |
|---|---|---|---|
| D1a | `libsql` diperlakukan sebagai driver keluarga SQLite, bukan database keempat. | Menjaga D1; config/docs memakai istilah `sqlite`/`libsql`. | DB Engineer |
| D1b | Default test adalah SQLite file-backed; `phpunit.sqlite.xml` in-memory dipensiunkan menjadi `phpunit.memory.xml`. | `phpunit.xml` existing memaksa PostgreSQL; WAL/lock tidak teruji di `:memory:`. | QA |
| D2a | Hapus `pdo_pgsql`, `pgsql`, `pdo_mysql` dari `Dockerfile` dan `Dockerfile.vercel`. | Image lebih kecil; mencegah driver lama dipakai tanpa sengaja. | DevOps |
| D2b | VPS v1 memakai `Dockerfile` NGINX + PHP-FPM + Supervisor existing; FrankenPHP VPS adalah non-goal. | Menghindari migrasi runtime yang tidak dibutuhkan; fokus pada SQLite/queue/backup. | DevOps |
| D2c | TLS VPS di level host: Caddy, NGINX, atau Certbot di depan container. | Container app tidak perlu menangani TLS; pilihan host tidak mengunci arsitektur. | DevOps |
| D3a | Spike driver Turso **B-only** (`tursodatabase/turso-driver-laravel` v1.7.1) menguji 23 create-only migration + additive yang ada, transaksi, `lockForUpdate`, queue/session, JSON, date function, concurrent write, latency, backup, PHP 8.4/8.5; candidate A dicatat NO-GO untuk Laravel 13 dan tidak dispike. | Gate G1; keputusan driver berdasarkan bukti; waktu spike tidak dipakai untuk A yang tidak kompatibel. | DB Engineer |
| D4a | `composer.json` `php: ^8.4`; `config.platform.php` = patch 8.4 terbaru; lock resolve di 8.4 dan 8.5; tanpa `--ignore-platform-req`. | NativePHP membawa 8.4; server tetap 8.5.12; kode harus kompatibel keduanya. | Tech Lead |
| D4b | Dilarang sintaks/API 8.5-only di `app/`, `database/`, `routes/`, `config/`; PHPCompatibility di CI. | Mencegah Android build gagal pada runtime 8.4. | Backend |
| D5a | `AdminPanelProvider` memakai registrasi eksplisit per profil; `discover*` hanya untuk `vps`/`vercel`. | Mencegah resource customer/mining/export terbawa ke Android. | Filament Engineer |
| D5b | Form upload gambar menu/cafe diberi media guard di Android; upload dinonaktifkan, bukan hanya disembunyikan. | Android tanpa image upload dan tanpa ekstensi gambar yang belum tentu ada. | Filament Engineer |
| D6a | `/api/pesanan*` dibungkus route guard yang sama dengan customer web, bukan hanya UI. | Flag existing tidak mencakup API; route harus 404 di Android. | Backend |
| D7a | Snapshot mining Android (jika ada) read-only `summary`/`tables` saja, kecil, tanpa chart spec/gambar chart/base64, dan tanpa tombol run; payload kanonis **v2-only** `summary`/`tables`/`charts` dari P4-04. | Payload mining existing 19,43 MB/23,08 MB; tidak layak tablet. | Backend |
| D8a | Risk acceptance Android memuat: lock OS/DPC wajib dan diuji, FBE, remote wipe, akses fisik terbatas, review berkala, pernyataan SQLite tidak terenkripsi, `APP_KEY` lokal/non-secret yang dapat diekstrak dari APK, dan pernyataan logout bukan security boundary. | Exception tidak boleh menjadi default permanen. | Security |
| D9a | Audit kredensial dipindah ke tabel `audit_events`; log file bukan bukti audit permanen. | D9 mengizinkan pruning log; audit perlu retensi eksplisit. | Security |
| D10a | Penghapusan 3 data migration aman karena data dummy/reset; tidak ada backfill produksi; `migrate:fresh --seed` adalah jalur dev. **0 legacy data migration**; additive schema migration (nullable column/index) tetap boleh; yang dilarang adalah data migration/backfill via migration; backfill data lewat command. Data fix (normalisasi batch code, nilai persisted MinePOS, unit menu-ingredient) dipindah ke seeder/command idempoten. | Tidak ada data produksi yang perlu dipertahankan; migrasi schema tetap auditabel; data fix dan backfill tidak ditulis sebagai migration. | DB Engineer |
| D10b | Tiga data migration dihapus/diarsipkan, bukan dijadikan no-op; hanya `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` yang memakai `Storage`/`Cache` (current evidence). | Menghapus side effect migrasi dari runtime; data fix pindah ke seeder/command. | DB Engineer |
| D10c | 23 create-only baseline **frozen**; jangan edit file-nya. Future **non-destructive add/modify** migrations diizinkan: kolom/tabel/index baru, perubahan nullable/default, backfill via command. **Destructive** (`drop`, `rename`, type change, destructive alter pada tabel besar) butuh gate + rollback plan terpisah. "No destructive alter" bukan larangan semua future modify. | Memisahkan perubahan aman dari perubahan berisiko; baseline tetap auditabel. | DB Engineer |
| D11a | Gate TypeScript: `strict: true`, `noEmit`, `allowJs: false` di akhir, larangan `any` implisit; CI gagal jika ada `.js`/`.jsx` baru. | Mencegah migrasi setengah jalan. | Frontend |
| D11b | Gelombang TS dipecah per direktori (toolchain, shared, DS, cashier, customer, auth/receipt/errors, strict, Vitest, Playwright). | 105 file dalam satu rename task tidak reviewable. | Frontend |
| D13a | Format `offline:export`/`offline:import` punya versi skema, checksum, manifest, dan dry-run; bukan dump SQLite mentah. | Jalur upgrade tablet→VPS harus dapat diverifikasi. | Backend |
| D14a | VPS minimum 2 vCPU/4 GB/40 GB SSD; rekomendasi 4 vCPU/8 GB/80 GB NVMe; Ubuntu 24.04; Docker; backup terpisah. | Sizing awal berbasis beban cafe; final setelah load test. | DevOps |

### 3.3 Konsekuensi retensi (D9)

Satu tabel retensi dipakai untuk seluruh plan; §12.6 hanya membahas PII dan masking.

| Kategori | Contoh tabel/data | Retensi | Pruning | Catatan |
|---|---|---|---|---|
| Bisnis/finansial | `orders`, `order_items`, `order_payments`, `batch_payments`, `stock_movements`, `stock_adjustments`, `ingredient_batches` | Tanpa batas | Tidak pernah | Tidak boleh dihapus oleh pruning operasional |
| Pelanggan/PII | nama/telepon pada order | Ikut order | Masking setelah 12–24 bulan `[PERLU KEPUTUSAN: Product, Q11]` | Total/item tetap |
| Operasional | `sessions`, `cache`, `jobs`, `failed_jobs` | 30 hari | `ops:prune` harian | Bukan data bisnis |
| Riwayat kasir | `cashier_histories` | 24 bulan | `ops:prune` | Audit operasional |
| Export | metadata `report_exports` + file `exports` | Metadata 30 hari; file 7 hari | `exports:cleanup` harian | File dapat dihapus |
| Mining | `datamining_runs` (payload v2-only berisi `summary`/`tables`/`charts` spec) | 90 hari atau 3 run/tipe | `datamining:prune` harian | Tanpa file gambar chart |
| Audit | `audit_events` | 365 hari | `ops:prune` | Append-only |
| Recovery | `password_recovery_codes` | 180 hari | `ops:prune` | Sekali pakai + expiry |
| Reset token | `password_reset_tokens` | 60 menit | `ops:prune` | — |
| Bukti QRIS | file di disk `private` | 90 hari setelah order selesai | `qris:prune` | Record pembayaran tetap |
| Backup | snapshot SQLite/Turso/Android | 7 harian + 4 mingguan + 12 bulanan | Rotasi | Wajib uji restore |
| Struk | `receipt_token` | Selamanya | Tidak pernah | Token publik, bukan PII |

## 4. Current state berbasis bukti

Semua path merujuk ke commit `2e353030`. Angka dihitung dari repo, bukan asumsi. Perintah: `git ls-files`, `wc -l`, `grep -c`, `grep -rn`, pembacaan `composer.lock`/`package-lock.json`, dan config/route/model.

### 4.0 Rekonsiliasi angka brief vs commit

| Item | Angka brief | Angka commit | Metode | Dipakai |
|---|---:|---:|---|---|
| Widget Filament | 25 | 27 (22 mining + 5 dashboard) | `ls app/Filament/Widgets/*.php` | 27 |
| LOC frontend | ~7.864 | 8.667 | `git ls-files 'resources/js/**'` + `wc -l` | 8.667 |
| `tokens.css` | 257 | 288 | `wc -l` | 288 |
| `primitives.css` | 776 | 878 | `wc -l` | 878 |
| `customer.css` | 1.966 | 2.335 | `wc -l` | 2.335 |
| `cashier.css` | 3.241 | 3.758 | `wc -l` | 3.758 |
| Total CSS | ~5.000 | 7.704 (7.685 tanpa Filament theme) | `wc -l` 9 file | 7.704 |
| File Unit test | 14 | 16 (14 PHP + 2 JS) | `git ls-files 'tests/Unit/**'` | 16 |
| Test method | 526 | 526 | `grep -rn "public function test" tests` | 526 |

Angka brief tidak dipakai lagi kecuali sebagai catatan sejarah; perbedaan berasal dari metode hitung dan file yang berubah.

### 4.1 Runtime dan dependensi

| Komponen | Kondisi sekarang | Bukti |
|---|---|---|
| PHP server/lokal | `composer.json` `^8.5`; platform `8.5.12`; lokal `8.5.12` | `composer.json`; `php -v` |
| Laravel | `13.39.0` terkunci | `composer.lock` |
| Filament | `5.11.0` terkunci | `composer.lock` |
| Inertia Laravel | `3.5.2` terkunci | `composer.lock` |
| React | `19.3.1`; `@inertiajs/react` `3.9.1` | `package-lock.json` |
| Vite/Tailwind | Vite `7.3.7`; Tailwind `4.3.3` | `package-lock.json` |
| Node | `engines >=24.22.1`; CI Node 24; lokal `26.13.0` | `package.json`; `node -v` |
| PHPUnit | `13.4.5` terkunci | `composer.lock` |
| NativePHP | Tidak terpasang | `rg -n "nativephp" composer.json package.json` = 0 |
| Python mining | Python 3.15.1 (CI); FastAPI/scikit-learn/Prophet | `datamining/requirements.txt`; `.github/workflows/ci.yml` |
| Image VPS | `php:8.5.12-fpm-alpine3.24` + NGINX + Supervisor | `Dockerfile` |
| Image Vercel | FrankenPHP `1.13.3-php8.5.12-bookworm` + Caddy | `Dockerfile.vercel`; `Caddyfile` |
| Adapter S3/R2 | Tidak ada `league/flysystem-aws-s3-v3` langsung | `composer.json` |
| Vendor | Tidak ada `vendor/` di worktree | `php artisan` gagal memuat autoload; tes tidak dijalankan |

**Implikasi:** baseline statis cukup untuk plan, tetapi tidak ada hasil test yang boleh diklaim dari sesi ini. Semua eksekusi test dimulai di P0-02 setelah `composer install`.

### 4.2 Penggunaan database

#### 4.2.1 Config dan environment

| Lokasi | Isi sekarang | Masalah terhadap target |
|---|---|---|
| `config/database.php` | Default `env('DB_CONNECTION', 'sqlite')`; koneksi `sqlite`, `mysql`, `mariadb`, `pgsql`, `sqlsrv`; blok `redis`; `use Pdo\Mysql` | Terlalu banyak driver; `mariadb`/`sqlsrv`/`redis` tidak dipakai |
| `config/database.php` SQLite | `busy_timeout=5000`, `journal_mode=WAL`, `synchronous=NORMAL`, `transaction_mode=IMMEDIATE` | Fondasi baik; dipertahankan |
| `.env.example:32` | `DB_CONNECTION=pgsql` | Default lokal PostgreSQL |
| `.env.vercel.example:14` | `DB_CONNECTION=mysql` ke TiDB; session/cache/queue database | Vercel masih MySQL/TiDB + session/cache database |
| `.env.tidb.example` | `DB_CONNECTION=mysql` | Profil lama; hapus/ganti |
| `phpunit.xml` | `DB_HOST=pgsql`, `DB_PORT=5432`, `DB_DATABASE=minepos_testing` (force) | Test default butuh PostgreSQL |
| `phpunit.sqlite.xml` | SQLite `:memory:` | Ada, tetapi in-memory dan bukan default |
| `docker-compose.lite.yml` | SQLite volume `lite-database` | Arah SQLite, tetapi bukan FrankenPHP/NGINX target |

#### 4.2.2 Migrasi (26 file)

| Kelompok | Jumlah | File | Catatan |
|---|---:|---|---|
| Schema create-only | 23 | `2026_06_28_000001` … `000023` | Cache, users, menu_categories, cafe_tables, ingredients, menus, ingredient_batches, menu_ingredients, orders, order_items, order_payments, batch_payments, stock_adjustments, stock_movements, cashier_histories, app_settings, sessions, datamining_runs, jobs, report_exports, stock_reservations, password_reset_tokens, password_recovery_codes |
| Normalisasi batch | 1 | `2026_10_30_000001_normalize_ingredient_batch_codes.php` | Idempoten; DB-only |
| Rebrand persisted | 1 | `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` | Menulis `users`/`app_settings`, memindahkan file QRIS di `Storage::disk('public')`, `Cache::forget` |
| Backfill unit | 1 | `2026_10_31_000002_backfill_menu_ingredient_units.php` | Idempoten; DB-only |

**Koreksi klaim draft (current-state):** hanya `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` yang memakai `Storage`/`Cache`; dua migrasi data lain DB-only. **Koreksi `down()` (current-state):** `2026_10_30_000001_normalize_ingredient_batch_codes.php` memiliki `down()` yang mengubah setiap prefiks `BAT-` kembali ke `BCH-`; ia **tidak** mengembalikan padding/sufiks hasil normalisasi dan tidak membalik backfill unit. Karena ketiga data migration dihapus/diarsipkan di target (D10), rollback produksi tetap memakai restore backup dan P2-09 tidak lagi menguji `down()` normalize; rehearsal fokus pada 23 create-only + additive schema + seed. Tidak ada squash pada 23 create-only; `migrate:fresh --seed` hanya local/testing/demo.

#### 4.2.3 Hazard portabilitas

| Hazard | Bukti | Dampak | Aksi |
|---|---|---|---|
| `DbDialect::dateFormat` fallback `DATE_FORMAT` (MySQL) | `app/Support/DbDialect.php` | `libsql`/`turso` menghasilkan SQL MySQL | P1-02 |
| `jsonCast` fallback placeholder apa adanya | `app/Support/DbDialect.php` | Perilaku beda tanpa error | P1-02 |
| `disableForeignKeys`/`enableForeignKeys` fallback `SET FOREIGN_KEY_CHECKS` | `app/Support/DbDialect.php` | SQL MySQL diam-diam dipakai | P1-02 |
| `isSqlite` hanya string `sqlite` | `app/Support/DbDialect.php` | `libsql`/`turso` tidak dianggap SQLite | P1-02 |
| `MI` dan `MONTH` sama-sama `%M` di SQLite | `DbDialect::portableDateFormat` | Format tanggal salah tanpa error | P1-02 + test |
| `DbDialectTest` hanya pgsql/mysql/sqlite | `tests/Unit/Support/DbDialectTest.php` | Tidak ada kontrak libsql | P1-02 |
| `lockForUpdate()` 10 baris (9 panggilan + 1 docblock) | `app/Actions`, `app/Services`, `app/Services/Stock` | SQLite tidak punya row lock | P1-03 |
| Migrasi rebrand menyentuh Storage/Cache | `2026_10_31_000001_*` | Vercel ephemeral; migrasi gagal/no-op | P2-02 |
| Kolom `json`/`uuid` | `2026_06_28_000018`, `2026_06_28_000009` | SQLite menyimpan teks | P2-01 test |

#### 4.2.4 Adapter database data mining

`datamining/src/minepos_mining/db/adapters.py` dan `queries.py` hanya mengenal `postgres`, `mysql`, `sqlite`; tidak ada `libsql`/`turso`, dan pipeline menulis `datamining_runs`. Target menghapus ketergantungan ini: Python stateless tanpa koneksi DB. Jika handoff gagal, mining VPS-only; **tidak** menambah adapter Turso.

### 4.3 Topologi deployment

| Permukaan | Kondisi sekarang | Bukti |
|---|---|---|
| Local dev | `php artisan serve` + `queue:listen` + Vite | `composer.json` script `dev` |
| Compose produksi | PostgreSQL 18, `app` (profile `prod`), `datamining-worker` (queue `datamining`), `datamining` FastAPI | `docker-compose.yml` |
| Compose lite | `app` + `worker` (queue `datamining`) + `datamining`; SQLite volume | `docker-compose.lite.yml` |
| Worker exports | Override `docker-compose.worker.yml`, queue `default,exports`, bergantung `pgsql` | `docker-compose.worker.yml` |
| Scheduler | Tidak ada service scheduler di compose/Vercel | `docker-compose*.yml`; `vercel.json`; `routes/console.php` |
| Vercel | Service `web` (container) + `mining` (FastAPI); tanpa `crons`/`daemons` | `vercel.json` |
| VPS | Belum diprovision; tanpa server/DNS/TLS/backup | Tidak ada artefak infra; `docs/deployment/README.md` |
| Android | Belum dibangun; NativePHP tidak terpasang | `composer.json`; `package.json`; `docs/nativephp-cut-features.md` |
| Runtime VPS | NGINX + PHP-FPM + Supervisor, **bukan** FrankenPHP | `Dockerfile` |
| Runtime Vercel | FrankenPHP + Caddy | `Dockerfile.vercel`; `Caddyfile` |
| Storage | Menu/cafe `public`; QRIS `local`; export `exports` | `app/Services/MenuImageService.php`; `app/Actions/UploadQrisProofAction.php`; `config/filesystems.php` |

**Scheduler/queue:** `routes/console.php` menjadwalkan `exports:cleanup` harian dan `stock:release-expired-reservations` per menit, tetapi tidak ada profil yang menjalankan `schedule:run`/`schedule:work`. Compose produksi hanya punya worker `datamining`; worker `default,exports` hanya jika `docker-compose.worker.yml` dipakai. Akibatnya reservasi kedaluwarsa tidak dilepas dan export cleanup tidak berjalan.

**Vercel:** `vercel.json` hanya `web` + `mining`; tidak ada worker/scheduler/Daemon. `Dockerfile.vercel` masih menginstal `pdo_pgsql`, `pgsql`, `pdo_mysql`, `pdo_sqlite`, dengan `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`.

**VPS:** Compose existing memakai PostgreSQL 18; image `app` NGINX + PHP-FPM. Belum ada spec, TLS, backup, atau scheduler.

### 4.4 Permukaan fitur

| Permukaan | Entry point | Flag/gate sekarang | Target vps | Target vercel | Target android |
|---|---|---|---|---|---|
| Auth staff | `/kasir/login`, `/admin/login`, `/ubah-sandi`, `/kasir/pemulihan` | Rate limit controller; guard `web`/`admin` | Ya | Ya | Tanpa login (D8) |
| Kasir | `/kasir/*` | `auth:web`, `role:cashier`, `password.changed` | Ya | Ya | Ya |
| Admin Filament | `/admin/*` | `auth:admin`; auto-discovery | Ya | Ya | Whitelist |
| Customer web | `/pelanggan/*` | `feature:customer_web` | Ya | Ya | Cut |
| Customer API | `/api/pesanan*` | `profile.capability:customer_api` + `feature:customer_api` | Ya | Ya | Cut eksplisit |
| QRIS proof | `/kasir/pesanan/{order}/qris/proof`, `/api/pesanan/{order}/qris-proof` | `profile.capability:qris_proof` + `feature:qris_proof` | Ya | Ya | Cut |
| Struk publik | `/struk-pesanan/{token}` | `profile.capability:receipt` | Ya | Ya | Cut |
| Export | `/admin/ekspor-laporan` + queue `exports` | `profile.capability:exports` + `feature:exports` | Ya | Ya (Daemon) | Cut |
| Data mining | 5 resource + 22 widget + FastAPI | `profile.capability:datamining_run` + `feature:datamining` + LimitGuard | Ya | Ya (gate G6) | Cut/snapshot |
| QR meja | `CafeTableResource` | Auth admin | Ya | Ya | Cut |

**Filament:** 14 resource, 5 page, 27 widget (22 mining; 5 dashboard: `DashboardStatsWidget`, `PenjualanChartWidget`, `PemakaianBahanBakuWidget`, `TopMenuWidget`, `TopBahanBakuWidget`). `AdminPanelProvider` memakai `discoverResources`, `discoverPages`, `discoverClusters`, `discoverWidgets`; belum ada whitelist.

**Target flag allowlist** (6, `config/features.php`): `customer_web` (`FEATURE_CUSTOMER_WEB`), `customer_api` (`FEATURE_CUSTOMER_API`), `qris_proof` (`FEATURE_QRIS_PROOF`), `receipt_whatsapp` (`FEATURE_RECEIPT_WHATSAPP`; hanya link/share WhatsApp), `datamining` (`FEATURE_DATAMINING`; capability `datamining_run`), `exports` (`FEATURE_EXPORTS`). Current-state evidence: `config/features.php` saat ini juga memiliki `prophet` (`FEATURE_PYTHON_PROPHET`); target menghapusnya dari deployment flag. `receipt_whatsapp` tidak mengatur route publik `/struk-pesanan`; UI mining belum otomatis memotong route/panel.

**Cut Android (D5/D6/D7/D12):** `CafeTableResource`, `UserResource`, 5 resource mining (`AsosiatifMenuResource`, `KlasterisasiBahanBakuResource`, `KlasterisasiMenuResource`, `PrediksiBahanBakuResource`, `PrediksiMenuResource`), `ExportReports`, queue export, seluruh `/pelanggan/*` + `/api/pesanan*` + struk publik, upload QRIS/gambar, 22 widget mining, halaman struk/cetak, customer accounts/QR login.

### 4.5 Frontend

| Metrik | Angka commit | Bukti |
|---|---:|---|
| Total file JS/JSX/TS/TSX | 105 | `git ls-files 'resources/js/**'` |
| `.jsx` / `.js` / `.ts`/`.tsx` | 89 / 16 / 0 | `git ls-files` |
| LOC | 8.667 | `wc -l` |
| Inertia pages | 20 | `resources/js/Pages` |
| Page shim dua baris | 18 | `grep -rln "export { default } from '@/features" resources/js/Pages` |
| Inline style | 61 di 8 file | `grep -ro "style={{" resources/js` |
| `theme.js` | 149 baris; 6 import | `wc -l`; `rg -n "theme" resources/js` |
| `tsconfig`/typecheck | Tidak ada | Tidak ada `tsconfig*`/script typecheck |

`resources/js/features/{cashier,customer,receipt}` sudah ada; `Pages` 20 halaman dengan 18 shim; `Components/ui/ds` design system; `Components/ui` lain sisa shadcn; `app.jsx` entry Vite; `bootstrap.js` memuat axios/Ziggy.

### 4.6 CSS

| File | Baris | Peran | Target |
|---|---:|---|---|
| `resources/css/system/tokens.css` | 288 | Token warna/surface/text/action/status | Source of truth |
| `resources/css/system/primitives.css` | 878 | Primitive `.ds-*` | Dipertahankan; 6 hex pindah token |
| `resources/css/system/customer.css` | 2.335 | Surface pelanggan | 8 file fitur ≤400 baris |
| `resources/css/cashier.css` | 3.758 | Surface kasir | 10 file fitur ≤400 baris |
| `resources/css/app.css` | 81 | Tailwind + token shadcn | Dihapus; base `system/base.css` |
| `resources/css/cashier-mobile.css` | 121 | Layout mobile kasir | Gabung `features/cashier/responsive.css` |
| `resources/css/system/typography.css` | 132 | Tipografi | Dipertahankan |
| `resources/css/filament/financial-table.css` | 92 | Tabel Filament | Exception Filament |
| `resources/css/filament/admin/theme.css` | 19 | Theme Filament | Dipertahankan |
| **Total** | **7.704** | — | 7.685 tanpa theme Filament |

Tailwind masih global lewat `app.css`; login/shadcn dan Filament memakainya. Cashier/customer dominan native + token, tetapi masih ada sisa Tailwind, 86 hex cashier, 3 hex customer, dan 61 inline style. `theme.js` menduplikasi palet; tidak ada typecheck.

### 4.7 Auth dan keamanan

| Area | Kondisi sekarang | Bukti |
|---|---|---|
| Guard | `web` (cashier), `admin` (Filament) | `config/auth.php`; `AdminPanelProvider` |
| Session | `SESSION_DRIVER=database`; tabel `sessions` | `config/session.php`; migrasi `2026_06_28_000017` |
| Login kasir | Rate limit 5/60 detik hanya saat password salah | `app/Http/Controllers/Auth/AuthController.php` |
| Login customer | Route ada; handler redirect ke menu (stub) | `AuthController::showCustomerLogin/customerLogin` |
| Recovery | Kode 12 karakter, bcrypt, sekali pakai, tanpa expiry; hanya cashier | `RecoveryCodeService`; `RecoveryLoginController` |
| Admin recovery | `admin:recover` hanya CLI local/testing | `AdminRecover.php`; `LocalConsoleGuard` |
| Audit | `AuthAuditLogger` ke log (`auth.*`), bukan DB | `app/Services/Auth/AuthAuditLogger.php` |
| PIN/biometric | Tidak ada | — |
| Demo user | Password `password`; demo-only | `UserSeeder`; `DatabaseSeeder` |
| CSRF/rate limit | Exemption blanket sudah dihapus; API 60/menit; reset 5/menit; ubah sandi 10/menit | `bootstrap/app.php`; `routes/api.php`; `routes/web.php` |
| Android | Tanpa login/PIN; device lock; SQLite unencrypted; risiko diterima | D8; §12.2 |

Audit kredensial hanya log, dan D9 mengizinkan pruning log; karena itu schema `audit_events` dibuat sekali di P2-04 (L-SCHEMA), lalu dikonsumsi P9-02 (L-AUTH). `[PERLU VERIFIKASI: Security, G8]` kebutuhan compliance retensi audit.

### 4.8 Tes dan CI

| Area | Kondisi sekarang | Bukti |
|---|---|---|
| Test method | 526 | `grep -rn "public function test" tests` |
| Feature/Unit | 80 Feature + 16 Unit (14 PHP + 2 JS) | `git ls-files` |
| Default runner | `phpunit.xml` memaksa PostgreSQL; baseline P0-02 memakai `phpunit.sqlite.xml` eksplisit sampai P1-12 mengganti default | `phpunit.xml`; `phpunit.sqlite.xml` |
| SQLite runner | `phpunit.sqlite.xml` in-memory | `phpunit.sqlite.xml` |
| CI PHP | `php-pgsql` + matrix sqlite/mysql; tanpa 8.4 | `.github/workflows/ci.yml` |
| CI Node | ESLint + Vite build; tanpa typecheck/Vitest | `.github/workflows/ci.yml`; `package.json` |
| CI Python | pytest parity + pydocstyle | `.github/workflows/ci.yml` |
| Static | Pint; PHPStan opsional (tidak terpasang); guard nama legacy | `.github/workflows/ci.yml`; `composer.json` |
| Security | Composer/npm/pip audit, Gitleaks, Semgrep, Trivy manual | `.github/workflows/ci.yml` |
| Playwright | 6 spec; tidak di CI | `playwright.config.ts`; `docs/testing.md` |
| Eksekusi lokal | Tidak dapat dijalankan: `vendor/` tidak ada | `php artisan` gagal autoload |

### 4.9 Docs drift

`README.md` masih menyebut Inertia v2, Bootstrap 5.3, PostgreSQL 18, dan FrankenPHP/NGINX; `.env.example` memakai `pgsql`; `.env.vercel.example` memakai MySQL/TiDB + session/cache database dan menyebut Vercel Blob S3-compatible (salah); `docs/deployment/README.md` memuat 4 profil lama; `docs/deployment/tidb-vercel.md` menyebut Vercel Blob S3 API (salah), `lan-vps.md`, `lite-sqlite.md`, `database-backup-restore.md`, `docs/testing.md`, `database-portability.md`, `migrations-baseline.md`, `nativephp-cut-features.md`, `comment-style.md`, `overhaul-status.md`, dan dua dokumen design system sudah tidak cocok. Baseline draft menyebut sekitar 140 penyebutan PostgreSQL/MySQL/TiDB/MariaDB/SQL Server di dokumen aktif; target 0 dan hitung ulang di P9-01. `[PERLU VERIFIKASI: Tech Writer, G8]` Peta rewrite ada di §14.8.

## 5. Arsitektur target

### 5.1 Satu codebase + profile layer

Prinsip:

- Satu codebase Laravel. Perbedaan profil adalah komposisi konfigurasi, bukan fork controller/service/model.
- Profil tidak ditebak dari `APP_ENV`, `APP_URL`, atau keberadaan direktori. Satu-satunya sumber: `APP_PROFILE`.
- Semua keputusan profil lewat `App\Profiles\ProfileManager`; tidak ada `env('FEATURE_*')` langsung di controller/service.
- Profil tidak dikenal **fail closed**: boot berhenti, bukan diam-diam memakai driver/fitur default.

```text
┌────────────────────────── SHARED CORE ──────────────────────────┐
│ app/Actions, Services, Models, Policies, Enums                  │
│ app/Filament/{Resources,Pages,Widgets} — satu definisi          │
│ resources/js (TypeScript + native CSS tokens)                   │
│ routes/web.php (kasir/admin), routes/console.php                │
│ database/migrations (23 create-only + additive baru)            │
└──────────────────────────────┬──────────────────────────────────┘
                               │
┌──────────────────────────────▼──────────────────────────────────┐
│ PROFILE LAYER (tanpa logika bisnis)                             │
│ app/Profiles/Profile (enum) + ProfileManager                    │
│ config/profiles.php + config/features.php (kill switch)         │
│ ProfileServiceProvider: route loader, disk, queue, session, auth│
│ Middleware: profile.capability, block-android-customer,         │
│             android.owner                                       │
└───────┬──────────────────────┬──────────────────────┬───────────┘
        │                      │                      │
┌───────▼────────┐   ┌─────────▼────────┐   ┌─────────▼──────────┐
│ vps            │   │ vercel           │   │ android            │
│ NGINX + FPM    │   │ FrankenPHP       │   │ NativePHP v4       │
│ SQLite file    │   │ libSQL/Turso     │   │ SQLite app storage │
│ local disk     │   │ S3/R2            │   │ local app storage  │
│ database queue │   │ Daemons + cron   │   │ sync queue         │
│ worker+sched   │   │ cookie/array     │   │ database session   │
│ full Filament  │   │ full Filament    │   │ Filament whitelist │
└────────────────┘   └──────────────────┘   └────────────────────┘
```

1. `config/profiles.php` adalah sumber kebenaran kapabilitas. `config/features.php` hanya kill switch: boleh mematikan fitur yang diizinkan profil, tidak boleh menyalakan fitur yang dipotong.
2. Route customer tidak didaftarkan di Android; middleware blokir tetap ada sebagai pertahanan kedua (§8.3).
3. Panel Filament: auto-discovery hanya di `vps`/`vercel`; Android whitelist eksplisit (§8.4).
4. Semua path disk di database relatif dan logis (`menus/foo.webp`), bukan URL.
5. Frontend: full TypeScript (React 19/Inertia); kasir & pelanggan memakai native CSS + token; Filament tetap Tailwind (D11).

### 5.2 Runtime topology per profil

#### VPS

```text
Internet → host TLS (Caddy / NGINX / Certbot) → 127.0.0.1:8080
          → container app: NGINX + PHP-FPM 8.5.12
             ├── SQLite WAL /data/database.sqlite (volume minepos-data)
             ├── worker        queue:work default,exports
             ├── mining-worker queue:work datamining (1)
             ├── scheduler     schedule:work
             └── datamining    FastAPI (stateless compute, tanpa akses DB)
Volume: minepos-data:/data (single source DB path); /srv/minepos/{storage,backups} (bind host)
```

Satu instance; tanpa load balancer; tanpa dua host menulis file SQLite yang sama. Worker/scheduler proses terpisah, tetapi SQLite membuat penulis berjalan bergantian. TLS tidak di dalam container app; pilihan Caddy/NGINX/Certbot di host.

#### Vercel

```text
Client → Vercel router/WAF
   ├── service `web` (container FrankenPHP, Dockerfile.vercel)
   │     ├── Turso/libSQL remote
   │     ├── S3/R2: media, private, exports (tanpa disk chart)
   │     ├── cookie session + array cache + rate_limits DB
   │     └── tabel jobs di Turso
   ├── Daemon `worker`    → queue:work default,exports,datamining
   ├── Daemon `scheduler` → schedule:work
   ├── Vercel Cron (fallback/komplementer, daily; per-minute jika Pro)
   └── service `mining` (FastAPI, binding DATAMINING_URL)
```

Filesystem ephemeral: tanpa `storage:link`, SQLite file, atau file bisnis di container. Vercel Daemons adalah public beta: production only, tanpa autoscale, fixed instances, ephemeral storage, kuota plan. `[PERLU VERIFIKASI: DevOps, G6]` untuk skema `vercel.json`, kuota, dan perilaku daemon pada akun nyata.

#### Android

```text
Tablet Android 13+ (arm64, RAM 4 GB)
  → NativePHP 4.9.0 (PHP 8.4.28) → Laravel + Inertia/React WebView
     ├── SQLite app storage (WAL, busy_timeout, IMMEDIATE)
     ├── local app storage (media, private, backup)
     ├── auto-login owner (guard web + admin)
     └── Filament whitelist + layar kasir React; tanpa queue/scheduler/server
```

Satu tablet, satu writer. Tanpa login/PIN aplikasi v1; lock OS/DPC (device lock/kiosk) adalah kontrol akses yang diuji (risiko §12.2). Auto-login owner adalah mekanisme teknis, bukan kontrol keamanan.

### 5.3 Deteksi profil dan konfigurasi

`APP_PROFILE` wajib di produksi; nilai valid `vps`, `vercel`, `android`. `config/profiles.php` memuat `active`, `profiles.<name>.capabilities`, `database`, `storage` (map disk logis), `session`, `cache`, `queue`, `auth`, `mining`, dan `filament`.

| Komponen | Path target | Tanggung jawab |
|---|---|---|
| Enum | `app/Profiles/Profile.php` | `Vps`/`Vercel`/`Android`; `fromConfig()` |
| Manager | `app/Profiles/ProfileManager.php` | `current()`, `is()`, `capability()`, `disk()`, `queue()` |
| Provider | `app/Providers/ProfileServiceProvider.php` | Validasi boot, bind route/storage/queue/session |
| Middleware | `app/Http/Middleware/EnsureProfileCapability.php` | Alias `profile.capability:...`; 404 |
| Middleware | `app/Http/Middleware/BlockAndroidCustomerSurface.php` | Blokir `pelanggan`, `api/pesanan`, `struk-pesanan` |
| Middleware | `app/Http/Middleware/AndroidOwnerLogin.php` | Auto-login owner |
| Route loader | `bootstrap/app.php` `then:` | Muat route customer hanya bila kapabilitas aktif |
| Command | `app/Console/Commands/ProfileCheck.php` | `profile:check` validasi env/capability/route |

Aturan:

1. Nilai tidak boleh berubah di tengah request; `ProfileManager` singleton.
2. `APP_PROFILE` hilang di `production` → exception saat boot dengan daftar nilai valid. Jangan fallback ke `vps`.
3. Nilai tidak dikenal → exception, termasuk local/testing. Hanya local/testing yang boleh default `vps` bila env benar-benar kosong.
4. `Feature::enabled($flag)` memakai mapping eksplisit **flag → capability**, bukan nama flag langsung: `customer_web`→`customer_web`, `customer_api`→`customer_api`, `qris_proof`→`qris_proof`, `receipt_whatsapp`→`receipt`, `datamining`→`datamining_run`, `exports`→`exports`. Hasilnya `ProfileManager::capability($capability) && config("features.{$flag}", true)`; flag tak dikenal = false; capability false selalu menang. `Feature::all()` hanya mengembalikan enam flag allowlist.
5. Route file: `routes/web.php` (kasir/admin), `routes/customer-web.php`, `routes/customer-api.php`; route struk ada di file customer-web.
6. Matriks status fitur ada di §8.2; registry 13 capability key dan boolean per profil ada di §5.3. Titik penegakan ada di kolom “Penegakan” §8.2.

**Capability keys (13, exact):** `customer_web`, `customer_api`, `receipt`, `qris_proof`, `image_upload`, `exports`, `datamining_run`, `datamining_snapshot`, `filament`, `queue`, `scheduler`, `auth`, `admin_lite`. Setiap profil wajib memuat seluruh key dengan boolean eksplisit; key hilang/unknown/non-boolean menggagalkan boot dan `profile:check`. `vercel.exports`/`vercel.datamining_run` default `false` sampai G6; `android.filament` `true` untuk whitelist dan dapat diturunkan ke `admin_lite` setelah P7-05.

| Capability | vps | vercel | android |
|---|---:|---:|---:|
| `customer_web` | true | true | false |
| `customer_api` | true | true | false |
| `receipt` | true | true | false |
| `qris_proof` | true | true | false |
| `image_upload` | true | true | false |
| `exports` | true | false | false |
| `datamining_run` | true | false | false |
| `datamining_snapshot` | true | true | true |
| `filament` | true | true | true |
| `queue` | true | true | false |
| `scheduler` | true | true | false |
| `auth` | true | true | false |
| `admin_lite` | false | false | false |

`vercel.exports`/`vercel.datamining_run` dapat dipromosikan ke `true` hanya di deployment config setelah G6; `android.filament` dapat diturunkan ke `false` dan `android.admin_lite` ke `true` setelah P7-05, mutually exclusive.

**Kill-switch allowlist (6, exact):** `customer_web`, `customer_api`, `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`. Prediction/heavy analytics adalah sub-gate `datamining` + `LimitGuard`. `receipt_whatsapp` hanya mematikan link/share WhatsApp; route publik `/struk-pesanan/*` tetap memakai capability `receipt`, bukan flag WhatsApp.

### 5.4 PHP/runtime parity

| Runtime | Versi | Catatan |
|---|---|---|
| VPS | PHP 8.5.12 | Image `Dockerfile`; patch keamanan 8.5.x terbaru |
| Vercel | PHP 8.5.12 | FrankenPHP `1.13.3-php8.5.12-bookworm` |
| Android | PHP 8.4.28 bundled NativePHP 4.9.0 | Tidak dapat diganti tanpa build kustom; ICU binary wajib untuk Filament |
| CI | 8.4 terbaru + 8.5 terbaru | Dua job; SQLite file + memory |
| Composer platform | 8.4 terbaru | Lock harus resolve di 8.4 dan 8.5 |

1. `composer.json` berubah ke `php: ^8.4`; `config.platform.php` ke patch 8.4 terbaru; resolusi dependency diulang tanpa `--ignore-platform-req`.
2. Dilarang sintaks/API 8.5-only di `app/`, `database/`, `routes/`, `config/` (pipe operator, `clone with`, `#[\NoDiscard]`, dan fitur lain yang terdeteksi PHPCompatibility). `[PERLU VERIFIKASI: Backend, G1]` untuk daftar pasti versi PHPCompatibility.
3. CI: `phpunit.xml` (file SQLite) di 8.4 dan 8.5; `php -l` seluruh `app/`, `database/`, `routes/`, `config/` dengan binary 8.4; job PostgreSQL/MySQL dihapus.
4. Gate patch: CVE critical ≤7 hari di kedua runtime. P0-06 mencatat `nativephp/mobile` 4.9.0 → binary 4.2.2 → **PHP 8.4.28** (di atas fixed 8.4.27), jadi CVE-2026-109618/109619 bukan blocker pada manifest. P7-01 tetap harus merekam versi paket (pin ≥4.6.1), URL/checksum manifest, output `native:install`, dan `php -v` artefak terpasang; jika <4.6.1/<8.4.27 atau berbeda dari manifest, Android diblokir. `[PERLU VERIFIKASI: Security, G7]`
5. Jangan menurunkan server ke 8.4 demi parity; yang disamakan adalah kode dan lock, bukan runtime.
6. Tidak ada gerbang versi 8.5 di plan ini; gerbangnya adalah 8.4 compatibility + security patch gate.

### 5.5 Storage abstraction

| Disk logis | Isi | vps | vercel | android |
|---|---|---|---|---|
| `media` | foto menu, logo/hero, QRIS statis | `public` lokal | S3/R2 publik/CDN | app storage |
| `private` | bukti QRIS | `local` privat | S3/R2 privat | app storage (cut) |
| `exports` | XLSX | `exports` lokal | S3/R2 privat | tidak dipakai |

`config/profiles.php` memetakan nama logis; service tidak bercabang profil. Hanya tiga disk logis: `media`, `private`, `exports`; tidak ada disk `datamining` dan tidak ada object storage untuk chart. Chart data mining adalah spec JSON di `datamining_runs.payload` (§6.11), dirender widget Filament (P4-13). Data mining admin = Filament widgets; React chart rendering hanya masuk scope jika ada surface React yang secara eksplisit mengonsumsi chart data, selain itu bukan bagian data mining v1. Tambah `App\Support\StorageUrl` (`public()`, `temporary()`) dan ganti semua `asset('storage/...')`/`url('storage/...')` di `ChooseQrisAction`, `CustomerPaymentController` (P4-10), `Menu` (P4-09, L-SCHEMA), `MenuImageService`, `CafeProfileService`. Upload: validasi → store disk logis → tulis path DB setelah store → hapus file lama setelah commit (`DB::afterCommit`); tidak ada file I/O di dalam transaksi. Vercel memakai bucket privat + signed URL 5–15 menit untuk `private`/`exports`, `media` publik/CDN, tanpa `storage:link`; Android membaca app storage dan upload cut. Batas menu 5 MB, logo/hero 2 MB, QRIS 5 MB; batas body Vercel dicek atau presigned upload `[PERLU VERIFIKASI: DevOps, G6]`. Dependency `league/flysystem-aws-s3-v3` ditambahkan lewat slot Composer L-INTEGRATION P4-08 (bukan diedit langsung L-STORAGE).

### 5.6 Queue dan scheduler per profil

| Aspek | vps | vercel | android |
|---|---|---|---|
| Driver | `database` | `database` (Turso) | `sync` |
| Worker default/exports | `queue:work --queue=default,exports --sleep=3 --tries=1 --timeout=1800` | Daemon `worker` (lihat di bawah) | tidak ada |
| Worker mining | `queue:work --queue=datamining --tries=1 --timeout=900` (concurrency 1) | Daemon `worker` termasuk `datamining` | tidak ada |
| Scheduler | `schedule:work` | Daemon `scheduler` `schedule:work`; Cron harian sebagai fallback | tidak ada |
| Job panjang | mining 900 s, export 1800 s | mining/export 1800 s di Daemon; FastAPI harus muat batas memori/durasi | tidak diizinkan |
| Retry | `tries=1`; `retry_after` > timeout | sama | N/A |

**Vercel Daemons (target):**

| Daemon | Perintah | Fungsi | Catatan |
|---|---|---|---|
| `worker` | `php artisan queue:work --queue=default,exports,datamining --sleep=3 --tries=1 --timeout=1800` | Konsumsi semua queue | Fixed instance, tanpa autoscale; beta |
| `scheduler` | `php artisan schedule:work` | Menjalankan `routes/console.php` | Alternatif: Vercel Cron harian; per-minute butuh Pro |

1. VPS: satu worker biasa, satu mining (concurrency 1), satu scheduler; jangan jalankan `schedule:work` dan cron `schedule:run` bersamaan. `routes/console.php` (P3-12) menjadwalkan `exports:cleanup`, `stock:release-expired-reservations`, `datamining:prune`, `ops:prune`, `qris:prune`, `backup:verify`; pembuatan backup DB dijalankan host cron/script, bukan Laravel scheduler, sedangkan `backup:verify` hanya memverifikasi backup (P5-09).
2. Vercel: **Pro default** untuk dua daemon selalu-on sebulan. Hobby 420 GB-hours + 5 Active CPU-hours/bulan; pilot Hobby hanya **satu 1 GiB daemon** dengan Supervisor menjalankan `queue:work` + `schedule:work`, konservatif ≤9 hari (cap teoretis ~17,5 hari pada 1 GiB). Dua 2 GiB daemon hanya ~4,4 hari dan **tidak** dipakai untuk pilot. Fallback bila tidak layak: worker eksternal (Fly/Railway/VPS kecil) atau VPS-only untuk mining/export berat; jangan memakai `QUEUE_CONNECTION=sync` di produksi Vercel. Worker daemon harus punya binding ke service `mining` (`DATAMINING_URL`); daemon tidak mewarisi binding web. `[PERLU VERIFIKASI: DevOps, G6]` untuk sintaks daemon/binding.
3. Android: pekerjaan waktu opportunistik saat boot/sebelum transaksi (reservasi, sesi idle, checkpoint/prune). Semua job idempotent dan memeriksa status record sebelum menulis; `schedule:work`/daemon `scheduler` tidak bersamaan dengan cron `schedule:run` untuk job yang sama.

### 5.7 Session dan cache per profil

| Aspek | vps | vercel | android |
|---|---|---|---|
| Session | `database` | `cookie` terenkripsi | `database` |
| Cache | `database` | `array` per request | `database` |
| Cookie | secure, httpOnly, lax | secure; `APP_KEY` stabil | secure=false; httpOnly |
| Rate limiter | cache DB | tabel `rate_limits` + WAF | cache DB |

1. Vercel array cache membuat `Cache::remember` (Setting/CafeProfile) hanya satu request; data mining tidak boleh di cache. `RateLimiter` default memakai cache, sehingga binding `App\Support\DatabaseRateLimiter` (tabel `rate_limits`, atomik) + WAF wajib. `[PERLU VERIFIKASI: DevOps, G6]`
2. VPS/Android: cache DB berarti setiap `Cache::put` adalah write SQLite; batasi cache data kecil, jangan blob besar.
3. Cookie Vercel harus kecil; flash/state besar jangan di session; Filament/Livewire dengan cookie session wajib diuji (P6-02) `[PERLU VERIFIKASI: Backend, G6]`. Android session DB bertahan setelah app ditutup; lifetime 720 menit, `SESSION_EXPIRE_ON_CLOSE=false`.

### 5.8 Auth per profil

| Aspek | vps | vercel | android |
|---|---|---|---|
| Kasir | login web + role cashier | sama | auto-login owner; admin boleh route kasir |
| Admin | login admin (Filament) | sama | auto-login owner pada guard admin |
| Pelanggan | identitas sesi | sama | cut |
| Reset/recovery | password reset + recovery code | sama | tidak dipakai |
| Rate limit | cache DB | `rate_limits` + WAF | lokal |

Android:

- `AndroidOwnerLogin` sebelum `TrackCashierHistory`; buat owner dari `ANDROID_OWNER_NAME`/`ANDROID_OWNER_EMAIL` + password acak 64 karakter, `must_change_password=false`; login ke guard `web` dan `admin`. `RoleMiddleware` mengizinkan admin melewati `role:cashier` hanya di Android.
- `EnsurePasswordChanged` tidak memblokir owner; panel tanpa login/logout; route `/kasir/login`, reset, recovery, dan logout tidak didaftarkan di Android (atau redirect ke kasir); `AuthController` tidak dipakai.
- Risiko: tablet dalam keadaan unlocked = akses penuh ke kasir dan admin; logout bukan security boundary karena auto-login. Tidak ada audit “siapa”; semua aksi tercatat sebagai owner. Mitigasi lock OS/DPC dan sign-off §12.2.

### 5.9 Data mining per profil

Target: FastAPI menjadi **stateless compute**; Laravel memiliki data, batas, status, dan hasil. Ini menghilangkan penulis DB kedua dan ketergantungan Python pada driver Turso.

| Aspek | vps | vercel | android |
|---|---|---|---|
| Compute | FastAPI lokal (compose) | service `mining` (jika gate G6) | tidak ada |
| Trigger | queue `datamining` | Daemon `worker` | tidak ada |
| Input | dataset agregat terbatas dari Laravel | dataset agregat terbatas | snapshot read-only |
| Output | summary/tables + chart spec | summary/tables + chart spec | summary/tables saja |
| Chart | spec JSON di payload; tanpa file gambar | spec JSON di payload; tanpa file gambar | tidak ada; snapshot Android tanpa chart spec |
| DB access Python | tidak ada | tidak ada | tidak ada |

Alur:

1. `DataminingRunAction` validasi flag/LimitGuard/rentang → buat run dengan `public_id` → status `queued`.
2. Job membangun dataset agregat bounded (cursor/`chunkById`, batas tanggal, 500 baris/table, 100 rules, 365 titik/seri, 20 series/chart) dan mengirim `POST /compute` ke FastAPI dengan API key.
3. FastAPI mengembalikan summary/tables JSON + chart spec; Laravel menyimpan semuanya di `datamining_runs.payload` dengan `payload_schema_version` 2; tidak ada file chart yang ditulis atau diunggah. `all_items` 44-subplot dipecah per panel/series ≤20 sebagai default; bila split masih >256 KB/20 series dipakai summary/tabel bounded; on-demand stream hanya bila keduanya gagal.
4. Status `completed`/`failed`; tidak ada retry tak terbatas.
5. Python tidak menerima kredensial DB, tidak menulis tabel aplikasi, dan tidak membaca Turso.
6. Gate G4: handoff stateless harus lulus sebelum Vercel mining diaktifkan. Jika gagal, Vercel mining read-only snapshot atau dimatikan; mining live VPS-only. Jangan menambah adapter Turso langsung.

### 5.10 Customer features per profil

| Permukaan | vps | vercel | android |
|---|---|---|---|
| `/pelanggan/*` | ya | ya | tidak |
| `/api/pesanan*` | ya | ya | **diblokir eksplisit** |
| QR meja + `CafeTableResource` | ya | ya | tidak |
| Struk publik `/struk-pesanan/{token}` | ya | ya | tidak |

Target: `customer_web` mengatur `/pelanggan/*`; `customer_api` mengatur `/api/pesanan*`; capability `receipt` mengatur `/struk-pesanan/*`; `receipt_whatsapp` hanya link/share WhatsApp. Android mematikan ketiga capability dan memakai route loader + middleware blokir (§8.3). Current-state: `feature:customer_web` hanya membungkus `/pelanggan`; `routes/api.php` belum punya gate; `/struk-pesanan` masih ikut `receipt_whatsapp`.

### 5.11 Admin/Filament per profil

Android memakai whitelist 7 resource/4 page/5 widget; vps/vercel auto-discovery 14/5/27. Panel Android tidak boleh memakai `discoverResources()`, `discoverPages()`, `discoverClusters()`, atau `discoverWidgets()`; daftar pasti §8.4.

## 6. Strategi database

### 6.1 Satu keluarga SQLite

| Profil | `DB_CONNECTION` | Lokasi | Catatan |
|---|---|---|---|
| `vps` | `sqlite` | `/data/database.sqlite` (volume `minepos-data:/data`; host backup terpisah) | WAL, file persisten, satu instance |
| `vercel` | `libsql` | Turso remote | Tanpa file; kunci `libsql` mengikuti candidate B bila GO |
| `android` | `sqlite` | app storage | Satu tablet, satu writer |
| Tes default | `sqlite` | `database/testing.sqlite` | File-backed, WAL, busy timeout |
| Tes cepat | `sqlite` | `:memory:` | Subset Unit/Feature |
| Turso contract | `libsql` | database Turso sementara | Nightly/manual dengan secret |

Perubahan config:

- `config/database.php`: sisakan `sqlite` + `libsql`; hapus `mysql`, `mariadb`, `pgsql`, `sqlsrv`, `redis`, dan `use Pdo\Mysql`.
- `.env.example` → SQLite; hapus host/port/user/password/TiDB/`FORWARD_DB_PORT`.
- `.env.vercel.example`/`.env.tidb.example` → template libSQL; `.env.tidb.example` dihapus atau diganti nama.
- `DbDialect` hanya `sqlite`/`libsql`; driver tak dikenal melempar exception.
- `phpunit.xml` → SQLite file; `phpunit.sqlite.xml` → `phpunit.memory.xml` (in-memory subset).
- `Dockerfile`/`Dockerfile.vercel` → hapus `pdo_pgsql`, `pgsql`, `pdo_mysql`; pertahankan `pdo_sqlite`, `sqlite3`.
- `docker-compose.yml`/`docker-compose.lite.yml`/`docker-compose.worker.yml` → hapus service PostgreSQL dan dependensi `pgsql`.

### 6.2 Keputusan driver Turso dan spike G1

**Candidate A — `turso/libsql-laravel` v0.2.0 — NO-GO untuk repo ini.** Composer-nya membutuhkan `illuminate/database ^11|^12`, sedangkan repo memakai Laravel 13.40; rilis terakhir 2025-06-18 dan masih memakai `turso/libsql` `dev-master` + `ext-ffi`. **Jangan dispike**; hanya dipertimbangkan ulang jika upstream merilis dukungan Laravel 13 dengan client yang dipin.

**Candidate B — `tursodatabase/turso-driver-laravel` v1.7.1 — satu-satunya kandidat spike.** Native libSQL extension; README mengklaim Laravel 13/PHP 8.5. Klaim itu harus dibuktikan pada codebase ini, bukan hanya README. Pin driver, installer (`darkterminal/turso-php-installer ^2.2`), dan extension; tanpa `dev-master`.

| Kriteria | B: `tursodatabase/turso-driver-laravel` (native extension) |
|---|---|
| Bentuk | Ekstensi PHP native libSQL + paket Composer; installer `darkterminal/turso-php-installer ^2.2` |
| Image | Compile/install extension `libsql` di `Dockerfile.vercel`; cocokkan NTS/TS dengan PHP 8.5.12; verifikasi `php -m` |
| Risiko | ABI/image, ukuran, patch extension, klaim Laravel 13 README belum diverifikasi |
| Sync/replica | Verifikasi; bukan asumsi |
| Fallback | Build extension di image; jika NO-GO, Vercel ditunda/VPS-only; **bukan** candidate A |

Spike timebox 3 hari, satu branch, **B-only**, tanpa mengubah produksi:

1. Pasang hanya candidate B di `Dockerfile.vercel` (PHP 8.5.12, bookworm, FrankenPHP 1.13.3) dan job CI PHP 8.4/8.5. Catat candidate A sebagai NO-GO di ADR; jangan mengalokasikan waktu spike untuk A.
2. Buat database Turso; jalankan 23 create-only migration dari nol.
3. Jalankan tes SQLite file yang diarahkan ke `libsql` (subset Feature + contract).
4. Uji FK cascade/set null/restrict, unique violation + nama kolom, decimal, JSON TEXT, `useCurrent()`, datetime, `BEGIN IMMEDIATE`, `lockForUpdate` (harus tidak error walau no-op), batch insert 1.000, `chunkById`.
5. Kontensi: 2 worker + 1 web, 100 order; tanpa oversell/kode ganda/deadlock yang tidak ter-retry.
6. Kegagalan jaringan, HTTP 429, token kedaluwarsa; error dipetakan.
7. Ukur p95, memori, ukuran image, cold start; jalankan queue dan export ke object storage.
8. Catat PASS/FAIL per kriteria di `docs/adr/NNNN-turso-driver.md`.

Lulus minimum: 23/23 create-only migration (plus additive yang ada), FK/unique ditegakkan, 100 transaksi tanpa kehilangan data, semua tes SQLite lulus, retry locking terbukti, image/cold start dalam anggaran.

Keputusan: **GO B** → masuk `composer.json`. **NO-GO B** → Vercel tidak dirilis; jangan diam-diam pindah ke PostgreSQL/MySQL/TiDB dan jangan fallback ke candidate A. Opsi: VPS-only atau tunda Vercel. Nama kunci config `libsql` mengikuti paket B. `[PERLU VERIFIKASI: DB Engineer, G1]`

### 6.3 Aturan portabilitas schema

1. **Blueprint only.** Tidak ada DDL `DB::statement`, `PRAGMA`, atau SQL driver di migrasi.
2. **JSON = TEXT.** `$table->json()` disimpan TEXT; tanpa operator JSON/GIN/index ekspresi. Cast `array` di model.
3. **Decimal.** Kuantitas inventori/stok (`ingredient_batches.quantity`, `menu_ingredients.quantity_used`, `stock_adjustments.quantity*`, `stock_movements.quantity*`) memakai `decimal(10,3)` + cast `decimal:3`; uang integer rupiah. **Pengecualian:** `order_items.quantity` tetap integer dan `stock_reservations.quantity` tetap unsigned integer karena menyatakan jumlah porsi/item utuh (bukan decimal). Jangan bandingkan float `==`; pakai 3 desimal/bcmath.
4. **Public IDs.** PK `bigint`; `public_id` ULID unik untuk URL/API/export; kolom nullable saat schema ditambah, diisi command `public_ids:backfill`, unique index setelah backfill; `receipt_token` tetap UUID v4 (token kapabilitas).
5. **UTC timestamps.** Simpan UTC `Y-m-d H:i:s`; `config/app.php` `timezone=UTC`; tampilan `APP_DISPLAY_TIMEZONE` (default `Asia/Jakarta`); pengelompokan tanggal lewat `DbDialect::localDate()`. Larangan `useCurrent()` hanya berlaku untuk **tabel/migrasi baru** karena SQLite mengisi UTC. Tiga exception baseline dipertahankan dan **tidak** diubah: `stock_adjustments.adjusted_at`, `cashier_histories.last_activity_at`, `failed_jobs.failed_at`. 23 create-only baseline tidak diwajibkan mengubah `useCurrent()`.
6. **Email case-insensitive.** Lowercase sebelum simpan + unique; jangan andalkan `COLLATE NOCASE` (ASCII) atau collation MySQL.
7. **FK/index.** `foreign_key_constraints=true`; FK punya index anak; jangan duplikasi nama index. 75 deklarasi FK/unique/index dipertahankan; audit P2-03.
8. **No PRAGMA di migrasi.** `DbDialect::disableForeignKeys()` tidak dipanggil dari migrasi; `DemoCafeSeeder` yang memakai `Schema::disableForeignKeyConstraints()` diganti `migrate:fresh`/urutan delete.
9. **Destructive alter gate.** 23 create-only baseline **frozen**; jangan edit file-nya. Future **non-destructive add/modify** migrations diizinkan: kolom/tabel/index baru, perubahan nullable/default, backfill via command. **Destructive** (`dropForeign`, `dropColumn`, `renameColumn`, type change, `change`/`after` pada tabel besar) butuh gate + rollback plan terpisah; "no destructive alter" bukan larangan semua future modify.
10. **Index terbukti.** Query baru menjelaskan index; jangan tambah index low-cardinality tanpa `EXPLAIN QUERY PLAN`.
11. **Tanpa `enum()` native.** Gunakan string + cast enum; portabel di SQLite/libSQL.
12. **Tanpa sequence.** Tidak ada `CREATE SEQUENCE`; ID dari `AUTOINCREMENT`/rowid.

### 6.4 Runtime PRAGMA

| Setting | vps | android | vercel (libSQL) |
|---|---|---|---|
| `foreign_key_constraints` | true | true | true (verifikasi) |
| `journal_mode` | WAL | WAL | tidak applicable |
| `busy_timeout` | 5000 ms | 5000 ms | tidak applicable |
| `synchronous` | NORMAL | NORMAL | tidak applicable |
| `transaction_mode` | IMMEDIATE | IMMEDIATE | verifikasi |
| checkpoint | boot/backup | boot/backup | tidak applicable |

- WAL persisten per file; `busy_timeout`/`synchronous`/`transaction_mode` per koneksi.
- Turso remote tidak mengekspos PRAGMA file; jangan kirim `PRAGMA`. Perilaku `BEGIN IMMEDIATE` dan busy handling diuji di spike. `[PERLU VERIFIKASI: DB Engineer, G1]`
- `integrity_check` hanya di backup/restore dan boot Android, bukan request.
- Backup memakai `.backup`/`VACUUM INTO`, bukan `VACUUM` di DB aktif.

### 6.5 Concurrency, single writer, dan generator kode

`lockForUpdate()` muncul di 10 baris (9 pemanggilan aktual + 1 docblock): `UploadQrisProofAction`, `InventoryService`, `OrderLineBuilder`, `ReceivableService`, `AggregateStockValidator`, `StockReservationService`. Di SQLite itu tidak mengunci apa pun.

Aturan:

1. Semua transaksi tulis `BEGIN IMMEDIATE` (config `transaction_mode`).
2. Jangan andalkan `lockForUpdate`; ganti dengan conditional update + affected rows, unique + retry, kolom versi, atau baca-tulis dalam satu transaksi.
3. `App\Support\Database\SqliteRetry` menangkap `database is locked/busy`, retry 3x backoff 10–50 ms hanya untuk unit idempotent; bukan di sekitar file/HTTP.
4. Transaksi pendek; tidak ada HTTP/image processing/`Storage::put` di dalam.
5. `closeExpiredSessions()` dipindah ke scheduler (VPS)/Daemon (Vercel)/boot+interval (Android); `updateActivity()` tetap 60 detik.
6. Satu writer pada satu waktu, bukan satu proses: web/worker/scheduler boleh beberapa proses; dua host atau Python tidak boleh menulis DB yang sama.
7. Tes: 20 proses rebutan stok terakhir (satu sukses), 50 order tanpa kode ganda, dua pembayaran piutang tidak melebihi sisa, retry lock, kill -9 + `integrity_check=ok`. Jalankan di CI Linux dengan `proc_open`; tanpa skip.
8. `foreign_key_check` dijalankan setelah migrasi dan restore.

**Generator kode (koreksi target):**

| Generator | Implementasi sekarang | Target |
|---|---|---|
| `Order::generateCode()` | `MAX(SUBSTR(order_code, offset))` + `retryOnCodeCollision`; format `ORD-DDMMYY-NNNN` | Dipertahankan; dibungkus `BEGIN IMMEDIATE`; unique index + retry tetap lapisan kedua |
| `IngredientBatch::generateBatchCode()` | `MAX(SUBSTR(batch_code, offset))`; format `BAT-DDMMYY-NNN` | Dipertahankan; normalisasi ke command, bukan migrasi |
| `StockReconciliationService::generateAdjustmentCode()` | `COUNT(*) + 1` | **Diperbaiki**: pakai `MAX(SUBSTR(...))`/shared `CodeGenerator` + unique retry; COUNT tidak aman saat ada gap/void |

- `terminal_code` adalah kolom `orders`, bukan bagian dari format kode secara default.
- Prefix terminal di `order_code` (mis. `T01-ORD-...`) adalah `[PERLU KEPUTUSAN: Product, Q7]`; default plan: tidak ada prefix.
- Tabel `code_sequences` **tidak** ditambahkan di v1. Jika tes kontensi P1-07/P2-05 menunjukkan retry storm, keputusan tabel sequence diambil lewat `[PERLU KEPUTUSAN: DB Engineer, Q8]`; jangan menambah tabel diam-diam.
- Gap kode diperbolehkan; duplikat tidak.

### 6.6 ID, kode, dan schema version

| Elemen | Aturan |
|---|---|
| PK | `$table->id()` semua tabel bisnis |
| `public_id` | ULID unik (26 karakter), dibuat saat `creating`; nullable sampai command `public_ids:backfill`; unique index setelah P2-11; dipakai URL/API/export/import |
| Route binding | `{order:public_id}`, `{menu:public_id}`, `{ingredient:public_id}`; model `getRouteKeyName()` |
| `receipt_token` | UUID v4 unik; token publik, bukan pengganti `public_id` |
| `terminal_code` | `string(16)`, nullable, index; kolom `orders`; nilai `T01` di Android, `VPS-01`/`WEB` di server |
| `device_id` | `string(64)`, nullable; kolom `orders`; UUID perangkat disimpan di `app_settings` Android, null di Vercel |
| `order_code` | Tetap `ORD-DDMMYY-NNNN`; terminal tidak masuk kode secara default |
| `batch_code` | Tetap `BAT-DDMMYY-NNN`; normalisasi ke command |
| `adjustment_code` | Format existing; generator diperbaiki (MAX + retry) |
| `schema_version` | Integer di `app_settings`, ditulis `app:schema-version` setelah migrasi |

**`public_id` wajib pada 14 tabel:**

`public_id` wajib pada `users`, `menu_categories`, `menus`, `ingredients`, `ingredient_batches`, `orders`, `order_items`, `order_payments`, `batch_payments`, `stock_adjustments`, `stock_movements`, `cashier_histories`, `datamining_runs`, dan `report_exports`. Dipakai untuk route admin/kasir, export/import, dan signed download; `orders` tetap memakai `receipt_token` terpisah, dan `order_items`/`order_payments`/`batch_payments`/`stock_movements` hanya untuk export/import.

`public_id` bukan pengganti otorisasi; ownership check tetap. P2-04 hanya menambahkan kolom `public_id` **nullable** + index **non-unik** pada 14 tabel (schema-only; tanpa data write). Backfill adalah command `public_ids:backfill` milik P2-11 yang idempoten dan batch. Migrasi additive schema milik P2-11 menambahkan **unique index** setelah backfill selesai. Tidak ada data-writing migration; `schema_version` dinaikkan tiap rilis skema, bukan jumlah migrasi.

**Urutan deploy `public_id` pada DB existing:**
1. **Release A — deploy P2-04:** kolom `public_id` nullable + index non-unik.
1b. **Release B — deploy P2-11 command code** (`public_ids:backfill`, `public_ids:verify`) **tanpa** unique-index migration. Pastikan `php artisan list` memuat kedua command sebelum backfill; jangan sampai `command not found`.
2. Jalankan `php artisan public_ids:backfill` (idempoten, batch, `--dry-run`).
3. Assert `SELECT COUNT(*) FROM <table> WHERE public_id IS NULL` = 0; `php artisan public_ids:verify` boleh dipakai sebagai guard.
4. **Release C — deploy P2-11 unique-index migration** setelah backfill/verify.

Command release dulu, lalu backfill/verify, lalu unique-index migration release. Jangan menjalankan semua pending migration dalam satu deploy; unique-index migration adalah **release terpisah** setelah backfill. Guard migration: jika NULL > 0, migration **abort dengan pesan actionable** (jalankan `public_ids:backfill` dulu), **tidak tercatat di tabel `migrations`**, dan tidak membuat unique index di atas NULL.

**Fresh install/seed:** `public_id` dibuat saat `creating`; seed wajib mengisi `public_id`; unique-index migration aman pada tabel kosong.

**Nullable di DB, wajib di aplikasi:** kolom tetap **nullable** (menghindari rebuild tabel destruktif di B-clean). Kewajiban `public_id` ada di application layer: trait/mutator/seeder/command. `PublicIdRequiredTest` memastikan model create tanpa `public_id` mendapatkannya, seeder membuat semua baris dengan `public_id`, dan raw insert tanpa `public_id` bukan jalur yang didukung. Verifikasi `public_ids:verify` atau SQL count = 0 setelah backfill; jika NULL > 0, unique-index migration abort.

### 6.7 Migrasi: 23 create-only, hapus 3 data migration, tanpa squash

| Kelompok | File | Tindakan |
|---|---|---|
| Schema create-only | 23 file `2026_06_28_*` | Pertahankan; audit tipe/index/constraint; jangan squash |
| Normalisasi batch | `2026_10_30_000001_normalize_ingredient_batch_codes.php` | Hapus/arsipkan ke `database/migrations-archive/`; data fix batch code `BAT-` ke seeder/command |
| Rebrand persisted | `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` | Hapus/arsipkan ke `database/migrations-archive/`; nilai persisted MinePOS + file QRIS ke command/seeder |
| Backfill unit | `2026_10_31_000002_backfill_menu_ingredient_units.php` | Hapus/arsipkan ke `database/migrations-archive/`; unit menu-ingredient ke seeder/command |

1. **23 create-only tetap; 3 data migration dihapus/diarsipkan.** Tidak ada squash pada 23 file create-only. Data fix tidak dijadikan migrasi no-op dan tidak dijalankan saat `migrate`.
2. **Data fix pindah ke seeder/command idempoten:** normalisasi batch code, nilai persisted MinePOS (`users`/`app_settings`), dan unit menu-ingredient. Fresh seed harus menghasilkan data yang benar; command dev-only bila diperlukan.
3. Tidak ada `Storage::`, `Cache::`, `Http::`, atau `Artisan::call()` di migrasi (schema create-only); contract test memindai dan gagal. **0 legacy data migration**; additive schema migration boleh menambah kolom nullable/index, dan backfill data dilakukan lewat command, bukan migration.
4. Expand-only satu rilis: non-destructive add/modify (kolom/tabel/index baru, nullable/default, backfill via command) aman; destructive change (`drop`, rename, type change, destructive alter pada tabel besar) butuh gate/rollback plan terpisah, bukan dilarang hanya karena "no destructive alter".
5. `migrate:fresh --seed` hanya local/testing/demo dan merupakan jalur dev setelah 3 data migration dihapus. Produksi `migrate --force`; rollback utama restore backup/PITR, bukan `migrate:rollback`.
6. Contract test: 23 create-only + additive schema migrations (nullable column/index, unique index setelah backfill command) di SQLite memory + file; jumlah tabel/kolom/index sama; FK aktif; tidak ada SQL driver; **0 data-writing migration**; `database/migrations/` tidak memuat 3 legacy data migration.
7. `migrate --pretend` di CI untuk memastikan DDL 23 create-only + additive didukung libSQL.
8. Migrasi additive baru yang direncanakan: `public_id` nullable + non-unique index (P2-04), unique index `public_id` setelah command backfill (P2-11), `rate_limits`, `audit_events`, `idempotency_keys`, `terminal_code`/`device_id` pada `orders`, `schema_version` di `app_settings`. Jumlah akhir migrasi bertambah; 23 create-only tidak berubah; tidak ada data-writing migration.

### 6.8 Seeder

| Seeder | Target | Isi/aturan |
|---|---|---|
| `ProductionSeeder` (baru) | `vps`/`vercel` | Settings, owner/admin; password env/secret; idempotent |
| `SettingSeeder` | semua | Default receipt/QRIS/cafe; `updateOrCreate` |
| `UserSeeder` | local/testing/demo | Password acak per run; jangan `password` |
| `DemoCafeSeeder` | local/testing/demo | Hanya local/testing; tanpa `Schema::disableForeignKeyConstraints()` |
| `AndroidSeeder` (baru) | `android` | Owner auto-login + settings minimal; tanpa data demo |

- `DatabaseSeeder` tetap menolak di luar local/testing; produksi memakai `--class`.
- Password demo dirotasi dan dicetak sekali; jangan commit.
- Idempotensi lewat unique key (email, `app_settings.key`); tanpa truncate di produksi.
- Android tanpa data bisnis awal; snapshot mining diimpor di luar UI, bukan di-seed.

### 6.9 Backup dan restore

| Profil | Metode | Frekuensi | Offsite | RPO/RTO |
|---|---|---|---|---|
| `vps` | `sqlite3 .backup` + `VACUUM INTO`, SHA-256, age/gpg | Harian 02:00 + pra-deploy | S3/B2/rsync terenkripsi, akun terpisah | 24 jam / 30–60 menit |
| `vercel` | Turso PITR + `turso db dump` | Harian + pra-migrasi | Bucket terenkripsi | Sesuai PITR / 30–60 menit |
| `android` | `VACUUM INTO` app storage, enkripsi `age`/`gpg` atau platform-equivalent, share manual | Mingguan + pra-update APK | Salin ke PC (file terenkripsi; key offline) | 7 hari / 15 menit |

1. Jangan menyalin `.sqlite` mentah saat WAL aktif; pakai `.backup`/`VACUUM INTO`. Verifikasi `integrity_check=ok`, ukuran > 0, checksum cocok, restore drill bulanan. Enkripsi sebelum keluar host; jangan di `public/`. **Drill assertion:** restore ke DB temp, bandingkan row count tabel bisnis dengan sumber/manifest, lalu `PRAGMA integrity_check` + `PRAGMA foreign_key_check`; checksum saja tidak cukup.
2. Restore VPS: stop web/worker/scheduler → simpan DB lama → restore ke `/data/database.sqlite` → chown → row count vs sumber/manifest → `PRAGMA integrity_check` + `PRAGMA foreign_key_check` → migrate → start → smoke; catat waktu. Restore Turso ke branch, migrate/smoke, lalu promote; jangan langsung ke produksi `[PERLU VERIFIKASI: DevOps, G6]`.
3. Android: backup sebelum update APK; enkripsi backup sebelum keluar perangkat (age/gpg/platform-equivalent), private key disimpan offline; uji restore di perangkat fisik dengan row count + `integrity_check`. Retensi 7 harian/4 mingguan/12 bulanan; backup tanpa uji restore bukan backup. Backup disimpan di volume/host terpisah dari DB.

### 6.10 Kuota dan batas Turso

Target kuota awal: storage 5 GB, 500 juta reads/bulan, 10 juta writes/bulan, 3 GB sync. Angka wajib diverifikasi dashboard Turso dan plan yang dipakai. `[PERLU VERIFIKASI: DevOps, G6]`

| Sumber write | Estimasi | Mitigasi |
|---|---|---|
| Order + item + payment + stok | 5–10 write/order | Normal; pantau |
| Session/cache DB | Tidak dipakai | cookie/array |
| Queue polling | Pop = update + delete | Daemon `--sleep=3`; hindari worker idle polling agresif |
| Cashier history / prune | Update 60 detik; prune harian | Tutup sesi lewat scheduler/daemon; prune batch kecil di luar jam sibuk |
| Payload mining | 19 MB/run saat ini | Payload v2-only; chart data-only; no image; summary + tables + charts <256 KB |

1. Queue database adalah write amplification terbesar; jangan worker idle polling terus-menerus.
2. Monitor storage/reads/writes/latency/error; alert 70%/85%. Di 85% set `LIMIT_MODE=CONSERVE`, matikan export/mining baru, eskalasi VPS.
3. Kuota habis → `READ_ONLY` (LimitGuard), tanpa retry agresif.
4. Storage 5 GB: retensi 3 run/tipe, export 7 hari, prune harian.
5. 3 GB sync hanya untuk embedded replica; monitor jika dipakai.
6. Jangan simpan cache/session/blob gambar di Turso; chart adalah spec JSON di payload run, bukan file, dan hanya data bisnis + job yang disimpan.

### 6.11 Payload data mining

**Current (evidence, bukan target):** 23,08 MB untuk 6 kunci cache; 98,7% chart base64; kunci mati `prediksi_menu_last_result` 19,43 MB (`docs/datamining/benchmark-result-sizes.md`).

| Bagian | Sekarang (current) | Target v2 |
|---|---|---|
| `datamining_runs.payload` | Array penuh + base64 | `payload_schema_version` (2, current only), `summary`, `tables`, `charts` (spec JSON), `warnings`; summary + tables + charts **<256 KB** |
| Hard row cap | Tidak ada | **<1 MiB per row**; test query `MAX(LENGTH(payload))` |
| Chart | Base64 di payload/cache | Spec JSON di payload (`type`, `labels`, `datasets`, `options`); tanpa `path`, `bytes`, `width`/`height`, `image`, `base64`, PNG, atau SVG |
| Payload v1 lama | Ada di DB dev | Tidak didukung; dev reset `migrate:fresh --seed`; produksi mulai fresh dengan v2 |
| Riwayat | Tanpa cap | 3 run/tipe |
| Baris | Seluruh hasil | 500 baris/table, 100 rules, 365 titik/seri, 20 series/chart; `all_items` 44-subplot **default split per panel/series ≤20 series**, lalu bounded summary/tabel bila masih >256 KB/20 series; on-demand stream hanya bila keduanya gagal |
| Retensi | TTL cache | 90 hari atau 3 run/tipe, mana yang lebih dulu |
| Cache | Payload besar | Data mining tidak di-cache; Vercel array cache tidak persisten |

**Matriks `summary` per run type:** semua enam key kanonis wajib ada; `null` berarti key ada tetapi tidak applicable. `horizon_days` wajib untuk run prediksi dan `null` untuk run lain. Key `null` **tidak boleh dirender sebagai `0`**; widget harus skip key atau menampilkan “tidak berlaku”.

| Run type | total_menu | total_ingredients | best_k | silhouette_score | total_rules | total_transactions | horizon_days |
|---|---|---|---|---|---|---|---|
| association | required | required | null | null | required | required | null |
| clustering-menu | required | null | required | required | null | required | null |
| clustering-bahan-baku | null | required | required | required | null | required | null |
| prediction-menu | required | null | null | null | null | required | required |
| prediction-bahan-baku | null | required | null | null | null | required | required |

1. **Kontrak kanonis v2 (current only):** `datamining_runs.payload` berisi `payload_schema_version` (versi kontrak payload, bukan `app_settings.schema_version`), `summary`, `tables`, `charts` sebagai **chart spec**, dan `warnings`. Nilai `payload_schema_version` adalah **2** dan hanya versi ini yang didukung. `summary` adalah objek skalar kanonis dengan enam key wajib `total_menu`, `total_ingredients`, `best_k`, `silhouette_score`, `total_rules`, `total_transactions`, plus **`horizon_days`** (integer) yang wajib untuk prediction run dan `null` untuk run lain sesuai matriks per-run-type di atas; `tables` adalah objek row-set bounded bernama (`table_rows`, `preprocessing_logs`, dan row-set hasil analisis lain); `charts` berisi spec per chart (`type`, `labels`, `datasets`, `options`). Tidak ada key top-level alternatif, fallback, atau pembacaan bentuk lain. Tidak ada `path`, `bytes`, `width`/`height`, `image`, `base64`, `PNG`, atau `SVG`; chart adalah data yang dirender widget Filament (P4-13), bukan file. Data mining admin = Filament widgets; React chart rendering hanya masuk scope jika ada surface React yang secara eksplisit mengonsumsi chart data, selain itu bukan bagian data mining v1.
2. `options` hanya boleh berisi nilai JSON (number, string, boolean, array, object); tidak pernah fungsi JavaScript, `RawJs`, closure, atau string yang dieksekusi. Callback `RawJs` untuk number formatting/tooltip dan `ChartPalette::idNumberFormat()` tetap dibangun di renderer Filament (React hanya bila ada surface eksplisit) setelah payload di-parse; payload tidak menyimpan JS.
3. Contoh chart spec di payload:

   ```json
   "charts": {
     "forecast_all": {
       "type": "line",
       "labels": ["2026-11-01", "..."],
       "datasets": [{"label": "Forecast", "data": [12, 14]}],
       "options": {"responsive": true}
     }
   }
   ```

4. Batas: summary + tables + charts total **<256 KB**; hard row **<1 MiB**; maksimal 365 titik/seri, 20 series/chart, 500 baris/table, dan 100 rules. `summary` tidak boleh diubah menjadi bentuk chart-spec hanya agar cocok dengan renderer chart; widget summary/stat membaca `summary`/`tables`. `summary.horizon_days` adalah integer yang wajib untuk prediction run dan `null` untuk run lain; widget `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, dan `PredictionsPerDayWidget` membacanya dari `summary`, bukan key top-level.
5. **Default `all_items` 44-subplot = split:** chart `all_items` yang diketahui menghasilkan 44 subplot/series tidak boleh dipaksa menjadi satu chart di atas cap 20 series/chart. **Kebijakan default:** pecah menjadi beberapa chart per panel atau per series yang masing-masing ≤20 series dan total tetap <256 KB. Bila split masih melebihi 256 KB atau 20 series, ganti dengan summary/tabel bounded (mis. top-N ingredient + metrik). On-demand stream ke client tanpa persist hanya bila kedua opsi di atas tidak dapat merepresentasikan data. `DataminingChartSpecTest` wajib memuat fixture `all_items` 44-subplot dan membuktikan split default ≤20 series serta output <256 KB/<1 MiB; render split diuji P4-13. Fixture/response disediakan P4-05, kontrak payload P4-04.
6. Tidak ada file chart, tidak ada chart pruner, dan tidak ada disk `datamining`. `datamining:prune` hanya menghapus run/baris `datamining_runs` (termasuk payload chart spec) sesuai retensi; tidak ada file chart yang perlu dihapus.
7. Jika sebuah chart tidak dapat direpresentasikan sebagai data, chart dihasilkan on demand dan di-stream ke client tanpa dipersist; jangan pernah menyimpan gambar chart.
8. Dataset memakai cursor/`chunkById` dan batas tanggal.
9. Android hanya menerima summary/tables, satu snapshot/tipe, tanpa tombol jalankan dan tanpa gambar chart; snapshot Android tidak menyertakan chart spec; jika data disertakan di masa depan, ukurannya dibatasi dan memakai spec yang sama.
10. Gate G4 mengukur ukuran setelah perubahan; angka “<256 KB” dan “<1 MiB” adalah acceptance, bukan hasil saat ini. Render gate widget dijalankan P4-13; P4-04 hanya kontrak payload + `DataminingSummary`, tanpa klaim render widget.
11. **Payload lama tidak didukung:** baris `datamining_runs` dengan `payload_schema_version` selain 2 (termasuk payload v1 lama) tidak dibaca oleh renderer; tidak ada fallback, purge, atau backfill. Data dev direset dengan `migrate:fresh --seed`; instalasi produksi mulai fresh dengan v2. Jika perubahan schema payload diperlukan di masa depan, naikkan `payload_schema_version` dan sediakan migrasi/regenerasi eksplisit, bukan fallback diam-diam.

### 6.12 Export/import dan legacy

D13/D21: **CLI export/import masuk v1; UI Android dipotong.** `offline:export` dan `offline:import` adalah command CLI yang diuji (P2-08/P2-09), dengan format NDJSON/JSONL + manifest + checksum + `public_id` + dry-run di Appendix C. Import dijalankan di VPS, bukan UI Android; Android hanya backup/export file. Backup DB manual tetap ada. `[PERLU KEPUTUSAN: Product, Q1]` → default Q1: UI Android cut, CLI included, import on VPS.

Tidak ada konversi PostgreSQL/MySQL/TiDB → SQLite. Instalasi baru memakai `migrate --force` + `ProductionSeeder`; data lama diarsipkan sebagai dump/CSV terenkripsi di luar repo dan tidak diimpor otomatis; `migrate:fresh` hanya demo/local/testing.

## 7. Profil deployment: vps, vercel, android

### 7.1 VPS

| Komponen | Minimum | Rekomendasi |
|---|---|---|
| OS | Ubuntu 24.04 LTS | Ubuntu 24.04 LTS |
| CPU | 2 vCPU | 4 vCPU |
| RAM | 4 GB | 8 GB (mining lokal/Prophet) |
| Disk | 40 GB SSD | 80 GB NVMe + backup terpisah |
| Docker | Engine 27+, Compose v2 | Stabil terbaru |
| Web server | NGINX + PHP-FPM 8.5.12 (image `Dockerfile`) | Sama |
| TLS | Caddy/NGINX/Certbot di host | Sama + HSTS |
| Backup | Volume terpisah + offsite | Sama + uji restore bulanan |

**Topologi host:**

```text
Internet :443
  → host TLS reverse proxy (Caddy / NGINX / Certbot)
  → host 127.0.0.1:8080 → container `app`:80 (NGINX + PHP-FPM)
  → volume minepos-data:/data (SQLite `/data/database.sqlite`), /srv/minepos/storage, /srv/minepos/backups
  → service `worker`, `mining-worker`, `scheduler`, `datamining` (opsional)
```

1. Hardening host: `apt update/upgrade`, `unattended-upgrades`, UFW 22/80/443, SSH key-only, `fail2ban`, timezone `Asia/Jakarta`, NTP; port app tidak diekspos publik. TLS host-level (Caddy/NGINX/Certbot), HSTS, security headers, rate limit dasar; host memetakan `127.0.0.1:8080` → container `80`. Tidak ada Caddy di dalam container app. **Pemisahan Caddyfile:** `Caddyfile` di root repo adalah konfigurasi app FrankenPHP untuk Vercel; TLS host VPS memakai `docker/host/Caddyfile` (host-side) atau NGINX/Certbot, bukan file root tersebut.
2. Image: `Dockerfile` existing dipertahankan (NGINX + PHP-FPM + Supervisor). Hapus `pdo_pgsql`, `pgsql`, `pdo_mysql`; pertahankan `pdo_sqlite`, `sqlite3`, `gd`, `bcmath`, `zip`, `intl`, `exif`, `pcntl`, `imagick` bila tersedia.
3. `docker-compose.vps.yml` (baru) berisi `app`, `worker`, `mining-worker`, `scheduler`, `datamining` opsional; volume `minepos-data:/data` (satu-satunya path DB), `minepos-storage`, dan host backup `/srv/minepos/backups`. Service `app` tetap menjalankan NGINX + PHP-FPM lewat Supervisor existing.
4. Env: `APP_PROFILE=vps`, `DB_CONNECTION=sqlite`, `DB_DATABASE=/data/database.sqlite`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `FILESYSTEM_DISK=local`, `APP_URL=https://pos.example.com`, `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES=<proxy>`; lalu `migrate --force` + `ProductionSeeder`. Worker: `default,exports` (`--timeout=1800`), `datamining` (`--timeout=900`, concurrency 1); scheduler `schedule:work` satu proses.
5. Backup harian 02:00 via `scripts/backup-sqlite.sh` (`.backup`/`VACUUM INTO`), enkripsi, upload offsite; monitor `/up`, WAL, disk/RAM, failed jobs, backup age.
6. Deploy: image baru → backup → migrate → `config:cache`, `route:cache`, `view:cache`, `filament:assets` → restart worker/scheduler → smoke. Rollback: image sebelumnya + restore backup/PITR; migrasi expand-only.
7. **Single-instance warning:** jangan tambah replika atau SQLite di NFS/SMB; skala horizontal hanya lewat profil Vercel.
8. **Status:** VPS belum diprovision. Semua langkah di sini adalah runbook, bukan laporan deploy. Gate G5 tetap `UNVERIFIED LIVE` sampai host nyata dan drill dijalankan.

### 7.2 Vercel

`vercel.json` target: service `web` (container `Dockerfile.vercel`) + service `mining` (FastAPI), plus dua Daemon `worker` dan `scheduler`, plus wilayah `sin1`. P0-06 mengonfirmasi nama field `daemons`: `root`, `entrypoint`, `instances`, `command`, `resources`, `livenessProbe`, `terminationGracePeriodSeconds`, `bindings` (Vercel config reference, 2026-12-06). Perilaku runtime, validasi shared `root: "."`/`Dockerfile.vercel`, dan sintaks binding tetap `[PERLU VERIFIKASI: DevOps, G6]`.

| Komponen | Target |
|---|---|
| Runtime web | Container FrankenPHP (`Dockerfile.vercel`), PHP 8.5.12 |
| Database | Turso/libSQL remote; koneksi `libsql` |
| Session | `cookie` terenkripsi |
| Cache | `array` per request |
| Queue | `database` di Turso |
| Rate limit | Tabel `rate_limits` (atomik) + WAF platform |
| Storage | `media`/`private`/`exports` → S3/R2; tanpa disk `datamining` |
| Worker | Daemon `worker`: `queue:work --queue=default,exports,datamining --sleep=3 --tries=1 --timeout=1800` |
| Scheduler | Daemon `scheduler`: `schedule:work`; Cron harian sebagai fallback |
| Region | `sin1` (Singapore) direkomendasikan untuk Indonesia; Turso region terdekat. `[PERLU VERIFIKASI: DevOps, G6]` |
| Plan | **Pro default** dua daemon untuk deployment selalu-on sebulan. Hobby hanya pilot **satu 1 GiB daemon** + Supervisor `queue:work`+`schedule:work`, konservatif ≤9 hari (cap teoretis ~17,5 hari pada 1 GiB); dua 2 GiB daemon hanya ~4,4 hari dan tidak dipakai. Budget 5 Active CPU-hours/bulan juga dipantau |

**Vercel Daemons (public beta):** tersedia di semua plan dalam kuota; production only, tanpa autoscale, fixed instances, ephemeral storage, kuota per plan. **Hobby = 420 GB-hours + 5 Active CPU-hours/bulan dan daemon berhenti saat kuota habis**; Pro adalah default untuk dua daemon selalu-on. Hobby hanya pilot **satu 1 GiB daemon** dengan Supervisor menjalankan `queue:work` + `schedule:work`, konservatif ≤9 hari; dua 2 GiB daemon hanya ~4,4 hari dan tidak dipakai. Daemon berjalan hanya di production (preview dan `vercel dev` tidak menjalankan daemon), jadi P6-05 harus menguji production atau image lokal via Docker. Worker daemon wajib punya binding ke service `mining` (`DATAMINING_URL`); daemon tidak mewarisi binding web. Fallback bila tidak layak: worker eksternal (Fly/Railway/VPS kecil); atau VPS-only untuk mining/export berat. Jangan memakai Vercel Cron per menit di Hobby (hanya sekali/hari); per-minute butuh Pro. `[PERLU VERIFIKASI: DevOps, G6]` untuk validasi shared root, binding, dan perilaku runtime.

Fragmen `vercel.json` target (nama field `root`/`entrypoint`/`instances`/`command`/`terminationGracePeriodSeconds`/`bindings` confirmed; validasi shared `root: "."`/Dockerfile dan bentuk `bindings` `[PERLU VERIFIKASI: DevOps, G6]`):

```json
"daemons": {
  "worker": {
    "root": ".",
    "entrypoint": "Dockerfile.vercel",
    "instances": {"sin1": 1},
    "command": ["php", "artisan", "queue:work", "--queue=default,exports,datamining", "--sleep=3", "--tries=1", "--timeout=1800"],
    "bindings": [
      {"type": "service", "service": "mining", "env": "DATAMINING_URL"}
    ],
    "terminationGracePeriodSeconds": 60
  },
  "scheduler": {
    "root": ".",
    "entrypoint": "Dockerfile.vercel",
    "instances": {"sin1": 1},
    "command": ["php", "artisan", "schedule:work"],
    "terminationGracePeriodSeconds": 30
  }
}
```

Env target lengkap ada di Appendix A (satu-satunya matriks env); nilai kunci Vercel: `APP_PROFILE=vercel`, `DB_CONNECTION=libsql`, `SESSION_DRIVER=cookie`, `CACHE_STORE=array`, `QUEUE_CONNECTION=database`, `RATE_LIMIT_STORE=database`, dan disk `s3` `[PERLU VERIFIKASI: DevOps, G6]`. Region `sin1` adalah konfigurasi project/`vercel.json`, **bukan** env variable. Worker daemon memakai binding ke service `mining` dan harus menerima `DATAMINING_URL`; daemon tidak mewarisi binding web. Bentuk persis `bindings`/env `[PERLU VERIFIKASI: DevOps, G6]`.

1. `Dockerfile.vercel` dibersihkan dari `pdo_pgsql`/`pgsql`/`pdo_mysql`; pasang **candidate B** native libSQL extension jika spike GO (candidate A tidak dipakai); pin versi; healthcheck.
2. `SESSION_DRIVER=database`, `CACHE_STORE=database`, dan `FILESYSTEM_DISK=local` **dihapus/di-override** di target Vercel, termasuk ENV default di `Dockerfile.vercel`. Target runtime: cookie session, array cache, disk default S3/R2. Queue tetap `database`; rate limit memakai `rate_limits`, bukan array cache.
3. Filament/Livewire dengan cookie session wajib diuji: ukuran cookie, CSRF, livewire update, login admin, table pagination.
4. Storage: R2/S3. **Vercel Blob tidak dipakai** karena bukan S3-compatible; memakai Blob butuh adapter/spike terpisah. `[PERLU KEPUTUSAN: DevOps, Q3]`. Dependency `league/flysystem-aws-s3-v3` wajib untuk R2/S3.
5. Deploy: `migrate --force` dari CI/workstation (bukan request Vercel) → `vercel deploy --prod` → config cache saat container start → smoke login/order/struk/piutang/export/mining/upload.
6. Rollback: promote deployment sebelumnya + restore Turso branch/PITR; migrasi expand-only; jangan `migrate:rollback` di produksi.
7. Batas durasi request, body upload, cron/daemon plan, dan WAF diverifikasi sebelum G6. `[PERLU VERIFIKASI: DevOps, G6]`
8. Mining hanya aktif jika Daemons + FastAPI memenuhi durasi/memori; jika tidak, VPS-only atau snapshot read-only. Jangan mengklaim mining Vercel berjalan sebelum G6.

### 7.3 Android

Target: NativePHP for Mobile v4.x (`nativephp/mobile` 4.9.0, pin ≥4.6.1), PHP 8.4.28 bundled, satu tablet **Android 13+ (API 33+)**, arm64, RAM 4 GB, storage 64 GB. Android 10–12 **tidak didukung** oleh support policy NativePHP; jika Product memerlukan Android 10–12, tandai `[PERLU KEPUTUSAN: Product, A9]` dan **blokir Android build** sampai diputuskan. Jangan mengklaim dukungan 10–12.

1. `composer require nativephp/mobile:4.9.0 nativephp/mobile-ui:^0.11` (pin `mobile` ≥4.6.1; exact `mobile-ui` version `[PERLU VERIFIKASI: Android, P7-00]`); `php artisan native:install` dan pilih **ICU-enabled binary** (Filament requires `ext-intl`), register plugin/WebView renderer `nativephp/mobile-ui`; toolchain Android Studio 2024.2.1+, SDK API 33+ (build 35+), JDK 17/Gradle, device arm64. NDK bukan prerequisite resmi; catat versi Gradle/AGP/NDK aktual di P7-02. `[PERLU VERIFIKASI: Android, G7]`
2. Env `APP_PROFILE=android`, `APP_URL` lokal, `SESSION_SECURE_COOKIE=false`, `FILESYSTEM_DISK=local`, `QUEUE_CONNECTION=sync`; tambahkan `http: axiosAdapter()` di `resources/js/app.jsx` dan plugin `nativephpMobile()` di `vite.config` sebelum build; `npm run build -- --mode=android`; build `php artisan native:build android`; sign keystore di secret store; `apksigner verify`; install via adb/MDM. Inertia 3 axiosAdapter wajib agar request WebView melewati embedded runtime. `[PERLU VERIFIKASI: Android, P7-02]`
3. DB di app storage (contoh `/data/user/0/<package>/files/database.sqlite`), bukan `database/` di APK; verifikasi path aktual. `[PERLU VERIFIKASI: Android, G7]` Boot: cek `migrations`/`schema_version`; backup DB → `migrate --force` → tulis versi; gagal = layar error, jangan lanjut.
4. Auto-login owner (§5.8); panel tanpa `->login()`/`passwordReset()`; whitelist §8.4; `EnsurePasswordChanged` bypass.
5. Cut: customer web/API, receipt/WhatsApp, image upload, QRIS proof, export, mining run, printing, user management, QR meja. Bundle NativePHP tidak membawa `gd`/`imagick`/`exif`; image processing harus benar-benar tidak dipanggil di Android (verifikasi P7-06).
6. Tanpa queue/scheduler; pekerjaan waktu saat boot/sebelum transaksi; `wal_checkpoint` saat boot; `integrity_check` setelah crash.
7. Backup `VACUUM INTO` ke app storage, **enkripsi dengan age/gpg atau platform-equivalent sebelum keluar perangkat**, key disimpan di luar perangkat, share ke PC, pra-update APK, uji restore; lock OS/DPC wajib dan diuji (screen lock, FBE, MDM/kiosk, remote wipe). **SQLite tidak terenkripsi**; lihat §12.2/§12.4.
8. Performance gate pada tablet **Android 13+ (API 33+)**/4 GB: cold start ≤8 s; menu 100 item ≤1,5 s; order 5 item ≤1,5 s p95; dashboard ≤3 s; Filament list 100 baris ≤3 s; RSS ≤512 MB; 8 jam shift tanpa ANR; DB 100k order query utama <500 ms. Jika Filament/ICU build gagal atau performance gate gagal, `admin-lite` aktif.
9. Fallback `admin-lite`: jika Filament gagal performance gate, ICU build tidak tersedia, atau ada boot/panel path yang memanggil image processing (`gd`/`imagick`/`exif`), matikan panel; sisakan layar kasir React + setting sederhana tanpa Livewire/Filament. Build/sign/install: versionCode naik, package id tetap, update tidak menghapus data; dokumentasi rollback APK.
10. 16 KB page size: `zipalign -c -P 16`, cek ELF alignment; jangan rilis jika native lib belum align. `[PERLU VERIFIKASI: Android, G7]`

## 8. Feature scope dan master capability matrix

### 8.1 Aturan status

| Status | Arti | Konsekuensi teknis |
|---|---|---|
| **Keep** | Fitur penuh dan route terdaftar | Default |
| **Cut** | Tidak terdaftar, tidak tampil, dan 404 bila dipanggil | Route loader + middleware + UI guard |
| **Read-only** | Hanya baca; tanpa create/update/delete | Policy + resource read-only |
| **Conditional** | Hanya aktif bila gate lulus | Feature flag + gate + smoke |
| **N/A** | Tidak relevan untuk profil | Tidak ada route/UI |

Satu matriks status fitur dipakai di seluruh plan. Appendix B tidak menduplikasi matriks status; detail route/panel ada di §8.3–§8.10.

### 8.2 Master capability matrix

Capability keys exact dan allowlist flag ada di §5.3. `Feature::enabled()` memetakan flag ke capability; `datamining` → `datamining_run`, `receipt_whatsapp` → `receipt`.

| Fitur | vps | vercel | android | Penegakan | Catatan |
|---|---|---|---|---|---|
| Login staff (kasir/admin) | Keep | Keep | Cut | `profile.capability:auth` + route/guard | Android auto-login owner (D8) |
| Order kasir: buat/aktif/riwayat | Keep | Keep | Keep | `auth:web` + policy | Inti |
| Pembayaran tunai | Keep | Keep | Keep | Action + policy | — |
| QRIS manual accept | Keep | Keep | Keep | Action | Tanpa bukti di Android |
| QRIS proof upload | Keep | Keep | Cut | `profile.capability:qris_proof` + `FEATURE_QRIS_PROOF` + disk `private` | `FEATURE_QRIS_PROOF=false` Android |
| Piutang/pembayaran | Keep | Keep | Keep | Action + policy | Ledger lokal |
| Menu/kategori CRUD | Keep | Keep | Keep | Filament/route | Gambar cut di Android |
| Upload gambar menu | Keep | Keep | Cut | `profile.capability:image_upload` + form guard + route | `MenuForm` image hidden |
| Upload logo/hero cafe | Keep | Keep | Cut | `profile.capability:image_upload` + form guard | Text-only settings |
| Stok/bahan/batch/adjustment/movement | Keep | Keep | Keep | Service + policy | Inti + audit lokal |
| Reservasi stok + release expiry | Keep | Keep | Keep | Scheduler/daemon/boot | Tanpa scheduler Android |
| Customer web `/pelanggan/*` | Keep | Keep | Cut | `profile.capability:customer_web` + `FEATURE_CUSTOMER_WEB` | 404 eksplisit |
| Customer API `/api/pesanan*` | Keep | Keep | Cut | `profile.capability:customer_api` + `FEATURE_CUSTOMER_API` | API punya flag sendiri; 404 eksplisit |
| QR meja + identitas pelanggan | Keep | Keep | Cut | `CafeTableResource` cut | Model tetap ada untuk histori |
| Struk digital publik `/struk-pesanan/{token}` | Keep | Keep | Cut | `profile.capability:receipt` + token | `FEATURE_RECEIPT_WHATSAPP` **tidak** mengatur route ini; `receipt_token` tetap dibuat di Android |
| WhatsApp struk | Keep | Keep | Cut | `FEATURE_RECEIPT_WHATSAPP` | Hanya link/share WA; struk digital publik tetap |
| Print/PDF struk | Cut | Cut | Cut | Tidak ada | Struk digital saja (D12) |
| Filament admin | Keep | Keep | Conditional | `profile.capability:filament`/`admin_lite` + whitelist | Fallback `admin-lite` |
| Dashboard 5 widget | Keep | Keep | Keep | Panel | Widget mining tidak dimuat |
| Data mining run | Keep | Conditional | Cut | `profile.capability:datamining_run` + `FEATURE_DATAMINING` + LimitGuard | Vercel hanya jika G6 |
| Mining history/view | Keep | Keep | Read-only | Panel/route | Snapshot Android |
| Mining snapshot | Keep | Keep | Read-only | `datamining_snapshot` (halaman baru) | Read-only summary/tables dari payload v2; tanpa chart spec/gambar chart/run; tidak tergantung `FEATURE_DATAMINING` |
| Export XLSX + download | Keep | Conditional | Cut | `profile.capability:exports` + `FEATURE_EXPORTS` + signed URL | Vercel butuh Daemon |
| Scheduler cleanup/prune | Keep | Keep | Cut | `profile.capability:scheduler` + `schedule:work`/Daemon | Android boot tasks |
| Queue worker | Keep | Keep | Cut | `profile.capability:queue` + Worker/Daemon | Android `sync` |
| Backup DB | Keep | Keep | Keep | Script/CLI/manual | Metode berbeda |
| Offline export/import | Keep (CLI) | Keep (CLI) | Cut UI | CLI `offline:export`/`offline:import` | Q1: CLI in v1; Android UI cut; import on VPS |
| Multi-device sync | Cut | Cut | Cut | — | D15 |
| Manajemen user | Keep | Keep | Cut | `UserResource` | Tanpa login Android |
| Device lock | N/A | N/A | Wajib | OS/MDM | Risiko diterima §12.2 |
| Image processing (gd/imagick) | Keep | Keep | Cut | Extension audit | Android tanpa resize |

### 8.3 Customer features: server-only

Current: `/pelanggan` dibungkus `feature:customer_web`; `routes/api.php` tidak memakainya, jadi mematikan flag tidak menutup `/api/pesanan*`; `/struk-pesanan` saat ini ikut `feature:receipt_whatsapp` (salah; target memakai capability `receipt`).

Target:

1. Pisah `routes/customer-web.php` dan `routes/customer-api.php`; customer-web dimuat bila `ProfileManager::capability('customer_web')` dengan `profile.capability:customer_web` + `feature:customer_web`; customer-api dimuat bila `capability('customer_api')` dengan `profile.capability:customer_api` + `feature:customer_api`. Route `/struk-pesanan/*` di customer-web memakai `profile.capability:receipt` tanpa `feature:receipt_whatsapp`.
2. `BlockAndroidCustomerSurface` global: Android 404 untuk `pelanggan`, `pelanggan/*`, `api/pesanan`, `api/pesanan/*`, `struk-pesanan`, `struk-pesanan/*`; `CafeTableResource`/`customer.entry` tidak didaftarkan.
3. Tes `tests/Feature/Profile/AndroidCustomerSurfaceTest.php`: semua metode 404, route name tidak ada di `route:list`; VPS/Vercel tetap 200/302. `feature:customer_web` tetap kill switch server, bukan pengganti profile gate.

### 8.4 Filament whitelist Android

Panel Android memakai registrasi eksplisit, tanpa `discover*`:

```php
->resources([
    CategoryResource::class,
    MenuResource::class,
    StockResource::class,
    StockAdjustmentResource::class,
    ReceivableResource::class,
    OrderResource::class,          // read-only
    CashierHistoryResource::class, // read-only
])
->pages([
    Dashboard::class,
    CafeProfileSettingsPage::class, // text-only
    AboutSettingsPage::class,
    DataminingSnapshotPage::class,  // baru, read-only
])
->widgets([
    DashboardStatsWidget::class,
    PenjualanChartWidget::class,
    PemakaianBahanBakuWidget::class,
    TopMenuWidget::class,
    TopBahanBakuWidget::class,
])
```

| Jenis | Keep | Cut / read-only |
|---|---|---|
| Resource | `CategoryResource`, `MenuResource` (image hidden), `StockResource`, `StockAdjustmentResource`, `ReceivableResource` (full); `OrderResource`, `CashierHistoryResource` (read-only) | Cut: `CafeTableResource`, `UserResource`, `AsosiatifMenuResource`, `KlasterisasiBahanBakuResource`, `KlasterisasiMenuResource`, `PrediksiBahanBakuResource`, `PrediksiMenuResource` |
| Page | `Dashboard` (5 widget), `CafeProfileSettingsPage` (text-only; logo/hero hidden), `AboutSettingsPage`, `DataminingSnapshotPage` (baru, read-only summary/tables dari payload v2; tanpa chart spec/gambar chart) | Cut: `ExportReports`, `ReceiptSettingsPage` |
| Widget | `DashboardStatsWidget`, `PenjualanChartWidget`, `PemakaianBahanBakuWidget`, `TopMenuWidget`, `TopBahanBakuWidget` | Cut: 22 widget mining (`KategorisasiMenuWidget` + 21 widget Association/Clustering/Datamining/Elbow/FeatureImportance/ForecastVsActual/FrequentItems/Prediction/PredictionsPerDay/Silhouette); `AccountWidget` cut |

Catatan: `MenuForm` `FileUpload('image')` hidden; `CafeProfileSettingsPage` `logo_path`/`hero_path` hidden; `ReceiptSettingsPage` cut tetapi setting `receipt_*` tetap di DB; `OrderResource` hanya list, tanpa edit/delete. Total: 7 resource keep, 7 cut; 3 page keep + 1 snapshot, 2 cut; 5 widget keep, 22 cut + `AccountWidget`. 22 widget mining tetap dimiliki P4-13 (L-FILAMENT) dan dirender dari payload v2: `charts` untuk widget chart serta `summary`/`tables` untuk widget summary/stat; tidak ada file gambar chart.

### 8.5 Data mining: server flow, Android snapshot, payload reduction

Server: `DataminingRunAction` → `DataMiningRunner` cek flag/LimitGuard/QueryGuard → run + job `datamining` → dataset agregat terbatas → FastAPI stateless → `summary`/`tables` + `charts` spec disimpan di `payload` bersama status, lalu dirender widget Filament (P4-13). `payload_schema_version` = **2** (current only); payload v1 lama tidak didukung; dev reset `migrate:fresh --seed`; tidak ada fallback/purge/backfill. `all_items` 44-subplot default dipecah per panel/series ≤20; bila split masih >256 KB/20 series dipakai summary/tabel bounded; on-demand hanya bila keduanya gagal. Gagal → `failed`, tanpa retry tak terbatas. Tidak ada chart yang ditulis ke disk/object storage.

Android: tanpa tombol run/queue/FastAPI; `DataminingSnapshotPage` menampilkan summary/tables terakhir yang tersedia (read-only, tanpa gambar chart, tanpa chart spec di snapshot Android). Jika tidak ada snapshot, page disembunyikan; `schema_version`/`exported_at` dicek. Snapshot disediakan di luar UI v1 (build/CLI/manual). CLI `offline:export`/`offline:import` ada di v1 dan dijalankan di VPS; tidak ada UI export/import Android.

Payload reduction mengikuti §6.11.

### 8.6 Receipt: server digital, Android cut

- VPS/Vercel: `/struk-pesanan/{receipt_token}` publik, UUID v4, tanpa login/expiry, tanpa print/PDF; `ReceiptSettingsPage` + WhatsApp tetap.
- Android: route tidak didaftarkan; settings/WhatsApp/print cut. `receipt_token` tetap dibuat untuk order agar struk tersedia setelah import ke VPS.
- D12: tidak ada printer thermal di semua profil; receipt = halaman digital.

### 8.7 QRIS: manual acceptance, proof server-only

- Semua profil: QRIS manual; `acceptQrisWithoutProof()` menyimpan `qris_note='diterima tanpa bukti'`.
- VPS/Vercel: bukti ke disk privat (local/S3 privat), signed URL 5 menit, maks 3 resubmit, file dihapus saat accept/reject/ganti.
- Android: `FEATURE_QRIS_PROOF=false`; route unggah/proof viewer tidak ada; kasir hanya terima/tolak + catatan. QRIS image dari file default/seed.

### 8.8 Image uploads: server-only

- Menu: `MenuForm.image` → `MenuImageService` (WebP, max 800 px, 5 MB).
- Cafe: `logo_path` 1:1/2 MB, `hero_path` 16:9/2 MB → `CafeProfileService`.
- QRIS: file statis `media` (tidak ada form upload).
- Disk logis `media`, URL lewat `StorageUrl`, path relatif di DB.
- Android: upload hidden; file lama tetap dibaca; image processing tidak dipanggil.
- Vercel: S3/R2; tidak ada file container; batas body dicek/presigned upload. `[PERLU VERIFIKASI: DevOps, G6]`

### 8.9 Export: VPS/Vercel, Android cut v1

- VPS: `ReportExportService` → queue `exports` → `GenerateReportExportJob` → disk `exports` → signed download; cleanup harian.
- Vercel: Daemon `worker`/cron → S3 `exports` → signed URL; tanpa worker, tombol export disabled.
- Android: `ExportReports`, job, `exports:cleanup` cut; tanpa XLSX; backup DB tetap ada. Retensi 7 hari.

### 8.10 Auth dan admin per profil

- VPS/Vercel: login web/admin, reset, recovery code, `must_change_password`, session regenerate, throttle.
- Android: tanpa login/PIN; auto-login owner pada guard web+admin; role admin boleh route kasir; `must_change_password=false`.
- Risiko Android: tablet terbuka = akses penuh ke kasir dan admin; lihat §12.2. Tidak ada audit “siapa”; semua aksi = owner.
- Android satu owner role admin; tanpa `UserResource`, undangan staff, atau reset password.
- VPS/Vercel tetap pisah admin/kasir; `UserResource` dikelola admin.
- Tablet hilang: remote wipe via MDM; data lokal dianggap bocor; dokumentasikan.
- Fallback `admin-lite` (capability `admin_lite`) memakai owner yang sama, tanpa Filament.

## 9. Struktur dan kualitas kode

### 9.1 Aturan layering

Alur wajib untuk use case yang menulis data:

```text
Request → FormRequest (validasi + authorize) → Controller (response saja)
        → Action (satu use case + transaksi) → Service (reusable) → Model
```

| Lapisan | Boleh | Dilarang |
|---|---|---|
| Controller | Panggil FormRequest/Policy, satu Action/Query, map ke Inertia/JSON | `DB::`, `Model::create/update/delete`, aturan status, hitung uang/stok |
| FormRequest | `rules/messages/authorize`, `prepareForValidation` | Query tulis, akses storage, hitung saldo |
| Policy | `view/create/update/delete/void` berdasarkan aktor + state | Query daftar, formatting |
| Action | Satu `handle()`, pemilik transaksi, idempoten, panggil Service, return DTO | Panggil Action lain, `request()` global, response HTTP |
| Service | Kemampuan domain reusable, stateless; transaksi hanya jika multi-tabel | Inertia/Request/Response/session, panggil Action |
| DTO | `final readonly class`, skalar/enum, `fromArray/fromRequest`, `toArray` | Model Eloquent, Request, Collection publik |
| Model | Relasi, cast, scope, invariant kecil, accessor murni | Inertia, `app()`, otorisasi |
| Event/Listener | Efek non-kritis setelah commit, listener queued | Logika inti order/pembayaran yang harus atomik |
| Job | Async, `tries/timeout/backoff`, `ShouldBeUnique`, idempoten | Session/request/response, file tanpa cleanup |
| Filament | Resource memanggil Action/Service; Policy untuk aksi | Duplikasi aturan stok/pembayaran di closure |
| Blade | Root template, error page, auth non-Inertia | Query, hitung, otorisasi |

Aturan: satu Action tidak memanggil Action lain; FormRequest wajib untuk semua write dan `authorize()` tidak boleh `true` tanpa alasan; DTO menggantikan array mentah; constructor injection (bukan `app(X::class)`); tidak ada aturan bisnis di Filament/Blade; query read-only kompleks menjadi `App\Queries\{Area}\...`.

Gap terverifikasi: `StoreOrderRequest` masih 18 `$request->validate()` inline; `CashierOrderController` 212 baris memuat state transition/guard; query history di `CustomerOrderController`; tidak ada `app/Policies`; hanya 1 listener/0 event class; service locator `app(PlaceCustomerOrderAction::class)`; `Cache::remember` di controller.

Target: `OrderStateMachine`, `CustomerOrderHistoryQuery`, `OrderPolicy`/`ReceivablePolicy`, event domain, dan `LayerBoundaryTest` (P9-02/P10-01).

### 9.2 Naming dan organisasi file

Backend: `app/Actions/{Area}/VerbNounAction.php`, `app/DTOs/{Area}/NounData.php`, `app/Http/Requests/{Area}/StoreNounRequest.php`, `app/Policies/{Model}Policy.php`, `app/Services/{Area}/{Capability}Service.php`, `app/Jobs/VerbNounJob.php`, `app/Events/{Area}/NounVerbed.php`, `app/Listeners/VerbNoun.php`, dan `app/Filament/Resources/{Model}Resource/{Pages,Tables,Forms}/`. Satu kelas per file; PSR-4; subfolder Actions/Services dibuat bila area jelas (lima Action existing tidak wajib dipindah di fase 1).

Konvensi: Action `VerbNounAction`, Service `NounService`, DTO `NounData`, Job `VerbNounJob`, Event `NounVerbed`, Policy `NounPolicy`, exception `NounException`. URL route Indonesia, nama route Inggris. Database: tabel plural snake_case, `*_id`, `*_at`, `*_amount` (integer rupiah), `*_quantity` (`decimal(10,3)`), `*_code`; enum string + cast. Tidak ada nama versi/temporal (`_v2`, `legacy`, `_old`) — dijaga `tools/check-legacy-names.sh`.

Frontend (case folder existing dipertahankan): `types/`, `lib/`, `Hooks/`, `Components/Common`, `Components/Shared`, `Components/ui/ds`, `Layouts`, `Pages`, `features/{cashier,customer,receipt}/{components,pages,hooks,lib,store}`. Satu komponen utama per file; barrel hanya re-export publik; komponen `PascalCase.tsx`, hook `useX.ts`, store `xStore.ts`, helper `camelCase.ts`. Tes komponen co-located `*.test.tsx`; tes lib di `lib/__tests__/`; E2E di `tests/playwright/`.

Anggaran (ratchet): controller ≤150 baris, Action/Service ≤300, komponen ≤250, CSS fitur ≤400 baris **per file**. Cashier dipecah menjadi 10 file (kapasitas 4.000 baris untuk 3.758 baris existing); customer 8 file (2.335 baris ≈292/file). Pengecualian existing (`CashierOrderController` 212, `DataminingSummary` 469, `CreateOrder` 577, `cashier.css` 3.758) dipecah bertahap, bukan dibiarkan.

### 9.3 Kebijakan komentar dan docblock

Komentar menjelaskan **mengapa, invariant, dan efek samping**, bukan mengulang kode. Prosa Indonesia; baris `Side effects` tetap Inggris (mengikuti `docs/comment-style.md` sampai diganti `docs/development/comments.md`).

| Wajib dikomentari | Isi |
|---|---|
| Batas transaksi | Tabel yang ditulis, mengapa satu transaksi, efek setelah commit |
| Efek samping | Disk, cache, queue, HTTP, log, notifikasi |
| Uang | Integer rupiah tanpa desimal; negatif/void; pembulatan |
| Stok/kuantitas | `decimal(10,3)`, satuan penyimpanan, konversi resep, `available_servings = null` = tidak dilacak, reservation vs on-hand, FEFO/FIFO |
| Konkurensi | Lock, urutan lock, conditional update, retry, unique constraint, `BEGIN IMMEDIATE` |
| Idempotensi | Cek movement, retry kode, idempotency key |
| Profil | `vps/vercel/android`, fallback, fitur yang dipotong |
| Keamanan | Signed URL, private disk, token, PII yang tidak boleh masuk log |
| Data lama | Fallback baris lama/rusak dan migrasi yang memperbaikinya |

Tidak perlu: kode yang sudah jelas, relasi/getter sederhana, import, config default, komentar bawaan vendor. Jangan menulis `@author/@since/changelog`; `TODO/FIXME` wajib `TODO(#123, expires: 2027-03-31)`. PHPDoc generik wajib (`list<string>`, `array<string, mixed>`, `@template`). TS memakai tipe; JSDoc hanya untuk invariant/unit/efek samping. CSS memakai komentar section, bukan per deklarasi. Tidak ada kode mati yang dikomentari.

Contoh buruk → baik:

```php
// BURUK: mengulang kode.
// Kurangi stok.
$this->inventory->processSaleForOrder($order);

// BAIK: invariant + konsekuensi.
// Stok dipotong tepat sekali per order; cek StockMovement membuat retry
// request tidak memotong batch dua kali. Transaksi memakai BEGIN IMMEDIATE
// karena SQLite tidak punya row lock.
$this->inventory->processSaleForOrder($order);
```

Header wajib untuk Action/Service/Job, modul Python, hook/feature React yang mengambil data, dan migrasi schema serta command/seeder data fix:

```php
/**
 * Use case: membuat pesanan kasir dan langsung memotong stok.
 * Transaction: yes (order, item, validasi stok, pemotongan batch).
 * Side effects: orders, order_items, stock_movements, ingredient_batches.
 * Caller: CashierOrderCreateController.
 */
```

Contoh TS dan CSS:

```ts
/**
 * Polling ringan jumlah pesanan pending.
 * Side effects: GET /kasir/pesanan-menunggu tiap 30 detik; berhenti saat tab
 * hidden. Tidak boleh dipakai di halaman pelanggan (route kasir).
 */
export function usePendingOrderCount(initial: number): number { /* ... */ }
```

```css
/* ── Cart summary ─────────────────────────────────────────────
 * Total memakai --type-price-lg-size; jangan hardcode 20px agar skala
 * tipografi pelanggan tetap satu sumber. */
.cart-summary__total { font-size: var(--type-price-lg-size); }
```

Header bahasa Inggris yang sudah ada tidak perlu diterjemahkan massal; saat file diubah, tulis ulang prosanya ke Indonesia dan pertahankan `Side effects`.

### 9.4 Error handling, transaksi, idempotensi, logging

Exception domain tipis; controller tidak menangkap `Throwable` generik dan tidak menampilkan `$e->getMessage()` infrastruktur.

| Kondisi | Exception | HTTP |
|---|---|---|
| Input invalid | `ValidationException`/FormRequest | 422 |
| Menu nonaktif setelah cache | `MenuUnavailableException` | 409 |
| Stok kurang | `InsufficientStockException` | 409 |
| Transisi status tidak sah | `InvalidOrderStateException` (baru) | 409 |
| Pembayaran melebihi sisa | `PaymentAmountException` (baru) | 422 |
| Rate limit | `ThrottleRequestsException` | 429 |
| Bug/IO/DB | `RuntimeException`/`QueryException` | 500 + kode referensi |

Render callback `bootstrap/app.php` memetakan ke JSON (`api/*`, `expectsJson`) atau Inertia `Errors/Show`. Jangan menambah `try/catch` di controller kecuali mengubah exception domain menjadi response berbeda.

Transaksi: Action pemilik; Service boleh buka transaksi hanya untuk multi-tabel reusable. File I/O di luar transaksi (simpan dulu, hapus lama via `DB::afterCommit`) — pola `UploadQrisProofAction`. Jangan dispatch job/event sebelum commit. Lock deterministik (`ingredient_id` ascending). **SQLite tidak punya row lock:** `lockForUpdate()` bukan jaminan; kebenaran dari `BEGIN IMMEDIATE` + conditional update + unique constraint. `[PERLU VERIFIKASI: DB Engineer, G1]` untuk grammar lock SQLite/libSQL dan tes konkurensi file-backed.

Idempotensi: unique `order_code`/`receipt_token` + retry; cek `StockMovement` sale per order; recovery code `whereNull('used_at')`; pembayaran lock + validasi sisa. Tambah tabel `idempotency_keys` (`key`, `scope`, `request_hash`, `response_code`, `response_body`, `expires_at`) + middleware `EnsureIdempotent` untuk POST order/pembayaran/QRIS; TTL 24 jam, prune harian. Key sama + body beda → 409; sama → response tersimpan.

Logging: channel `auth`, `security`, `order`, `export`, `datamining`; context `event`, `request_id`, `profile`, `actor_id`, `subject_*`, `order_code` (bukan nama/telepon), `duration_ms`. Jangan log password/token/recovery code/cookie/Authorization/QRIS/PII. `APP_DEBUG=false` produksi. Log 30 hari; audit 365 hari di `audit_events`.

### 9.5 PHPStan/Larastan, Pint, composer scripts, baseline

Current: tidak ada `phpstan.neon`/`pint.json`; CI PHPStan hanya berjalan “jika `vendor/bin/phpstan` ada”, jadi gate static analysis tidak efektif. `[PERLU VERIFIKASI: Backend, G1]` versi Larastan untuk Laravel 13/PHP 8.4–8.5.

Target `require-dev`: `larastan/larastan:^3`, `phpstan/phpstan:^2.1`, `phpstan/phpstan-{deprecation-rules,strict-rules,phpunit}:^2`. `phpstan.neon`: level 6 untuk `app/routes/database`, `tmpDir: storage/framework/phpstan`, `treatPhpDocTypesAsCertain: true`, `reportUnmatchedIgnoredErrors: true`, `include phpstan-baseline.neon`.

Ratchet: fase 1 level 6 + baseline otomatis (`--generate-baseline`, bukan edit tangan); fase 2 level 8 setelah Action/DTO/Policy; fase 3 baseline hanya file legacy yang dijadwalkan dihapus. `.phpstan-baseline-count` + `tools/phpstan-budget.sh` memastikan jumlah error tidak naik; setiap PR yang menyentuh file baseline wajib menurunkannya. Inline ignore wajib alasan + issue. Tes dianalisis level 5, bukan disembunyikan di baseline.

Pint: `pint.json` preset `laravel`; `declare(strict_types=1)` hanya untuk file baru di `DTOs`/`Actions`, tidak retrofit massal. `vendor/bin/pint --test` wajib CI. Jangan format vendor/storage/build/datamining.

Composer scripts: `lint` (`pint --test`), `lint:fix`, `analyse` (`phpstan analyse --memory-limit=1G --no-progress`), `test:unit`, `test:feature`, `test:sqlite` (`--configuration=phpunit.sqlite.xml`; jangan memakai `phpunit.xml` yang masih default PostgreSQL sampai P1-12 menggantinya), dan `quality` yang menjalankan semuanya.

Acceptance: `composer analyse` level 6 exit 0 tanpa baseline baru; `composer lint` 0; `composer quality` hijau; jumlah baseline dicatat di PR dan tidak naik.

### 9.6 Documentation-as-code dan ADR

ADR wajib untuk perubahan kontrak: `docs/adr/NNNN-judul.md`, format MADR (Context, Decision, Consequences, Alternatives, Status), status `proposed/accepted/superseded/rejected`. ADR accepted tidak diedit; buat ADR baru dengan `Supersedes`. Dokumen arsitektur menjelaskan kondisi sekarang; rencana tetap di `docs/plan/`.

Dokumentasi adalah bagian definition of done: PR yang mengubah route/env/perintah/skema/perilaku wajib update dokumen di PR yang sama. `docs/README.md` menjadi indeks owner/status/`last_verified`. Guard `tools/check-docs.sh` menolak klaim `PostgreSQL`, `MySQL`, `Bootstrap`, `IndexedDB`, `TiDB` di dokumen aktif kecuali `docs/archive/` atau blok “historis”. Link check via `markdownlint-cli2` + `lychee`/script internal.

## 10. Migrasi TypeScript

### 10.1 Toolchain

| Blocker sekarang | Target |
|---|---|
| Glob hanya `./Pages/**/*.jsx` | Dual `{jsx,tsx}` selama transisi → `tsx` saja |
| Vite input `app.jsx`, blade `@vite(app.jsx)` | `app.tsx` + input + blade |
| Alias `@` hanya di Vite | `tsconfig.paths` + Vite identik |
| Tanpa `.d.ts` | `ziggy.d.ts`, `vite-env.d.ts`, `inertia.d.ts` |
| 67 `route()` di 21 file, global `window.route` | Ziggy type generation + import eksplisit |
| `usePage().props` untyped | `usePage<SharedProps>()` |
| Tanpa strict; ESLint hanya js/jsx; Prettier js/jsx | TS strict + type-aware ESLint + Prettier ts/tsx |
| Playwright `.ts` di luar ESLint | `tests/**/*.ts` masuk config |
| `node:test` 2 file hardcode `.js`, tidak di CI | Vitest + RTL |
| `components.json` `tsx:false` | `tsx:true` sementara, lalu hapus |
| Tanpa typecheck CI/backend types | `npm run typecheck`, `types:generate --check` |

`package.json` scripts: `typecheck: tsc --noEmit`; `lint: eslint resources/js tests --max-warnings=0`; `test:unit: vitest run`; `test:unit:watch: vitest`; `stylelint: stylelint "resources/css/**/*.css"`; `docs:check: markdownlint-cli2 "docs/**/*.md" && bash tools/check-docs.sh`; `format/format:check` mencakup `{ts,tsx,css,json}`; `quality: typecheck && lint && test:unit && build`.

DevDeps: `typescript`, `@types/node/react/react-dom`, `typescript-eslint`, `vitest`, `@vitest/coverage-v8`, `jsdom`, `@testing-library/{react,jest-dom,user-event}`, `stylelint`, `stylelint-config-standard`, `markdownlint-cli2`. Versi final `[PERLU VERIFIKASI: Frontend, G8]` saat implementasi; jangan salin versi tanpa `npm view`.

`tsconfig.json` inti: `target ES2022`, `lib ES2022/DOM/DOM.Iterable`, `module ESNext`, `moduleResolution Bundler`, `jsx react-jsx`, `strict true`, `noUncheckedIndexedAccess`, `noImplicitOverride`, `noFallthroughCasesInSwitch`, `forceConsistentCasingInFileNames`, `isolatedModules`, `verbatimModuleSyntax`, `resolveJsonModule`, `skipLibCheck`, `noEmit`, `types:["vite/client"]`, `baseUrl:"."`, `paths:{"@/*":["resources/js/*"]}`. `tsconfig.node.json` memisahkan `vite.config.ts`/`playwright.config.ts` (Node, bukan DOM). `allowJs:true` + `checkJs:false` selama transisi; `allowJs:false` di akhir.

ESLint: `typescript-eslint` recommended-type-checked, `parserOptions.projectService:true`; `no-explicit-any`, `no-unsafe-assignment/member-access/argument/return`, `no-floating-promises`, `no-misused-promises`, `consistent-type-imports`, `ban-ts-comment` dengan deskripsi. File JS lama tetap dilint sampai dihapus. Vite/Inertia:

```ts
const pages = import.meta.glob<{ default: PageComponent }>('./Pages/**/*.{jsx,tsx}');
const load = pages[`./Pages/${name}.tsx`] ?? pages[`./Pages/${name}.jsx`];
```

`config/inertia.php` sudah memuat ekstensi `ts/tsx`, jadi `assertInertia` tidak berubah. CI: `npm run typecheck && npm run lint && npm run test:unit && npm run build`.

### 10.2 Kontrak tipe

| File | Isi | Sumber |
|---|---|---|
| `types/shared.ts` | `SharedProps`, `AuthUser`, `Flash`, `CafeProfile`, `AboutContent`, `Limits` | `HandleInertiaRequests::share()` |
| `types/models.ts` | `Order`, `OrderItem`, `Menu`, `Category`, `Receivable`, `Payment` | DTO/response |
| `types/pages/*.ts` | Props per halaman | `Inertia::render` |
| `types/api.ts` | `ApiError`, `OrderStoreResponse`, `PaymentResponse` | Controller JSON |
| `types/generated.ts` | Enum/DTO dari PHP | `php artisan types:generate` |
| `types/ziggy.d.ts` | Route names/params | Ziggy generation |
| `types/inertia.d.ts` | Augmentasi `PageProps` | `[PERLU VERIFIKASI: Frontend, G8]` path Inertia 3 |
| `types/vite-env.d.ts` | `ImportMetaEnv` | Vite |

```ts
export interface SharedProps {
  auth: { user: AuthUser | null };
  flash: Flash;
  cafe: CafeProfile;
  about: AboutContent;
  limits: { customer_max_item_quantity: number };
  pendingOrderCount: number;
}
```

Aturan: tidak ada `any`; boundary (`response.data`, `JSON.parse`, `localStorage`) bertipe `unknown` lalu di-parse type guard/`zod`; uang integer rupiah dan didokumentasikan; tanggal string ISO dari `toISOString()`; nullable eksplisit (`available_servings: number | null`); `usePage<SharedProps>()`. `route()` bertipe dari Ziggy; `[PERLU VERIFIKASI: Frontend, G8]` flag `--types` Ziggy 2.6/3.x; fallback generator `GenerateZiggyTypes.php` dari `route:list`.

DTO generator: `config/typescript.php` memetakan DTO/enum; command refleksi properti publik → `generated.ts` header “GENERATED — DO NOT EDIT”; CI `php artisan types:generate --check`. Kontrak diuji dua sisi: `assertInertia` memeriksa component/key props, Vitest memeriksa parse. Jangan hanya andalkan types.

### 10.3 Gelombang migrasi (split task)

105 file **tidak** diletakkan dalam satu rename task. Gelombang di bawah menjadi dasar task P8-01…P8-09.

| Wave | Scope | Path/glob utama | Perkiraan file | Gate/acceptance |
|---|---|---|---:|---|
| 0 | Toolchain + types | `package.json`, `tsconfig*.json`, `vite.config.ts`, `eslint.config.js`, `resources/js/types/**` | 0 konversi | `npm run typecheck` 0; build tetap jalan |
| 1 | Shared lib/theme/hooks | `resources/js/lib/**`, `resources/js/Hooks/**`, `resources/js/theme.*`, `resources/js/helpers.*`, `resources/js/bootstrap.*` | ±8 | tsc scope + unit lib |
| 2 | DS primitives/common/layouts | `resources/js/Components/ui/ds/**`, `Components/Common/**`, `Components/Shared/**`, `resources/js/Layouts/**` | ±39 | RTL primitif; 0 `any` |
| 3 | Cashier features/pages/layout | `resources/js/features/cashier/**`, `resources/js/Pages/Cashier/**` | ±28 | Playwright smoke kasir |
| 4 | Customer features/pages/layout | `resources/js/features/customer/**`, `resources/js/Pages/Customer/**` | ±29 | E2E identitas/menu/cart/payment |
| 5 | Auth/receipt/errors/shims/app entry | `resources/js/Pages/Auth/**`, `Pages/Errors/**`, `resources/js/features/receipt/**`, 18 shim `resources/js/Pages/**/*.jsx`, `resources/js/app.*`, `resources/js/bootstrap.*` | ±22 | E2E login/receipt/error; shim tetap 18 sampai akhir |
| 6 | Strict cutover + verifikasi | `tsconfig.json`, entry/Pages (P8-06); sisa per lane P8-02..P8-05/P8-15 | 0 baru | `allowJs:false`; 0 `.js/.jsx`; `tsc` 0; P8-07 read-only verifies |
| 7 | Vitest | `vitest.config.ts`, `tests/js/**`, co-located `*.test.tsx` | — | `npm run test:unit` hijau |
| 8 | Playwright/CI | `playwright.config.ts`, `tests/playwright/**`, `.github/workflows/ci.yml` | — | smoke + visual hijau |

Per gelombang: `git mv` + perbaiki tipe, `tsc` scope, tambah tes sebelum hapus file lama, dan jangan refactor perilaku di PR rename. Perkiraan file adalah titik awal; hitung ulang di awal gelombang. 18 shim dua baris **dipertahankan sampai gelombang 5 selesai** dan baru di-rename `.tsx` di akhir.

### 10.4 Strategi rename, dual glob, shim, cutover atomik

- `git mv` dalam commit yang sama dengan perubahan tipe, bukan commit rename terpisah; satu direktori per PR (~10–12 file).
- Nama komponen Inertia tidak berubah (`Cashier/CreateOrder`); route/URL tetap, sehingga tidak ada 404.
- Dual extension selama transisi: glob `{jsx,tsx}`, resolver coba `.tsx` lalu `.jsx`. Setelah file terakhir, hapus fallback dan glob menjadi `.tsx` dalam satu commit.
- Cutover atomik: rename `app.jsx`→`app.tsx` + `bootstrap.ts`; `vite.config.ts` input `app.tsx`; `app.blade.php` `@vite(app.tsx)`; glob/resolver; build; deploy aset + PHP bersama. Smoke `/kasir/login`, `/pelanggan?meja=`, `/admin/login`, `/struk-pesanan/<token>`.
- Deploy build dulu, lalu PHP yang menunjuk manifest baru (VPS release symlink; Vercel satu unit). Jangan deploy blade baru sebelum aset ada.
- 18 shim dua baris di `resources/js/Pages/**/*.jsx` dipertahankan sampai akhir; rename ke `.tsx` setelah halaman target selesai. `components.json` `tsx:true` saat transisi, hapus setelah shadcn hilang. `config/inertia.php` sudah mendukung `ts/tsx`.

### 10.5 Typing komponen

```tsx
type ButtonOwnProps = {
  variant?: 'primary' | 'secondary' | 'danger';
  size?: 'sm' | 'md' | 'lg';
};
type ButtonProps<C extends ElementType = 'button'> = ButtonOwnProps & { as?: C }
  & Omit<ComponentPropsWithoutRef<C>, keyof ButtonOwnProps | 'as'>;

function ButtonInner<C extends ElementType = 'button'>(
  { as, variant = 'primary', size = 'md', ...rest }: ButtonProps<C>,
  ref: React.Ref<ElementRef<C>>,
) {
  const Cmp = (as ?? 'button') as ElementType;
  return <Cmp ref={ref} data-variant={variant} data-size={size} {...rest} />;
}

export const Button = forwardRef(ButtonInner) as <C extends ElementType = 'button'>(
  p: ButtonProps<C> & { ref?: React.Ref<ElementRef<C>> },
) => ReactElement;
```

Aturan: `as` pakai `ElementType`, props diturunkan `ComponentPropsWithoutRef<C>` + `Omit`; `forwardRef` atau ref-as-prop React 19, jangan campur; primitif memperluas `HTMLAttributes`/`InputHTMLAttributes`; varian union literal `as const`; `children: ReactNode`; cast generics diberi komentar. `useForm<T>()` memberi `errors: Partial<Record<keyof T,string>>`. Zustand: `create<CartState>()((set,get)=>...)`, persist `StateStorage` typed, selector sempit. Event handler pakai `React.ChangeEvent<HTMLInputElement>`, `React.FormEvent<HTMLFormElement>`; `catch (error: unknown)` lalu `instanceof Error`; `noUncheckedIndexedAccess` membuat `items[0]` `T | undefined`.

### 10.6 Tes frontend

Vitest: `environment:'jsdom'`, `setupFiles:['./tests/js/setup.ts']`, include `resources/js/**/*.test.{ts,tsx}` + `tests/js/**`, coverage `v8`, alias `@`. Tes minimum: currency/pagination/helpers; cartStore hydration/add/clear/table mismatch; cartRules stok/diskon; DS primitives (render/variant/keyboard/aria); LoginPage/PasswordField; Pagination; route wrapper.

Playwright: 6 spec existing (`smoke`, `customer-menu-ux`, `customer-typography`, `password-toggle`, `receivables`, `qa-evidence`) + `typescript-cutover.spec.ts`. PR Chromium 1 worker/retry 1; nightly Firefox/WebKit. `PLAYWRIGHT_WEB_SERVER=1` + SQLite file seed; jangan pakai data produksi.

Acceptance: typecheck 0; lint 0 error/warning; unit lulus (coverage lib/store ≥90%, DS ≥80%, total ≥60% naik bertahap); build sukses; 0 `.js/.jsx`; 0 `any`; Playwright smoke hijau.

### 10.7 Risiko dan rollback TypeScript

| Risiko | Mitigasi | Rollback |
|---|---|---|
| Rename merusak import/404 | Satu direktori/PR, tsc + E2E, dual glob | Revert PR; file lama masih ada |
| Tipe `@base-ui/react`/`qrcode.react` kurang | Wrapper lokal, `unknown` di boundary | Wrapper longgar sementara |
| Inertia 3 `PageProps` berubah | Tes `assertInertia`, pin versi | `usePage<SharedProps>()` eksplisit |
| Ziggy types tidak tersedia | Generator internal dari `route:list` | Union route manual + tes |
| Vitest/React 19 ESM | jsdom, satu React, CI Node 24 | Jalankan CI, bukan Node lokal |
| Cutover sebelum aset siap | Deploy build lalu PHP; smoke | Redeploy build sebelumnya |
| `strict` memunculkan ratusan error | `allowJs`, scope per direktori | Pertahankan JS per direktori |

Tidak ada perubahan database; rollback tidak butuh restore data.

## 11. Strategi CSS

### 11.1 Native CSS + token; Filament tetap Tailwind

D11: kasir/pelanggan memakai native CSS + token; Filament tetap Tailwind. Login/shadcn ikut migrasi ke `.ds-*` (§11.4), sehingga Tailwind hanya Filament. `tokens.css` source of truth; `theme.js` (149 baris, 6 import) dihapus.

Import target:

- `app.tsx` → `css/index.css` (tokens/base/primitives/typography/layout).
- `CashierLayout.tsx` → `features/cashier/cashier.css`.
- Customer shell → `features/customer/customer.css`.
- Auth/receipt masing-masing.
- `resources/css/filament/admin/theme.css` terpisah.

Gunakan `@layer tokens, base, primitives, layout, components, utilities;` agar urutan tidak bergantung import. Tidak ada CSS-in-JS/inline style struktural.

### 11.2 Token rules

Token: palette (`--color-*`), surface, text, border, action, status, space, radius/shadow, type, z/motion.

1. Tidak ada raw hex di luar `tokens*.css` dan `resources/css/filament/**`.
2. Komponen memakai token semantik (`--surface-raised`, `--text-muted`), bukan palette langsung.
3. Tidak ada `rgb()/hsl()/oklch()` di komponen; hanya di token.
4. Tidak ada magic number space/radius/shadow.
5. Tidak ada inline style; exception hanya CSS variable dinamis (lebar sidebar, progress) lewat `cssVars()` + komentar. Target 0 dari 61 inline style.
6. Kontras teks ≥4.5:1 (besar ≥3:1), focus visible.
7. Tanpa dark mode v1; jika ada, `[data-theme="dark"]` menimpa token.

Stylelint: `stylelint-config-standard` + `color-no-hex`, `declaration-no-important`, `selector-max-id:0`, `selector-class-pattern`, `custom-property-pattern`. Override `color-no-hex` hanya `tokens*.css`; override hex/important hanya `filament/**` (financial table). ESLint `react/forbid-dom-props` `style` dengan exception beralasan. Untuk JS (QR, progress), baca `getComputedStyle(...).getPropertyValue('--token')`; jangan hardcode hex. Meta `theme-color` di blade satu-satunya literal, diberi komentar. `[PERLU VERIFIKASI: Frontend, G8]` dukungan `color-mix()/oklch()` di Android WebView target; sediakan fallback di token.

### 11.3 Pecah CSS cashier/customer

Target: `resources/js/features/cashier/{shell,pos,orders,receivables,profile,about,responsive,components,forms,tables}.css` (**10 file ≤400 baris**, kapasitas 4.000 untuk 3.758 baris) dan `resources/js/features/customer/{shell,menu,cart,history,identity,payment,receipt,responsive}.css` (**8 file ≤400 baris**, 2.335 baris ≈292/file). File agregator hanya `@import`. `cashier.css` 3.758 baris dan `customer.css` 2.335 baris dipecah; jangan mengubah selector sekaligus tanpa screenshot.

BEM: `.pos`, `.order-card__total`, `.receivable-card`; state via `data-state="open"`, `data-tone="danger"`, `data-size="sm"`, `data-active`. Tidak ada selector ID, tidak ada `!important` di luar `financial-table.css`, nesting maksimal 2 level, `@media` di `responsive.css` per area. Komentar section + alasan token.

### 11.4 Migrasi Tailwind/inline ke native

| Area | Sekarang | Target |
|---|---|---|
| Cashier | Native CSS, 86 hex, palet `--c-*` lokal | 0 hex; `--c-*` alias token; file dipecah |
| Customer | Native CSS, 3 hex | 0 hex; token semantik |
| Login | `LoginPage.jsx` + shadcn `Card/Input/Button` + Tailwind | `LoginPage.tsx` pakai `ds/Card`, `ds/Input`, `ds/Button`, `PasswordField` |
| shadcn | 5 file `Components/ui/*.jsx`, `lib/utils.js`, `clsx`, `tailwind-merge`, `cva` | Hapus; `@base-ui/react` tetap untuk Drawer |
| `app.css` | Tailwind 4 + token shadcn + legacy vars (81 baris) | Hapus; base pindah `system/base.css` |
| `theme.js` | 149 baris, 6 import | Hapus; token + `cssVar()` |
| Inline style | 61 di 8 file | 0 struktural; ≤2 CSS variable dinamis |

Catatan: cashier/customer **sudah** native CSS; pekerjaan utama menghapus hex/duplikasi, memecah file, dan migrasi login/shadcn. `components.json` dihapus setelah shadcn hilang. `@tailwindcss/vite` tetap hanya untuk theme Filament; jangan hapus sebelum build Filament diverifikasi.

### 11.5 Filament theme dan asset URL

- `resources/css/filament/admin/theme.css` tetap Tailwind + `@source` `app/Filament/**` dan `resources/views/filament/**`; boleh hex seperlunya.
- `financial-table.css` didaftarkan `FilamentAsset::register()` di `AppServiceProvider`; path publik dari `php artisan filament:assets`; jangan hardcode `/css/app/...`.
- **Asset URL lewat disk:** `Storage::disk('media')->url($path)`/`StorageUrl::public()`, bukan `asset('storage/'.$path)`. Saat ini `MenuImageService::getImageUrl()`, `Menu::image`, `ChooseQrisAction`, dan `CustomerPaymentController` masih memakai `asset('storage/...')`/`url('storage/...')`; di Vercel S3/R2 URL salah. Ganti dan set `ASSET_URL`/disk URL per profil; model `Menu` di P4-09, controller customer di P4-10.
- `public/storage` symlink hanya VPS/Android; Vercel tidak memakai filesystem persisten. Jalankan `php artisan filament:upgrade` + `filament:assets --force` saat deploy; jangan edit `public/`/`vendor/`.

### 11.6 Acceptance dan visual regression

Stylelint 0; `color-no-hex` 0 di luar token/Filament; 6 hex di `primitives.css` pindah ke token; `rg 'style={{' resources/js` ≤2 dengan komentar; `theme.js`/`app.css`/shadcn terhapus; cashier 10 file dan customer 8 file, masing-masing ≤400 baris. Screenshot Playwright `/kasir/login`, `/kasir/dashboard`, `/kasir/pesanan-baru`, `/pelanggan?meja=`, `/pelanggan/menu`, `/pelanggan/keranjang`, `/admin/login`, `/struk-pesanan/<token>` pada 360/768/1024/1440 px; `maxDiffPixelRatio:0.01`; baseline di `tests/playwright/__screenshots__/`. Tidak ada overflow >1 px, console error, atau axe critical/serious. Budget CSS non-Filament ≤120 KB gzip total, ≤60 KB per route, diukur dari manifest `vite build`.

## 12. Keamanan dan risiko offline

### 12.1 Threat model per profil

Aset: pesanan/pembayaran/piutang/stok, kredensial staff, PII (nama/telepon), bukti QRIS, backup, token struk, panel admin, `APP_KEY`, token Turso, kredensial object storage.

| Profil | Ancaman utama | Dampak | Kontrol existing | Gap |
|---|---|---|---|---|
| Tablet | Pencurian, layar terbuka, ADB/root/backup | Baca/ubah data lokal, impersonasi kasir, akses admin | Device lock (D8), session, CSRF | Tanpa login app; SQLite plaintext; tanpa remote wipe bawaan |
| VPS | Credential stuffing, enumerasi, session hijack, IDOR, upload, panel publik | Ambil alih akun, baca PII, ubah pembayaran | Rate limit login, role middleware, CSRF, signed QRIS, private disk, security headers | Rate limit bolong, tanpa audit DB, recovery tanpa expiry, 2FA belum ada |
| Vercel | Token Turso bocor, env salah, filesystem ephemeral, cold start, log | Akses DB penuh, data hilang, downtime | Env terenkripsi, HTTPS, session cookie | Rotasi token belum terjadwal; upload lokal mungkin; worker beta |

Kontrol yang dipertahankan: `SecurityHeaders`, CSRF global, `EnsureCustomerOrderOwnership` (IDOR), `customer.origin`, `throttle:60,1` API, signed URL QRIS 5 menit, disk privat, `role`, `UserLockGuard`, `LocalConsoleGuard`.

### 12.2 Android no-login risk acceptance (D8)

D8: Android v1 **tanpa login/PIN aplikasi**, hanya lock OS/DPC (device lock/kiosk). Panel Filament Android memakai auto-login owner + whitelist resource, tanpa layar login (§5.8). Ini **risiko yang diterima sadar, bukan kontrol keamanan**. Android tidak boleh disebut “secure” dalam dokumentasi.

**Terekspos bila tablet terbuka:**

- Siapa pun dapat membuat/membatalkan/memproses pesanan sebagai kasir default; `cashier_id` tidak membuktikan identitas.
- Riwayat, piutang, nama/telepon pelanggan, dan ringkasan penjualan terlihat.
- Panel admin yang auto-login sebagai owner dapat dipakai (7 resource, termasuk stok dan piutang).
- File SQLite dapat disalin lewat ADB/root/backup jika device lock ditembus. SQLite tidak terenkripsi (tanpa SQLCipher).

| Mitigasi | Implementasi | Verifikasi |
|---|---|---|
| OS/device lock | PIN/biometric kuat, timeout ≤5 menit | Uji lock/unlock |
| Kiosk/DPC | Lock task mode/DPC, hanya MinePOS; kembali ke lock OS setelah idle | Uji home/back/recents + idle |
| USB/debug | USB debugging off, `allowBackup=false`, no root | `adb`/backup gagal |
| Enkripsi perangkat | Android FBE aktif | `ro.crypto.state=encrypted` |
| `APP_KEY` Android | Lokal/non-secret, dapat diekstrak dari APK; preferensi generate per-install di app storage/Keystore; jika tidak feasible, accepted risk bersama D8 | Rotasi/regenerate; review sign-off |
| Backup | Manual, terenkripsi (age/gpg/platform-equivalent), key di luar perangkat | Restore drill |
| Fisik | Tidak ditinggal tanpa pengawasan; privacy screen | Checklist shift |
| Admin | Whitelist + auto-login owner; OS/DPC kiosk lock; audit device owner | Uji akses |
| Lost device | MDM remote wipe; data dianggap bocor | Runbook lost-device |

**Residual risk:** siapa pun yang memegang tablet **dalam keadaan unlocked** punya akses admin/kasir penuh. Logout bukan security boundary karena auto-login owner; “auto-lock app” bukan mitigasi karena auto-login langsung membukanya kembali. Kontrol yang diuji adalah lock OS dan kiosk/DPC, bukan lock internal aplikasi.

**Future auth path:** v1.1 PIN perangkat (bcrypt, lockout 5x); v1.2 pilih kasir + PIN per user (audit `cashier_histories` benar); v2 biometric/WebAuthn lokal. Jangan mengklaim WebAuthn ada sekarang.

**Sign-off wajib** sebelum rilis Android (produk/operator/teknis, tanggal, cakupan “menerima risiko no-login”, kedaluwarsa +6 bulan). Gate G-SEC-01/G7. `[PERLU KEPUTUSAN: Security, Q10]` metode kiosk/DPC (MDM vs lock task manual).

### 12.3 Perbaikan auth server

Current: `AuthController::login()` hanya hit saat password salah; akun nonaktif/role salah memberi pesan spesifik tanpa hit (enumerasi). Recovery code tanpa `expires_at`; kode admin tidak bisa dipakai. Sesi `config/session.php` 30 vs `.env.example` 120. Audit hanya file log. `admin:recover` local/testing saja. `UserTable` menampilkan temporary password/kode di persistent notification.

Target:

1. **Rate limit seragam**: hit setiap kegagalan (password/akun/role/email), key `lower(email)|ip`, pesan generik, dummy hash agar waktu respons tidak bocor; 5/60 detik, lockout 15 menit setelah 10 gagal, `Retry-After`. Vercel memakai `rate_limits` (bukan array cache) + WAF.
2. **Audit table** append-only `audit_events` (`id`, `occurred_at`, `event`, `actor_id`, `subject_type/id`, `ip`, `user_agent`, `request_id`, `context`). **Schema dimiliki P2-04 (L-SCHEMA) satu kali**; P9-02 hanya mengonsumsinya. Jika perlu migrasi khusus auth, itu diajukan ke L-SCHEMA dan tidak diedit langsung oleh L-AUTH. Event: login success/fail/block, logout, reset, recovery generated/redeemed, admin reset/role/status, order cancel, payment record/void, export download, receipt viewed. `AuthAuditLogger` tulis DB + log; DB gagal → fallback log + alert.
3. **Recovery expiry**: `expires_at` 180 hari + `last_used_at`; regenerate hapus lama; kode admin di `/admin/pemulihan` (guest:admin, throttle 5/60, hanya admin aktif), set `must_change_password`, invalidasi sesi lain. `admin:recover` tetap untuk VPS dengan `ALLOW_ADMIN_RECOVER=production`.
4. **Session**: database VPS/Android; cookie terenkripsi Vercel (§5.7). `SESSION_LIFETIME=30` untuk admin/VPS/Vercel, Android 720 menit; absolute admin 12 jam; invalidasi sesi DB pada reset/role/status/deaktivasi/logout; cookie Vercel diputus via regenerate + `remember_token`; `APP_KEY` rotation saat insiden; `AuthenticateSession` admin.
5. **Filament throttle/2FA**: login/reset 5/60 (`[PERLU VERIFIKASI: Security, G8]` API Filament 5); 2FA TOTP bukan v1, buat ADR sebelum panel publik.
6. **Notifikasi, demo, session**: notifikasi sensitif modal sekali-tampil + tombol salin, bukan notification persisten/email/log; `Hash::make('password')` hanya `DatabaseSeeder` local/testing dan profil demo memakai `DEMO_PASSWORD`; reset password, role change, deactivation, dan logout wajib menghapus sesi lain.

### 12.4 Enkripsi dan batasnya

SQLite default tidak terenkripsi: file `database.sqlite` (tablet, backup, volume VPS, artefak) dapat dibaca siapa pun yang punya akses file. Android FBE melindungi saat perangkat terkunci, tetapi **tidak** saat terbuka/root; jangan samakan FBE dengan enkripsi aplikasi. Plan v1 **tidak** mengklaim SQLite terenkripsi.

SQLCipher spike (opsional, bukan gate rilis): PHP `pdo_sqlite` membuka SQLCipher di Android/VPS, 23 create-only migration jalan, WAL/backup tetap, overhead <15%; `[PERLU VERIFIKASI: Security, G7]` ekstensi SQLCipher PHP 8.4/NativePHP. Jika gagal, terima risiko dengan FBE + backup terenkripsi + field encryption untuk PII tertentu.

Backup: `age`/`gpg`, key offline, SHA-256, restore drill, file 600/direktori 700; jangan simpan key di mesin yang sama. Key: `APP_KEY` adalah server secret untuk VPS/Vercel + `APP_PREVIOUS_KEYS`; **`APP_KEY` Android bersifat lokal/non-secret dan dapat diekstrak dari APK** — jangan memperlakukannya sebagai server secret. Preferensi: generate per-install dan simpan di app storage/Keystore; jika tidak feasible, catat sebagai accepted risk bersama D8. Token Turso scoped, S3/R2 per environment, SQLCipher key di Android Keystore/env bila dipakai.

### 12.5 Secret Turso/Vercel dan least privilege

Env Vercel: `APP_KEY`, `DB_CONNECTION=libsql`, `TURSO_DATABASE_URL`, `TURSO_AUTH_TOKEN` (nama final mengikuti driver, `[PERLU VERIFIKASI: DB Engineer, G1]`), `AWS_*`/R2, `MAIL_*`, `DATAMINING_API_KEY`.

1. Gunakan Vercel Environment Variables terenkripsi; jangan commit `.env`.
2. Jangan beri prefix `VITE_` pada secret (semua `VITE_*` publik).
3. Token Turso scope satu database; pisahkan token CI/produksi; rotasi 90 hari dan saat staff keluar.
4. Rotasi: token baru → set env → deploy → verifikasi → revoke lama.
5. Insiden: revoke token dulu, rotate `APP_KEY` (semua sesi invalid), lalu token lain.
6. Aktifkan Deployment Protection/SSO preview + audit log.
7. Secret yang pernah ter-commit dianggap bocor dan harus dirotasi.
8. `gitleaks` di CI dan pre-commit; secret scan sebelum setiap gate.

### 12.6 PII, retensi, dan masking

Tabel retensi tunggal ada di §3.3. Poin PII:

- Nama/telepon pelanggan ikut order; mask di tampilan publik dan struk yang dibagikan.
- `[PERLU KEPUTUSAN: Product, Q11]` PII jangka panjang: simpan selamanya atau mask setelah 12–24 bulan sambil mempertahankan total/item. Rekomendasi: mask setelah 12 bulan + `ops:mask-pii --dry-run`.
- `ops:prune` (dry-run + harian) hanya menghapus tabel operasional, tidak pernah cascade ke tabel bisnis; `receipt_token` yang beredar tetap valid.
- Audit `audit_events` 365 hari; log file 30 hari; jangan log PII.
- Backup dan export yang memuat PII wajib terenkripsi dan memiliki retensi terpisah.

### 12.7 Tes keamanan dan review gate

Tes wajib: login enumeration (akun tidak ada/nonaktif/role/password salah → status/pesan sama, counter naik); rate limit 429 + `Retry-After`; IDOR pelanggan A vs order B (web + API 403); QRIS signed URL expiry, path privat, MIME/size, resubmit max 3; recovery sekali pakai/kedaluwarsa/admin; session invalid setelah reset/role/deactivate; CSRF 419 tanpa exemption; headers pada 200/404/500; upload traversal/SVG/double extension; mass assignment; receipt token valid/salah + PII mask; Gitleaks/audit/Semgrep/ZAP.

Review gate: PR auth/pembayaran/PII/upload/admin butuh reviewer kedua + checklist keamanan. P0/P1 blokir release; P2 punya issue + tanggal. Sebelum VPS/Vercel publik: threat model update, ZAP baseline, keputusan 2FA/admin recovery, risk acceptance ditandatangani. Tidak ada `APP_DEBUG=true`, kredensial default, atau `.env` di artefak.

## 13. Testing dan quality gates

### 13.1 Test pyramid dan ownership

| Layer | Tool | Scope | Target | Owner | Blocking |
|---|---|---|---|---|---|
| Unit PHP | PHPUnit `tests/Unit` | Logika murni, enum, konversi, guard | ≥14 file + DTO/rule baru | Backend | PR |
| Feature PHP | PHPUnit `tests/Feature` | HTTP, DB, otorisasi, transaksi, profil | ≥80 file/526 method terdaftar + baru; baseline PASS/FAIL dicatat P0-02 dengan `phpunit.sqlite.xml` | Backend | PR |
| Contract DB | PHPUnit SQLite + Turso | Migrasi, transaksi, portabilitas | 1 suite file + 1 suite Turso | Backend | PR/nightly |
| Frontend unit | Vitest + RTL | Lib, store, DS, form | ≥60 tes | Frontend | PR |
| E2E | Playwright | Smoke, alur kritis, visual | 6 spec + cutover | Frontend/QA | PR Chromium |
| Performance | k6/Playwright | Latensi, payload, cold start | 4 gate | Owner rilis | Nightly/release |
| Security | audit/Semgrep/ZAP | CVE, secret, SAST, header | Existing + baru | Security | PR/release |
| Architecture/quality | PHPUnit `tests/Quality` + CI | Layer boundaries, coverage, runtime, flaky/legacy audit | Phase 11 P11-01..P11-07 | QA + Tech Lead | G9 |

Feature test tidak mock DB; unit tidak buka koneksi; E2E tidak pakai data produksi; bug regression mendapat tes sebelum fix.

### 13.2 Matriks DB

Tidak ada PostgreSQL/MySQL di CI, config, atau dokumen aktif. `phpunit.xml` sekarang memaksa pgsql; ganti.

| Suite | File | DB | Tujuan | Frekuensi |
|---|---|---|---|---|
| File SQLite (default) | `phpunit.xml` | `database/testing.sqlite`, WAL, `busy_timeout=5000`, `transaction_mode=IMMEDIATE` | Feature; WAL/lock/migrasi nyata | PR |
| Memory SQLite | `phpunit.memory.xml` | `:memory:` | Unit + subset Feature cepat | PR |
| Turso contract | `phpunit.turso.xml` | Database Turso sementara | 23 create-only migration + additive, transaksi, JSON, latensi | Nightly/manual |

Aturan:

1. Semua migrasi schema (23 create-only + additive) jalan di file SQLite + Turso; perbedaan driver hanya di `DbDialect`.
2. Jangan pakai `enum()` native, `ALTER COLUMN`, `JSONB`, `ILIKE`, sequence, `RETURNING` non-portabel.
3. `foreign_key_constraints=true`; uji `PRAGMA foreign_keys`.
4. `RefreshDatabase` file SQLite; parallel test memakai file per proses (`testing-{token}.sqlite`) dan dibersihkan.
5. Turso: `migrate:fresh` (23 create-only + additive), `PRAGMA integrity_check`, transaksi order+stok, query laporan. Tanpa kredensial Turso, job nightly **BLOCKED** dan tidak boleh diklaim PASS. `[PERLU VERIFIKASI: QA, G8]` driver final dan dukungan `--parallel`.
6. Tes konkurensi: dua proses tulis bersamaan; tidak ada `database is locked` yang lolos tanpa retry/409; stok tidak negatif.
7. `phpunit.sqlite.xml` existing di-rename menjadi `phpunit.memory.xml`; jangan mempertahankan dua sumber konfigurasi memory.

### 13.3 Profile tests

Target `APP_PROFILE` via `App\Profiles\ProfileManager` dan `config/profiles.php` (D1/D2/D5/D6). Middleware: `profile.capability`, `BlockAndroidCustomerSurface`, `AndroidOwnerLogin`.

| Test | Skenario | Bukti |
|---|---|---|
| `ProfileMatrixTest` | Setiap route/fitur sesuai §8.2; 13 capability key boolean; cut → 404/302; aktif → 200 | JUnit |
| `ProfileTest` | `APP_PROFILE` missing/invalid di production throw; empty local/testing default `vps`; invalid di local/testing throw; immutable | JUnit |
| `ProfileConfigTest` | 13 key ada dan boolean di 3 profil; key hilang/unknown/non-boolean gagal boot/`profile:check`; `filament`/`admin_lite` mutually exclusive | JUnit |
| `FeatureTest` | Allowlist tepat enam flag; unknown false; mapping `datamining`→`datamining_run`, `receipt_whatsapp`→`receipt`; Android cut false; `datamining_snapshot` tetap saat `FEATURE_DATAMINING=false` | JUnit |
| `ReceiptWhatsAppGateTest` | `FEATURE_RECEIPT_WHATSAPP=false` → link/share WA 404, `/struk-pesanan` server tetap 200; Android 404 karena capability `receipt` false | JUnit + route test |
| `AndroidRouteCutTest` | `/pelanggan*`, `/api/pesanan*`, `/struk-pesanan*` 404 semua metode | JUnit |
| `AndroidCustomerSurfaceTest` | Route name tidak ada di `route:list`; UI tanpa tautan | JUnit + screenshot |
| `FilamentRegistryTest` | Android 7 resource, 4 page, 5 widget; cut tidak termuat | JUnit + `filament:cache-components` |
| `AndroidAutoLoginTest` | Owner ada di guard web + admin; route login tidak ada; API tetap guest/404 | JUnit |
| `VercelStatelessTest` | Cookie session, array cache per request, queue database, `rate_limits`, tidak ada tulis `local`; audit `device.auto_login` | JUnit + fake disk |
| `ProfileCheckCommandTest` | Env salah (vercel tanpa Turso, android dengan `customer_web`/`customer_api`, key capability hilang/unknown) exit 1 | CLI |

`php artisan profile:check` menolak kombinasi env salah (vercel tanpa Turso, android dengan `customer_web`/`customer_api`, vps tanpa SQLite path).

**Gate mining/chart (G4):** `DataminingChartSpecTest` memastikan payload v2 hanya berisi chart spec (tanpa `path`/`bytes`/`width`/`height`/`image`/`base64`/PNG/SVG), `options` JSON-safe tanpa fungsi JavaScript, dan fixture `all_items` 44-subplot memakai **default split per panel/series ≤20 series**; bila split masih >256 KB/20 series, fixture harus memakai bounded summary/tabel; on-demand stream hanya bila keduanya gagal. Render gate dijalankan **P4-13**: `DataminingWidgetRenderTest` mencakup 22 widget mining; widget chart mengonsumsi `charts` (type/labels/datasets/options), widget tabel non-summary mengonsumsi `tables`, sedangkan widget summary/stat/preprocessing mengonsumsi `summary`/`tables` dan tidak dipaksa ke bentuk chart-spec. `DataminingChartWidgetRenderTest` menguji chart widgets termasuk split default `all_items`; `DataminingSummaryWidgetRenderTest` menguji `DataminingRunStatsWidget`, `DataminingPreprocessingLogsWidget`, `ClusteringSummaryWidget`, `ClusteringBahanBakuSummaryWidget`, `DataminingBusinessSummaryWidget`, dan `DataminingBusinessNarrativeWidget`; `DataminingSummaryWidgetRenderTest` juga memuat fixture per run type dan memastikan `DataminingRunStatsWidget` tidak merender key `null` sebagai `0` (skip/“tidak berlaku”); `DataminingTableWidgetRenderTest` menguji tujuh widget non-chart table/stat; `DataminingPredictionHorizonTest` menguji `summary.horizon_days` pada tiga widget prediksi. Payload v1 lama tidak didukung; render gate hanya memakai payload v2. `DataminingSummaryTest` (P4-04) menguji `app/Support/DataminingSummary.php` yang hanya membaca `summary`/`tables` kanonis dan memuat satu fixture per run type (association, clustering-menu, clustering-bahan-baku, prediction-menu, prediction-bahan-baku); `DataminingSummaryWidgetContractTest` memakai fixture per run type yang sama untuk kontrak widget summary/stat. Callback `RawJs` number formatting/tooltip tetap di widget renderer. Tidak ada klaim renderer React untuk data mining v1: admin mining adalah Filament; React hanya masuk scope jika ada surface React eksplisit yang mengonsumsi chart data. Test menolak setiap penulisan file chart PNG/SVG ke disk/object storage. `DataminingPayloadSizeTest` menegakkan summary + tables + chart data **<256 KB** dan `MAX(LENGTH(payload))` **<1 MiB**. Tidak ada disk `datamining`; `datamining:prune` hanya menghapus run/baris.

### 13.4 CI jobs dan required checks

| Job | Trigger | Isi | Wajib |
|---|---|---|---|
| `php-8.4-sqlite` | PR/push | Pint, PHPStan, PHPUnit file SQLite + memory subset di PHP 8.4 | Ya |
| `php-8.5-sqlite` | PR/push | Pint, PHPStan, PHPUnit file SQLite di PHP 8.5 | Ya |
| `profile-matrix` | PR | Tes vps/vercel/android | Ya |
| `static` | PR | Pint, PHPStan, architecture test, docs guard | Ya |
| `node` | PR | typecheck, lint, unit, stylelint, build | Ya |
| `e2e` | PR/nightly | Playwright Chromium smoke (PR); Firefox/WebKit nightly | Ya |
| `security` | PR/nightly | composer/npm/pip audit, Gitleaks, Semgrep | Ya |
| `turso` | Nightly/manual | Migrasi + contract test | Nightly |
| `perf` | Nightly | k6 + Lighthouse + cold start | Nightly |
| `docs` | PR | markdownlint, link check, stale-claim guard | Ya |
| `android-build` | Manual | Build APK/perangkat | Gate Android |

Hapus `php-pgsql`/`php-database-matrix`; `static` selalu jalankan PHPStan (bukan “jika ada”); `node` menjalankan typecheck/unit/stylelint. Job `python` tetap untuk data mining tetapi bukan required check perubahan umum. Required branch protection: `static`, `php-8.4-sqlite`, `php-8.5-sqlite`, `node`, `e2e`, `security`, `docs`.

### 13.5 Evidence policy

Lokasi `.omo/evidence/<YYYY-MM-DD>/<gate>/` (gitignored). `summary.md` memuat commit SHA, environment (PHP/Node/OS), perintah persis, exit code, PASS/FAIL, artefak, catatan flaky. Artefak: JUnit, output Composer/npm, Playwright HTML/trace/screenshot, k6 JSON, Semgrep SARIF, checksum backup, dan `git diff --stat`. Tidak ada klaim “sudah diuji” tanpa artefak; screenshot wajib untuk perubahan visual, diff untuk skema, checksum untuk backup. Redaksi PII/secret; simpan minimal 90 hari; release evidence ikut rilis.

Untuk Turso/Android/VPS live, evidence harus menyebut host/perangkat dan tanggal. Jika tidak ada akses, status `BLOCKED`/`UNVERIFIED`, bukan PASS.

## 14. Dokumentasi

### 14.1 ADR

Format `docs/adr/NNNN-judul.md` (MADR: Context, Decision, Consequences, Alternatives, Status; status proposed/accepted/superseded/rejected; nomor tidak dipakai ulang; accepted tidak diedit).

ADR wajib:

| ADR | Topik | Terkait |
|---|---|---|
| 0001–0002 | Satu codebase tiga profil; SQLite/Turso tanpa pgsql/mysql | D1, D3, D5–D8 |
| 0003–0005 | Migrasi tidak di-squash; TypeScript strict; native CSS + token, Tailwind Filament | D10, D11 |
| 0006–0008 | Android no-login; customer server-only; admin whitelist + admin-lite | D5, D6, D8 |
| 0009–0012 | Retensi; satu tablet tanpa sync; CLI export/import v1 dengan UI Android cut; Android no-print | D9, D12, D13, D15 |
| 0013–0014 | Audit + auth hardening; PII masking | §12.3, §12.6, Q11 |
| 0015–0016 | Turso driver pilihan; Vercel Daemons + plan | G1, G6 |

### 14.2 Dokumentasi arsitektur

`docs/architecture.md` diperbarui menjadi peta target (layer, profil, database, frontend, security, testing). Tambah `docs/architecture/{profiles,backend,frontend,database,security,testing}.md` dengan diagram Mermaid opsional dan link ADR. Dokumen berstatus `draft` sampai diverifikasi; jangan mendokumentasikan rencana sebagai “sudah ada”.

### 14.3 Runbook deployment

| Runbook | Isi wajib | Menggantikan |
|---|---|---|
| `docs/deployment/vps.md` | NGINX + PHP-FPM, SQLite `/data/database.sqlite` (volume `minepos-data:/data`), host TLS (Caddy/NGINX/Certbot via `docker/host/Caddyfile`), Compose, worker, scheduler, backup, upgrade, firewall, `/up` | `lan-vps.md`, `lite-sqlite.md` |
| `docs/deployment/vercel.md` | Turso, env, object storage R2/S3 (bukan Blob), cookie/array, Daemons + cron, cold start, deploy/rollback, Pro default/Hobby pilot, limitasi beta | `tidb-vercel.md` |
| `docs/deployment/android.md` | NativePHP 4.9.0/PHP 8.4.28 build, Android 13+, ICU binary, `mobile-ui` WebView, Inertia 3 `axiosAdapter`, SQLite path, no-login, OS/DPC kiosk lock, `APP_KEY` lokal/non-secret, admin whitelist, backup terenkripsi, no-print, perf gate, 16 KB; tanpa gd/imagick/exif | `nativephp-cut-features.md` |

Setiap runbook memuat prasyarat, env table (nama/contoh/rahasia), install, migrasi/seed, health, backup, upgrade, rollback, smoke, known limits. Jangan mencampur profil dalam satu dokumen.

### 14.4 Operations

- `docs/operations/backup-restore.md`: RPO/RTO per profil (VPS SQLite 24 jam/30–60 menit; Vercel Turso mengikuti PITR; Android manual mingguan), `VACUUM INTO`, checksum, restore drill dengan row count + `integrity_check` + `foreign_key_check`, enkripsi.
- `docs/operations/recovery.md`: admin lupa password, kode pemulihan, tablet hilang, DB korup, migrasi gagal, token Turso kedaluwarsa, queue macet.
- `docs/operations/upgrade.md`: backup → maintenance → dependency → migrate → build → smoke → rollback; versi PHP/Node/Laravel/Filament.
- `docs/operations/troubleshooting.md`: `database is locked`, 419, 500, aset 404, Filament asset, Turso timeout, Android storage penuh, QRIS gagal.
- `docs/operations/retention.md`: tabel §3.3 + perintah prune.

### 14.5 Development

| Dokumen | Isi |
|---|---|
| `docs/development/database.md` | SQLite/Turso, `DbDialect`, migrasi, seed, larangan pgsql/mysql |
| `docs/development/typescript.md` | Toolchain, tipe, status, tambah halaman |
| `docs/development/css.md` | Token, BEM, data attribute, Stylelint, exception Filament |
| `docs/development/testing.md` | Mengganti `docs/testing.md`; DB matrix, Vitest, Playwright, evidence |
| `docs/development/comments.md` | Mengganti `docs/comment-style.md`; contoh PHP/TS/CSS |
| `docs/development/code-structure.md` | Layer, naming, DTO, Policy, ukuran file |
| `docs/development/filament.md` | Whitelist Android, theme, asset, upgrade |
| `docs/development/frontend.md` | Feature folder, DS, routing, state |

Setiap dokumen punya owner + `last_verified`; perintahnya harus bisa dijalankan.

### 14.6 Migrasi Android → VPS

`docs/migration/android-to-vps.md`. V1 tanpa sync (D15): opsi aman salin file SQLite Android ke VPS hanya jika versi aplikasi/skema sama; verifikasi `PRAGMA integrity_check`, checksum, lalu `migrate --force` dan smoke. Jika skema berbeda, jangan paksa; **CLI `offline:export`/`offline:import` tersedia di v1 dan import dijalankan di VPS**, sedangkan UI Android cut (Q1). Format: NDJSON/JSONL berversi, checksum, dry-run, idempotent import, mapping ID, laporan baris gagal. Checklist cutover: hentikan tulis tablet → backup terenkripsi → copy/restore atau CLI import di VPS → verifikasi jumlah order/item/pembayaran → uji login/order/stok → rollback dengan backup. `[PERLU KEPUTUSAN: Product, Q1]` default: CLI export/import in v1, UI Android cut, import on VPS.

### 14.7 Security documents

`docs/security/threat-model.md` (§12.1), `risk-acceptance-android.md` (§12.2 + tanda tangan), `auth-hardening.md` (§12.3), `secrets.md` (§12.5), `retention.md` (§12.6/§3.3), `incident-response.md` (kontak, revoke token, rotate `APP_KEY`, restore, komunikasi). Ditinjau tiap 6 bulan atau saat insiden/perubahan arsitektur.

### 14.8 Documentation rewrite map

| Dokumen existing | Klaim/isi sekarang | Aksi | Target |
|---|---|---|---|
| `README.md` | Bootstrap 5.3, PostgreSQL 18, Zustand + IndexedDB, Inertia v2 | Tulis ulang: Laravel 13/PHP 8.5 + 8.4 Android, Filament 5, Inertia 3, React 19, Node 24, SQLite/Turso, 3 profil | `README.md` |
| `CLAUDE.md` | Bootstrap 5, PostgreSQL, IndexedDB, fase lama | Tulis ulang aturan proyek + link docs | `CLAUDE.md` |
| `docs/deployment/README.md` | 4 profil lama | Ganti 3 profil + status live jujur | `docs/deployment/README.md` |
| `docs/deployment/tidb-vercel.md` | TiDB/Vercel; tanpa worker; klaim Vercel Blob S3-compatible (salah) | Hapus/ganti; koreksi Blob bukan S3-compatible | `docs/deployment/vercel.md` |
| `docs/deployment/lan-vps.md` + `lite-sqlite.md` | PostgreSQL 18 + Compose; FrankenPHP; SQLite satu server | Hapus/gabung | `docs/deployment/vps.md` |
| `docs/deployment/database-backup-restore.md` + `docs/backup-restore.md` | Container hardcoded; backup SQLite | Hapus/gabung | `docs/operations/backup-restore.md` |
| `docs/testing.md` | PostgreSQL matrix | Ganti | `docs/development/testing.md` |
| `docs/database-portability.md` | Tiga database | Ganti | `docs/development/database.md` |
| `docs/migrations-baseline.md` | Baseline 23 create-only; 3 data migration lama | Tulis ulang: 23 create-only baseline + data-fix command/seeder; 3 data migration diarsipkan | `docs/migrations-baseline.md` |
| `docs/nativephp-cut-features.md` | Login lokal, admin cut, Chaquopy | Ganti; spike jadi lampiran | `docs/deployment/android.md` |
| `docs/comment-style.md` | Contoh JS lama | Ganti | `docs/development/comments.md` |
| `docs/design-system.md` + `docs/design-system-cashier.md` | Dua dokumen, drift | Gabung/update | `docs/development/css.md` |
| `docs/overhaul-status.md` | Status historis | Pindah | `docs/archive/` |
| `docs/security-hardening.md` | Hardening lama | Pecah | `docs/security/*` |
| `docs/limit-runbook.md` | Limit/queue | Update per profil | `docs/operations/troubleshooting.md` |
| `docs/deployment/datamining-api-security.md` | API mining lama | Update stateless handoff | `docs/security/*` |
| `docs/architecture.md` | Arsitektur lama | Tulis ulang target | `docs/architecture.md` |
| `docs/README.md` | Tidak ada indeks lengkap | Jadikan indeks owner/status/`last_verified` | `docs/README.md` |

Dokumen topik lain (`about.md`, `cafe-profile.md`, `customer-security.md`, `datamining-optimization.md`, `dependency-upgrades.md`, `discount.md`, `export.md`, `password-reset-recovery.md`, `qris.md`, `receipt.md`, `receivables.md`) tidak dihapus; P9-01 memeriksa link/klaim dan menandai yang historis.

`docs/archive/` untuk historis; guard §9.6 menolak klaim lama di dokumen aktif. Target: 0 penyebutan runtime PostgreSQL/MySQL/TiDB/MariaDB/SQL Server di dokumen aktif. Baseline draft menyebut sekitar 140 penyebutan; hitung ulang dengan `rg` di P9-01 dan catat angka aktual di evidence. `[PERLU VERIFIKASI: Tech Writer, G8]`

### 14.9 Validasi docs

- `markdownlint-cli2 "docs/**/*.md"` 0 error.
- Link check internal/eksternal; path yang dirujuk harus ada.
- `tools/check-docs.sh`: tolak driver DB lama, profil lama, klaim live tanpa bukti, dan `TODO` tanpa issue.
- Setiap runbook punya smoke command yang bisa dijalankan.
- README/CLAUDE menyebut perintah yang sama dengan CI (`composer quality`, `npm run quality`, `php artisan test`).

## 15. Rencana implementasi

### 15.1 Model eksekusi

- **Satu integration branch:** `modernization/integration` dari `2e353030`; satu-satunya tujuan merge task branch.
- **Satu task = satu branch `task/<ID>-<slug>` = satu worktree `../minepos-wt/<lane>`.**
- **Satu owner per file/area:** lock map §15.6 eksklusif; file bersama hanya diubah owner slot pada jendela merge yang disepakati.
- **Rolling completion:** task selesai langsung diverifikasi dan di-merge; tidak ada barrier “tunggu semua task fase selesai”. Maksimum 6–8 worker; build image/migration/asset publish adalah resource eksklusif.
- **Tidak ada workaround, monkey patch, atau dead code.** Kontrak belum beku = task ditahan.
- **Plan-only:** semua perintah di sini adalah bahan eksekusi, bukan instruksi yang dijalankan sekarang.

Alur kerja satu task:

```bash
git fetch origin && git switch modernization/integration && git pull --ff-only
git worktree add ../minepos-wt/<lane> -b task/<ID>-<slug> modernization/integration
# kerja, commit kecil; lalu rebase, test, push
git rebase modernization/integration && php artisan test --filter=<TestClass>
git push -u origin task/<ID>-<slug>
```

Definition of done satu task:

1. Diff hanya menyentuh glob milik task; acceptance terpenuhi; bukti perintah disimpan di `.omo/evidence/<ID>/`.
2. Test relevan lulus; `vendor/bin/pint --test` lulus untuk file PHP berubah.
3. Tidak menambah dependency tanpa persetujuan integrator; perubahan lockfile melalui slot §15.7.
4. Reviewer menyetujui diff dan tidak ada risiko silang.
5. Merge ke integration, branch dihapus, worktree dibersihkan.

### 15.2 Lanes dan ownership role

| Lane | Fokus | Owner role | File utama (exclusive) |
|---|---|---|---|
| `L-INTEGRATION` | Baseline, kontrak, merge queue, release | Tech Lead / Integrator | `composer.json`, `composer.lock` (shared slot; satu perubahan per PR) |
| `L-QA` | Test matrix, CI, evidence, E2E | QA Engineer | `.github/workflows/ci.yml`, `phpunit*.xml`, `playwright.config.ts`, `tests/playwright/**`, `tests/Quality/**`, `k6/**`, `tools/**` (kecuali `tools/check-migrations.sh`) |
| `L-DB` | Driver, dialek, transaksi, kode, backup DB | DB Engineer | `config/database.php`, `config/cache.php`, `config/queue.php`, `config/app.php`, `app/Support/DbDialect.php`, `app/Support/Quantity.php`, `app/Support/CodeGenerator.php`, `app/Console/Commands/DbDoctor.php`, `app/Console/Commands/OpsPrune.php`, `app/Support/DbHealth.php`, `tests/Feature/Concurrency/**`, `tests/Feature/Database/**` |
| `L-SCHEMA` | Migrasi, seeder, public_id, export/import, model | DB Engineer + Backend | `database/migrations/**`, `database/migrations-archive/**`, `database/seeders/**`, `database/factories/**`, `app/Console/Commands/OfflineExport.php`, `app/Console/Commands/OfflineImport.php`, `app/Console/Commands/RebrandPersistedData.php`, `app/Console/Commands/NormalizeBatchCodes.php`, `app/Console/Commands/BackfillMenuUnits.php`, `app/Console/Commands/BackfillPublicIds.php`, `app/Console/Commands/VerifyPublicIds.php`, `app/Support/Manifest.php`, `app/Support/PublicId.php`, `app/Models/**` (Phase 2 onward, P2-11/P4-09), `tests/Feature/Migrations/**`, `tests/Feature/Offline/**`, `tests/Feature/Models/**`, `tools/check-migrations.sh` |
| `L-PROFILE` | Profil, capability, route gate, terminal | Backend Engineer | `config/profiles.php`, `config/features.php`, `app/Profiles/**`, `app/Enums/Capability.php`, `app/Http/Middleware/EnsureProfileCapability.php`, `BlockAndroidCustomerSurface.php`, `routes/web.php`, `routes/api.php`, `routes/customer-web.php`, `routes/customer-api.php`, `routes/profiles/**`, `routes/console.php` (derived, P3-12), `bootstrap/app.php` (sole owner), `tests/Feature/Profile/**` |
| `L-FILAMENT` | Registry, whitelist, panel, widget chart renderer | Filament Engineer | `app/Filament/**` (semua, termasuk widget mining), `app/Providers/Filament/**`, `resources/css/filament/**`, `tests/Feature/Admin/**` |
| `L-STORAGE` | Disk logis, URL, upload, export, QRIS prune | Backend Engineer | `config/filesystems.php`, `app/Support/Storage*`, `app/Services/MenuImageService.php`, `app/Services/CafeProfileService.php`, `app/Actions/UploadQrisProofAction.php`, `app/Console/Commands/PruneQrisProofs.php`, `app/Services/ReportExportService.php`, `app/Jobs/GenerateReportExportJob.php`, `app/Http/Controllers/Admin/ExportDownloadController.php`, `app/Actions/ChooseQrisAction.php`, `tests/Feature/Storage/**`; `app/Models/Menu.php` didelegasikan ke L-SCHEMA (P4-09) |
| `L-MINING` | Payload, job, Python handoff | Backend + Python Engineer | `datamining/**`, `app/Services/DataMiningRunner.php`, `app/Services/DataMiningFingerprint.php`, `app/Jobs/RunDataMiningJob.php`, `app/Support/Datamining*`, `config/datamining.php`, `tests/Feature/Datamining/**`; model `app/Models/DataminingRun.php` didelegasikan ke L-SCHEMA (P2-11) |
| `L-VPS` | Image VPS, compose, TLS host, backup | DevOps | `Dockerfile`, `docker-compose*.yml`, `docker/**` kecuali `docker/host/**` (host TLS), `scripts/backup-*`, `scripts/restore-*`, `scripts/deploy-vps.sh`, `scripts/rollback-vps.sh`, `app/Console/Commands/BackupVerify.php`, `tests/Feature/Vps/**` |
| `L-VERCEL` | Image Vercel, Turso, Daemons, storage | DevOps + DB | `Dockerfile.vercel`, `vercel.json`, `.env.vercel.example`, `Caddyfile` (app config Vercel), `tests/Feature/Vercel/**` |
| `L-ANDROID` | NativePHP, APK, device gate | Android Engineer | `nativephp/**`, `config/nativephp.php`, `app/Providers/NativeAppServiceProvider.php`, `app/Support/Android*`, `tests/Feature/Android/**` |
| `L-FE-TOOL` | TS toolchain, entry, shims, CI FE | Frontend Engineer | `package.json`, `package-lock.json`, `tsconfig*.json`, `vite.config.*`, `eslint.config.js`, `.prettierrc*`, `components.json`, `resources/js/app.*`, `resources/js/bootstrap.*`, `resources/js/types/**`, `resources/js/Pages/**` (semua shim Inertia), `resources/views/app.blade.php`, `tests/js/**`, `vitest.config.ts` |
| `L-FE-SHARED` | Shared lib/hooks/DS/layout | Frontend Engineer | `resources/js/Components/**`, `resources/js/Layouts/**`, `resources/js/Hooks/**`, `resources/js/lib/**`, `resources/js/helpers.*`, `resources/js/theme.*` |
| `L-CASHIER` | Cashier TS + CSS | Frontend Engineer | `resources/js/features/cashier/**`, `resources/css/cashier*.css` (termasuk `cashier-mobile.css`) |
| `L-CUSTOMER` | Customer TS + CSS | Frontend Engineer | `resources/js/features/customer/**`, `resources/css/system/customer.css`; derived: `resources/js/features/receipt/**`, `app/Http/Controllers/Customer/**`, `tests/Feature/Customer/**` |
| `L-CSS` | Token, primitives, base, stylelint | Frontend Engineer | `resources/css/system/tokens.css`, `resources/css/system/primitives.css`, `resources/css/system/typography.css`, `resources/css/app.css`, `resources/css/index.css` (baru), `resources/css/system/base.css` (baru); **bukan** `customer.css`, **bukan** `cashier*.css` |
| `L-AUTH` | Auth hardening, session, audit | Security + Backend | `app/Http/Controllers/Auth/**`, `app/Services/Auth/**`, `app/Http/Middleware/AndroidOwnerLogin.php`, `TrackCashierHistory.php`, `EnsurePasswordChanged.php`, `RoleMiddleware.php`, `config/auth.php`, `config/session.php`, `app/Console/Commands/AdminRecover.php`, `GenerateRecoveryCodes.php`, `tests/Feature/Auth/**`, `tests/Feature/Security/**`; model `app/Models/User.php` lewat L-SCHEMA (P2-11) |
| `L-DOCS` | Runbook, ADR, docs guard | Tech Writer + Security | `docs/**` (termasuk plan ini), `README.md`, `CLAUDE.md`, `CHANGELOG.md`; lane lain memberi konten, hanya L-DOCS yang mengedit |

### 15.3 Dependency graph dan critical path

```mermaid
flowchart LR
  G0[G0 Baseline & contracts] --> P1[P1 DB core + PHP 8.4]
  G0 --> P8A[P8-01 FE toolchain]
  P1 --> P2[P2 Schema, migrations, IDs]
  P1 --> P3[P3 Profile, capability, routes]
  P2 --> P3
  P1 --> P4[P4 Storage, mining, P4-13 render]
  P2 --> P4
  P3 --> P5[P5 VPS]
  P2 --> P6[P6 Vercel web + storage]
  P3 --> P6
  P4 -. mining conditional .-> G4[G4 Storage/mining]
  P3 --> P7[P7 Android]
  P2 --> P7
  P8A --> P8[P8 TS & CSS]
  P3 --> P8
  P3 --> P9[P9 Docs & security]
  P1 --> P115[P1-15 ops:prune]
  P3 --> P303[P3-03 route gate]
  P4 --> P404[P4-04 datamining:prune]
  P4 --> P411[P4-11 qris:prune]
  P5 --> P509[P5-09 backup:verify]
  P115 --> P312[P3-12 scheduler entries]
  P303 --> P312
  P404 --> P312
  P411 --> P312
  P509 --> P312
  P312 --> P505[P5-05 final schedule:list]
  P5 --> P505
  P505 -. schedule:list .-> G5[G5 VPS]
  P5 --> G5
  P6 --> G6[G6 Vercel]
  P7 --> G7[G7 Android]
  G4 -. conditional .-> G6
  G5 --> P10[P10 Final verification]
  G6 --> P10
  G7 --> P10
  P8 --> P10
  P9 --> P10
  P10 --> P1005[P10-05 Release acceptance]
  P1005 --> P11[P11 Architecture & Test Quality Audit]
  P11 --> G9[G9 Quality Audit]
  G9 --> G8[G8 Final acceptance]
```

**Catatan graph:** `P3-12` adalah task cross-phase; ia berjalan setelah `P1-15`/`P4-04`/`P4-11`/`P5-09`, dan `P5-05` tetap verifikasi final `schedule:list`. Node fase bukan barrier ketat.

Critical path:

1. **Vercel:** `G0` → `P0-03` → `P1-01` → `P1-02` → `P1-10` → `P1-13` → `P1-14` → `P2-04` → `P3-01` → `P3-03` → `P3-10` → `P6-01` → `P6-02` → `P6-04` (storage: `P4-02` → `P4-08`) → `P6-05` → `P6-06` → `P6-07` → `P6-08` → `G6`. Mining adalah **jalur conditional** `P4-04/P4-05/P4-13` → `G4` → `G6`; mining bukan prasyarat worker daemon Vercel.
2. **Android:** `P1-11` → `P3-03` → `P7-01` (preflight PHP 8.4/CVE, tanpa build) → `P7-00/P7-02` (install NativePHP+mobile-ui + first WebView/axios smoke) → `P7-03` → `P7-04/P7-05/P7-06/P7-07` → `P7-08` → `P7-09` → `G7`. `P7-01` hard stop; G7 memverifikasi **APK hasil build**, bukan hanya preflight.
3. **Frontend:** `P8-01` → `P8-02` → `P8-03` → `P8-04/05` → `P8-06` → `P8-07` (read-only verification) → `P8-08` → `G8`, paralel dengan DB kecuali tipe props yang berubah di `P3`. `P8-07` tidak mengedit file aplikasi; sisa temuan dibuka sebagai task cleanup per lane.
4. **Quality audit:** `P10-05` → `P11-01` → `P11-02` → `P11-03`/`P11-04` → `P11-05`/`P11-06` → `P11-07` → `G9` → `G8`.

Aturan dependency:

- `P2` tidak mulai sebelum `P1-01` dan `P1-02` merge, karena migrasi harus diuji pada dialek yang benar.
- `P2-11` adalah implementasi model `public_id` (L-SCHEMA, Phase 2) termasuk command `public_ids:backfill` dan additive unique-index migration; `P2-07` hanya verifikasi/contract dan bergantung pada `P2-11`. Setelah `P2-11`, perubahan `app/Models/**` lewat L-SCHEMA.
- `P2-02` menghapus/mengarsipkan 3 data migration dan men-scaffold command `minepos:*`; `P2-06` memastikan seed menghasilkan batch code/MinePOS/menu unit benar; `P2-09` rehearsal bergantung `P2-02`/`P2-06`/`P2-08`/`P2-11` dengan 23 create-only + unique-index migration.
- `P3-12` (L-PROFILE) menjadwalkan command; implementasi command dimiliki `P1-15` (`ops:prune`), `P4-04` (`datamining:prune`), `P4-11` (`qris:prune`), dan `P5-09` (`backup:verify`). `P3-12` baru dieksekusi setelah `P1-15`/`P4-04`/`P4-11`/`P5-09` selesai; `P5-05` tetap verifikasi final `schedule:list` dari `P3-12` dan hasil `P5-09`.
- `P3` tidak mengubah `routes/*.php` bersamaan dengan `P5/P6/P7`; route gate dimiliki `L-PROFILE` sampai G3.
- `P4` boleh paralel dengan `P3`, tetapi `P4-05` hanya membaca kontrak dataset dan tidak mengubah schema. Mining hanya menjadi prasyarat `G4`, bukan prasyarat daemon/worker Vercel. `P4-01` tidak mengedit model; accessor `Menu` dikerjakan `P4-09` (L-SCHEMA) setelah `P4-01`/`P2-11`.
- `P4-13` (L-FILAMENT) adalah render gate 22 widget mining (chart + summary/stat/preprocessing) dan bergantung pada kontrak payload v2 `P4-04`; `P4-04` memiliki `app/Support/DataminingSummary.php` dan tidak lagi memiliki acceptance render widget. `P4-12` tetap snapshot summary-only dan tidak memakai chart spec. `L-MINING` tidak mengedit `app/Filament/**`; `L-FILAMENT` tidak mengedit `app/Support/**`.
- `P8-04`/`P8-05` tidak boleh berjalan bersamaan pada file yang sama; masing-masing lane memegang direktorinya. `Pages/**` dan `app.*` hanya `L-FE-TOOL`. `P8-07` read-only; `P8-08` memakai `tests/js/**` milik `L-FE-TOOL`.
- `P5/P6/P7` masing-masing memiliki Docker/vercel/nativephp file; perubahan `composer.json`/`composer.lock` hanya lewat slot `L-INTEGRATION` (`P1-14`, `P4-08`, `P7-00`).
- `P6-05` (Daemons) bergantung pada plan Vercel Q2. **Pro default** dua daemon untuk selalu-on; Hobby hanya pilot **satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work` ≤9 hari** (cap teoretis ~17,5 hari; dua 2 GiB hanya ~4,4 hari dan tidak dipakai), atau worker eksternal/VPS-only.
- `P10-01`/`P10-02`/`P10-03` bergantung pada gate `G4/G6/G7` atau task konkret `P5-08`/`P6-08`/`P7-09`; **tidak** bergantung pada `G8`. `P10-05` → `P11-01` → `P11-02` → `P11-03`/`P11-04` → `P11-05`/`P11-06` → `P11-07` → `G9` → `G8`. Tidak ada edge `G8 → P10`.
- `P11-01`/`P11-04` read-only (evidence only); `P11-02` hotspot files ditetapkan oleh `P11-01` dan lane mengikuti owner file; `P11-03`/`P11-05`/`P11-06` memakai `tests/Quality/**` L-QA; `P11-07` L-DOCS.

### 15.4 Master task table

Kolom `Fase` memakai nomor fase; ID task unik dan tidak dipakai ulang. Semua path relatif terhadap root repo. Tabel ini memuat **121 task unik** (114 + P11-01..P11-07) dan mencakup fase 0–11; Phase 11 adalah audit arsitektur/test sebelum G9/G8. Penambahan P4-13 dan perluasan P4-04 ke `app/Support/DataminingSummary.php` tidak mengubah 18 lane atau batas 6–8 worker. B-clean/review 1.8 memperluas P2-02/P2-06/P2-09/P2-11 dan dependency P3-12 tanpa menambah task.

| Fase | ID | Lane | Owner | Files/globs | Depends | Deliverable | Acceptance | Verification |
|---:|---|---|---|---|---|---|---|---|
| 0 | P0-01 | L-INTEGRATION | Tech Lead | `composer.json`, `composer.lock` (read-only) | — | Baseline manifest: commit, versi PHP/Node/Laravel/Filament, jumlah migration/test/file FE, hash lockfile | Manifest cocok `2e353030`; semua angka punya perintah; tidak ada edit file | `git rev-parse HEAD`; `php -v`; `node -v`; `git ls-files 'resources/js/**'` |
| 0 | P0-02 | L-QA | QA Engineer | `phpunit*.xml`, `.github/workflows/ci.yml` (read-only), `.omo/evidence/**` | P0-01 | Baseline test run dengan `phpunit.sqlite.xml` eksplisit dan daftar failure, tanpa perbaikan | 526 method terdaftar; baseline PASS/FAIL **belum diketahui** sampai run; expected/allowed failure dicatat; tidak ada test dihapus; tidak klaim 526 lulus | `composer install`; `vendor/bin/phpunit -c phpunit.sqlite.xml --log-junit .omo/evidence/P0-02/phpunit.xml` |
| 0 | P0-03 | L-PROFILE | Tech Lead + Backend | `config/profiles.php`, `config/features.php` (read-only) | P0-01 | Kontrak `APP_PROFILE`, 13 capability key, 6 flag allowlist (`customer_api` added), fallback/unknown; konten docs diserahkan ke L-DOCS | Tiga profil dan cut list disepakati; `customer_api`/`receipt` semantics disepakati; tidak ada `env('APP_PROFILE')` di call site | Review; `rg -n "APP_PROFILE" app config routes` |
| 0 | P0-04 | L-DB | DB Engineer | `config/database.php` (read-only) | P0-01 | Kontrak portabilitas: driver, PRAGMA, `lockForUpdate`, matriks CI; `phpunit.sqlite.xml` didelegasikan ke L-QA P1-12, docs ke L-DOCS | Hanya `sqlite`/`libsql`; pgsql/mysql/mariadb/sqlsrv out of scope | Review; `rg -n "pgsql\|mysql" config/database.php` |
| 0 | P0-05 | L-INTEGRATION | Integrator | — (read-only protocol) | P0-01 | Protokol branch, lock map, merge queue, template evidence | Lock map §15.6 disetujui; setiap task punya files/verification; tidak ada file edit | Review checklist |
| 0 | P0-06 | L-ANDROID (L-VERCEL reviewer) | Android Engineer + DevOps + Security | — (read-only preflight) | P0-01 | Preflight NativePHP PHP 8.4/CVE, Turso, Vercel Daemons/plan, object storage; hanya baca docs/registry | Semua asumsi eksternal ditandai; tidak ada build/deploy; tidak menjalankan `composer show` seolah NativePHP terpasang | Docs resmi; registry; evidence |
| 0 | P0-07 | L-INTEGRATION | Integrator | `composer.json`, `composer.lock` (read-only) | P0-05 | Freeze shared files contract, lock map, dan aturan consumer-request-owner-applies | Lock map reviewed; P0-08 validator task created; tidak ada double assignment; tidak ada klaim eksekusi | Review checklist lock map §15.6 |
| 0 | P0-08 | L-QA | QA Engineer + Integrator | `tools/check-plan-locks.php` | P0-05/P0-07 | Plan lock validator: parse task table + lock map termasuk carve-out `tools/check-migrations.sh`; gagal jika file task beririsan dengan glob eksklusif lane lain | Validator lulus pada plan ini setelah P8-07 read-only; fixture negatif gagal; bukan app code; belum dieksekusi — exit code hanya boleh diklaim dari evidence P0-08 | `php tools/check-plan-locks.php` (saat eksekusi); fixture negatif; simpan output di `.omo/evidence/P0-08/` |
| 1 | P1-01 | L-DB | DB Engineer | `config/database.php`, `.env.example`, `.env.testing` | G0/P0-04 | Hapus koneksi `pgsql`, `mysql`, `mariadb`, `sqlsrv`, `redis`; default SQLite; siapkan slot `libsql`; `phpunit.xml` didelegasikan ke L-QA P1-12 dan compose ke L-VPS P5-02 | Tidak ada driver non-SQLite; default lokal/testing `sqlite` | `rg -n "pgsql\|mysql\|mariadb\|sqlsrv" config/database.php .env.example` = 0 |
| 1 | P1-02 | L-DB | DB Engineer | `app/Support/DbDialect.php`, `tests/Unit/Support/DbDialectTest.php` | P1-01 | `DbDialect` hanya `sqlite`/`libsql`; helper tanggal/JSON/FK; unknown throw | Unit test sqlite/libsql sama; unknown `RuntimeException`; `MI`/`MONTH` benar | `vendor/bin/phpunit tests/Unit/Support/DbDialectTest.php`; `rg -n "DATE_FORMAT\|FOREIGN_KEY_CHECKS" app/Support/DbDialect.php` = 0 |
| 1 | P1-03 | L-DB | DB Engineer | `config/database.php`, `app/Support/Database/SqliteRetry.php`, `tests/Feature/Concurrency/**` | P1-01 | Kebijakan `BEGIN IMMEDIATE`, busy timeout, retry `SQLITE_BUSY`; audit `lockForUpdate` read-only | Read-modify-write stok/order dalam transaksi; retry maksimal 3; tidak ada keputusan bergantung row lock; call-site fix di P1-16 | Test 20 proses paralel; `rg -n "lockForUpdate" app`; log `SQLITE_BUSY` = 0 |
| 1 | P1-04 | L-DB | DB Engineer | `config/app.php`, `app/Support/BusinessTime.php`, `tests/Unit/Support/BusinessTimeTest.php` | P1-02 | UTC + `Asia/Jakarta` display; helper batas hari/bulan; consumer widget/report di lane masing-masing | Laporan 23:30 WIB masuk hari benar; test tengah malam | `vendor/bin/phpunit --filter=BusinessTimeTest` |
| 1 | P1-05 | L-AUTH | Security + Backend | `app/Http/Controllers/Auth/**`, `tests/Feature/Auth/**` | P1-02 | Normalisasi email lowercase dan login case-insensitive di jalur Auth (controller/request); unique index `lower(email)` dan mutator model diserahkan ke kontrak schema L-SCHEMA (P2-04/P2-11); lane ini tidak mengedit model | Login `Admin@...` menemukan `admin@...`; input auth disimpan lowercase; tidak ada edit `app/Models/**`; kontrak unique case-insensitive dicatat untuk L-SCHEMA | `vendor/bin/phpunit --filter=UserCaseSensitivityTest`; `rg -n "likeInsensitive" app/Http/Controllers/Auth`; review tidak ada edit model |
| 1 | P1-06 | L-DB | DB Engineer | `app/Support/Quantity.php`, `tests/Unit/Support/QuantityTest.php` | P1-02 | `decimal(10,3)` + cast `decimal:3` untuk inventori/stok; helper bcmath/rounding; `order_items.quantity` tetap integer dan `stock_reservations.quantity` tetap unsigned integer | `0.1 + 0.2 = 0.300`; stok tidak negatif karena pembulatan; laporan sama sqlite/libsql; dua kolom integer tidak diubah | `vendor/bin/phpunit --filter=QuantityTest`; query `ROUND(SUM(quantity),3)` |
| 1 | P1-07 | L-DB | DB Engineer | `tests/Feature/Concurrency/**` | P1-01 | Harness race generator kode: order `MAX(SUBSTR)`, batch `MAX(SUBSTR)`, adjustment `COUNT`; model dibaca read-only | Harness membuktikan duplikat/gap sebelum fix; tidak ada perubahan produksi | `vendor/bin/phpunit --filter=CodeGenerationRaceTest` (diharapkan gagal sebelum P2-05) |
| 1 | P1-08 | L-DB | DB Engineer | `config/cache.php`, `config/queue.php`, `config/database.php`, `tests/Feature/Concurrency/**` | P1-01 | Cache/queue memakai koneksi SQLite; `after_commit`; retry job; session didelegasikan ke L-AUTH P3-10 | Job tidak hilang saat rollback; cache/queue SQLite; tidak mengubah `config/session.php` | `vendor/bin/phpunit --filter=SessionQueueTest`; cek tabel `cache`, `jobs` |
| 1 | P1-09 | L-DB | DB Engineer | `app/Console/Commands/DbDoctor.php`, `app/Support/DbHealth.php`, `tests/Feature/Concurrency/**` | P1-01 | `php artisan db:doctor`: journal, busy timeout, FK, integrity, WAL size | Exit 0 sehat; exit 1 dengan pesan actionable | `php artisan db:doctor`; `PRAGMA journal_mode;`; `PRAGMA integrity_check;` |
| 1 | P1-10 | L-DB | DB Engineer + DevOps | — (spike branch, tanpa merge) | P1-01/P1-02 | Spike Turso **candidate B only** (`tursodatabase/turso-driver-laravel` v1.7.1); candidate A dicatat NO-GO karena Laravel 11/12-only; ukur install extension, migrasi, transaksi, latency, rollback; ADR content ke L-DOCS | Satu driver B dipilih/ditolak dengan bukti; candidate A NO-GO tercatat; requirement extension/ABI jelas; tidak ada edit repo utama | Spike branch; 23 create-only migration; `php -m` libsql; `turso db shell ... "PRAGMA integrity_check"`; evidence |
| 1 | P1-11 | L-INTEGRATION | Tech Lead | `composer.json`, `composer.lock` | P1-01 | `php: ^8.4`, platform 8.4 terbaru, PHPCompatibility; baseline memakai `phpunit.sqlite.xml`, bukan `phpunit.xml` | Lock resolve di 8.4 dan 8.5; tidak ada sintaks 8.5-only; baseline dijalankan dengan config SQLite eksplisit | `composer validate`; `composer install --no-interaction` di 8.4; `vendor/bin/phpunit -c phpunit.sqlite.xml` |
| 1 | P1-12 | L-QA | QA Engineer | `phpunit*.xml`, `.github/workflows/ci.yml` | P1-01/P1-11 | File SQLite default, memory subset, Turso contract; job PHP 8.4/8.5 | Default file-backed; memory subset jalan; Turso hanya dengan secret; `phpunit.xml` tidak lagi PostgreSQL | `php artisan test --configuration=phpunit.sqlite.xml`; `php artisan test -c phpunit.memory.xml`; `php artisan test -c phpunit.turso.xml` |
| 1 | P1-13 | L-DB | DB Engineer | `config/database.php`, `config/cache.php`, `config/queue.php` | P1-01/P1-10 | Koneksi `libsql` + default cache/queue profile-aware untuk Vercel/Android; dikonsumsi P6-02/P7-03 | Nama koneksi `libsql` ada; tidak ada `CACHE_STORE=database` yang dipaksakan ke Vercel; config tidak menyentuh session | `php artisan config:show database`; test config profile; `rg -n "libsql" config/database.php` |
| 1 | P1-14 | L-INTEGRATION | Integrator | `composer.json`, `composer.lock` | P1-10 | Slot Composer: tambah hanya driver B `tursodatabase/turso-driver-laravel` jika spike GO; candidate A tidak dipakai; satu perubahan per PR | Hanya B; versi driver/installer/extension dipin; candidate A tidak masuk lock; `composer validate` lulus | `composer validate`; `composer show` driver; image build check |
| 1 | P1-15 | L-DB | DB Engineer | `app/Console/Commands/OpsPrune.php`, `tests/Feature/Database/OpsPruneTest.php` | P2-04/P2-01 | Command `ops:prune`: hapus hanya tabel operasional (`sessions`, `cache`, `jobs`, `failed_jobs`, `audit_events` 365 hari, `rate_limits`, `idempotency_keys`, `password_recovery_codes`, `password_reset_tokens`, `cashier_histories` 24 bulan); dry-run + batch; tanpa cascade ke tabel bisnis | Dry-run melaporkan baris; tabel bisnis utuh; `receipt_token` tetap valid; exit 0 | `php artisan ops:prune --dry-run`; `vendor/bin/phpunit --filter=OpsPruneTest`; row count tabel bisnis sebelum/sesudah |
| 1 | P1-16 | L-SCHEMA | Backend Engineer | `app/Services/Stock/**`, `app/Services/InventoryService.php`, `app/Services/StockReconciliationService.php` | P1-03 | Ganti `lockForUpdate` di call site stok/order dengan conditional update/unique retry/`BEGIN IMMEDIATE` | Tidak ada ketergantungan row lock; 20 proses paralel lulus; tidak mengubah schema | `vendor/bin/phpunit --filter=Concurrency`; `rg -n "lockForUpdate" app/Services` |
| 2 | P2-01 | L-SCHEMA | DB Engineer | `database/migrations/**`, `tests/Feature/Migrations/**` | P1-02 | Audit 23 create-only migration: portabilitas, FK order, index, timestamp, JSON, decimal; dokumentasikan exception `useCurrent()`; 3 data migration diidentifikasi untuk dihapus P2-02, bukan diaudit | `migrate:fresh` dan rollback step 1 lulus di SQLite pada kondisi current (23 create-only + 3 data migration sebelum removal); tanpa SQL driver; 23 file create-only tidak diubah untuk `useCurrent()`; tidak ada acceptance untuk 3 data migration | `php artisan migrate:fresh`; `php artisan migrate:rollback --step=1`; `rg -n "DB::statement" database/migrations` = 0; review audit hanya 23 create-only |
| 2 | P2-02 | L-SCHEMA | DB Engineer | `database/migrations/2026_10_30_000001_normalize_ingredient_batch_codes.php`, `database/migrations/2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php`, `database/migrations/2026_10_31_000002_backfill_menu_ingredient_units.php`, `database/migrations-archive/**`, `app/Console/Commands/RebrandPersistedData.php`, `app/Console/Commands/NormalizeBatchCodes.php`, `app/Console/Commands/BackfillMenuUnits.php`, `tests/Feature/Migrations/**` | P2-01 | Hapus/arsipkan 3 data migration ke `database/migrations-archive/`; scaffold command dengan signature persis: `minepos:rebrand-files`, `minepos:normalize-batch-codes`, `minepos:backfill-menu-units`; command idempoten; **tidak** mengerjakan seed data correctness (milik P2-06) | 3 file tidak ada di `database/migrations/`; tiga command ada dengan signature persis; idempotency test command lulus; tidak ada Storage/Cache di migrasi; tidak ada acceptance seed correctness di task ini | `php artisan list \| rg "minepos:"`; test `DataFixCommandTest`; `rg -n "normalize_ingredient\|rebrand_persisted\|backfill_menu_ingredient" database/migrations` = 0 |
| 2 | P2-03 | L-SCHEMA | DB Engineer | `database/migrations/**`, `tests/Feature/Migrations/**` | P2-01/P2-02 | FK/unique/index setara; index query Filament utama | `PRAGMA foreign_key_check` kosong; unique email/order/batch/adjustment ada | `TMP_DB="$(mktemp /tmp/minepos-p2-03-XXXXXX.sqlite)"`; `DB_DATABASE="$TMP_DB" php artisan migrate:fresh --force`; `sqlite3 "$TMP_DB" "PRAGMA foreign_key_check;"`; `EXPLAIN QUERY PLAN` 10 query |
| 2 | P2-04 | L-SCHEMA | DB Engineer | `database/migrations/**`, `tests/Feature/Migrations/**` | P2-03 | **Pemilik schema additive awal P2** `audit_events`; `public_id` 14 tabel **nullable + non-unique index only** (schema-only; tanpa pengisian data/unique index); **Release A**, command release B P2-11 sebelum backfill, unique index release C; `rate_limits`, `idempotency_keys`; `terminal_code`/`device_id`; `schema_version`; unique index `lower(email)` untuk kontrak P1-05 | Migrasi additive idempoten; `public_id` nullable + index non-unik; **0 legacy data migration; schema-only; 0 data writes**; tidak ada unique index `public_id` sebelum P2-11; unique email case-insensitive; tidak mengubah 23 create-only baseline; tanpa tabel `terminals`; tanpa `app/Models/**` | `php artisan migrate:fresh`; `PRAGMA table_info`; `PRAGMA index_list('users')`; test constraint; review tidak ada data write dan tidak ada unique index `public_id` |
| 2 | P2-05 | L-DB | DB Engineer | `app/Support/CodeGenerator.php`, `tests/Feature/Concurrency/**` | P1-07/P2-04 | Generator kode reusable: format tetap; order/batch `MAX(SUBSTR)`; adjustment diperbaiki dari `COUNT` ke `MAX`/shared + unique retry | 20 proses paralel tanpa duplikat; format `ORD-DDMMYY-NNNN`/`BAT-DDMMYY-NNN` tetap; gap boleh; call-site wiring di P2-10 | `vendor/bin/phpunit --filter=CodeGenerationRaceTest`; `--filter=CodeFormatTest` |
| 2 | P2-06 | L-SCHEMA | Backend Engineer | `database/seeders/**`, `database/factories/**`, `tests/Feature/Migrations/**` | P2-01/P2-02 | Seed safety + seed data correctness: demo/prod separation; password default dihapus; seed idempoten; fresh seed menghasilkan batch code `BAT-` benar, nilai persisted MinePOS, unit menu-ingredient benar, dan `public_id` untuk semua baris; memakai/menyelaraskan command signature `minepos:rebrand-files`, `minepos:normalize-batch-codes`, `minepos:backfill-menu-units` (scaffolded P2-02). P2-02 memiliki removal/command scaffolding; P2-06 memiliki seed correctness | `DemoCafeSeeder` menolak non-local; produksi tanpa password `password`; seed correctness batch code/MinePOS/menu unit + `public_id` tidak null lulus; `migrate:fresh --seed` reproducible; seed memakai/menyelaraskan signature `minepos:rebrand-files`, `minepos:normalize-batch-codes`, `minepos:backfill-menu-units` (keberadaan command diverifikasi P2-02); tidak menduplikasi acceptance P2-02 | `php artisan migrate:fresh --seed`; `php artisan db:seed --class=DatabaseSeeder`; test `SeederSafetyTest`; test `SeedCorrectnessTest`; `php artisan list \| rg "minepos:"`; `rg -n "Hash::make\('password'\)" database/seeders` |
| 2 | P2-07 | L-SCHEMA | Backend Engineer | — (read-only verification/contract) | P2-11 | Verifikasi kontrak `public_id`/command backfill/verify/route-binding hasil P2-11; cek `public_ids:backfill --dry-run`, `public_ids:verify`, dan additive unique-index migration, bukan backfill P2-04; identitas terminal tetap di P3-08 | 14 model memakai route key `public_id`; URL tidak mengekspos ID auto-increment; binding 404 untuk public_id tak dikenal; command + unique-index migration terverifikasi; tanpa tabel terminals | `rg -n "getRouteKeyName" app/Models`; `php artisan public_ids:backfill --dry-run`; `php artisan public_ids:verify`; `vendor/bin/phpunit --filter=PublicIdRouteBindingTest`; `vendor/bin/phpunit --filter=PublicIdBackfillCommandTest`; review P2-11 command + unique-index migration |
| 2 | P2-08 | L-SCHEMA | Backend Engineer | `app/Console/Commands/OfflineExport.php`, `app/Console/Commands/OfflineImport.php`, `app/Support/Manifest.php`, `tests/Feature/Offline/**` | P2-04 | `offline:export`/`offline:import` CLI v1: manifest, JSONL termasuk payload `datamining_runs` (chart spec) bila disertakan, checksum, dry-run; bukan UI Android dan tanpa file gambar chart | Export menghasilkan manifest + payload JSONL/data; manifest tidak memuat file PNG/SVG/chart; dry-run menolak schema/checksum salah; import ke DB kosong lulus; import dijalankan di VPS | `php artisan offline:export --output=/tmp/minepos-export`; `php artisan offline:import --dry-run /tmp/minepos-export`; test round-trip; `rg -n "\.png\|\.svg\|chart" /tmp/minepos-export/manifest.json` = 0 |
| 2 | P2-09 | L-SCHEMA | QA Engineer | `tests/Feature/Migrations/**`, `tools/check-migrations.sh` | P2-02/P2-06/P2-08/P2-11 | Rehearsal: `migrate:fresh --seed` dengan 23 create-only + additive schema migrations; 0 legacy data migration; verifikasi seed batch code/MinePOS/menu unit; unique-index migration + `public_id` NULL count 0; rollback, re-run, idempotensi, export/import round-trip | 23 create-only + additive schema migrations lulus; 0 data migration (data-writing); seed correctness lulus; unique-index migration + 14 unique index `public_id` terverifikasi; tiga skenario lulus; waktu migrasi dicatat; rollback data memakai restore backup; tidak ada data loss | `php artisan migrate:fresh --seed`; `php artisan migrate:rollback`; `bash tools/check-migrations.sh`; `php artisan public_ids:verify`; `vendor/bin/phpunit --filter=SeedCorrectnessTest`; `vendor/bin/phpunit --filter=PublicIdBackfillCommandTest`; `rg -n "normalize_ingredient\|rebrand_persisted\|backfill_menu_ingredient" database/migrations` = 0 |
| 2 | P2-10 | L-SCHEMA | Backend Engineer | `app/Models/Order.php`, `app/Models/IngredientBatch.php`, `app/Services/StockReconciliationService.php`, `tests/Feature/Migrations/**` | P2-05 | Wire generator `CodeGenerator` ke `Order`, `IngredientBatch`, dan `StockReconciliationService`; format tetap; adjustment keluar dari `COUNT` | Unique + retry tetap lapisan kedua; 20 proses paralel lulus; tidak ada duplikat/gap aneh | `vendor/bin/phpunit --filter=CodeFormatTest`; `--filter=CodeGenerationRaceTest`; review query |
| 2 | P2-11 | L-SCHEMA | Backend Engineer | `app/Models/**`, `app/Support/PublicId.php`, `app/Console/Commands/BackfillPublicIds.php`, `app/Console/Commands/VerifyPublicIds.php`, `database/migrations/2026_12_06_000001_add_unique_public_id_indexes.php`, `tests/Feature/Models/**` | P2-04 | Implementasi `App\Support\PublicId` + trait `App\Models\Concerns\HasPublicId`; terapkan trait + `getRouteKeyName()` ke 14 model/table; command `public_ids:backfill` idempoten/batch + `--dry-run`; command `public_ids:verify` read-only NULL-count; **release packaging**: B deploy command code tanpa unique-index migration (pastikan `php artisan list` memuat kedua command), lalu backfill/verify, C deploy unique-index migration; migration unique index 14 tabel **idempoten re-run** (guard `Schema::hasIndex`/equivalent), `down()` drops 14 unique index, abort actionable NULL > 0 sebelum DDL dan tidak tercatat di `migrations`; fresh/seed mengisi `public_id`; route binding/trait unchanged; mutator `email` lowercase pada `User` (kontrak P1-05) | 14 model memakai trait; dry-run tanpa write; backfill idempoten/batch; command code B ada sebelum backfill (`public_ids:*`); `public_ids:verify` exit 0 hanya bila NULL count 0; unique-index migration release C setelah command; migration idempoten pada re-run/partial failure; `down()` drops 14 unique index; guard NULL > 0 abort actionable dan migration tidak ditandai run; `PublicIdUniqueIndexMigrationTest` menguji re-run/partial failure + NULL abort; `PublicIdRequiredTest` (model create tanpa public_id mendapatkannya, seeder mengisi semua, raw insert tanpa public_id bukan jalur didukung); 14 unique index `public_id`; binding resolve; email auth tersimpan lowercase; tidak mengedit 23 create-only baseline; tidak ada data-writing migration; fresh seed mengisi `public_id` | `php artisan list \| rg "public_ids:"`; `php artisan public_ids:backfill --dry-run`; `php artisan public_ids:backfill`; `php artisan public_ids:verify`; `php artisan migrate --force`; `php artisan migrate:rollback --step=1`; `vendor/bin/phpunit --filter=PublicIdUniqueIndexMigrationTest`; `vendor/bin/phpunit --filter=PublicIdBackfillCommandTest`; `vendor/bin/phpunit --filter=PublicIdRequiredTest`; `vendor/bin/phpunit --filter=PublicIdRouteBindingTest`; `SELECT COUNT(*) FROM <table> WHERE public_id IS NULL` = 0 untuk 14 tabel; `PRAGMA index_list` 14 unique index; `rg -n "HasPublicId" app/Models` = 14; `rg -n "getRouteKeyName" app/Models`; `UserCaseSensitivityTest`; review migration guard/down/idempotency hanya schema |
| 3 | P3-01 | L-PROFILE | Backend Engineer | `config/profiles.php`, `app/Profiles/Profile.php`, `app/Profiles/ProfileManager.php`, `app/Providers/ProfileServiceProvider.php`, `tests/Feature/Profile/**` | P0-03/P1-02 | `APP_PROFILE` tervalidasi saat boot; profile immutable; helper `isAndroid()/isVps()/isVercel()` | Nilai invalid gagal boot; default test `vps`; tanpa env langsung di luar Profile | `APP_PROFILE=invalid php artisan about` gagal; `ProfileTest` |
| 3 | P3-02 | L-PROFILE | Backend Engineer | `app/Enums/Capability.php`, `config/profiles.php`, `tests/Feature/Profile/**` | P3-01 | Registry **13 capability keys exact** (§5.3/§8.2) sebagai satu sumber; `ProfileManager::capability()`; setiap profil memuat semua key boolean eksplisit | 13 key ada dan boolean di 3 profil; tidak ada default true/false untuk key hilang; unknown key gagal; `FeatureTest` allowlist enam flag/mapping lulus | Test matrix; review §5.3/§8.2 |
| 3 | P3-03 | L-PROFILE | Backend Engineer | `app/Http/Middleware/EnsureProfileCapability.php`, `bootstrap/app.php`, `tests/Feature/Profile/**` | P3-02 | Middleware `profile.capability:<name>`; 404 fail-closed untuk capability false/unknown | Request capability false/unknown = 404, bukan 403/500 | `vendor/bin/phpunit --filter=ProfileRouteGateTest`; `php artisan route:list --json` |
| 3 | P3-04 | L-PROFILE | Backend Engineer | `routes/web.php`, `routes/api.php`, `routes/customer-web.php`, `routes/customer-api.php`, `bootstrap/app.php`, `tests/Feature/Profile/**` | P3-03 | Load route per profile: customer-web `customer_web` + `FEATURE_CUSTOMER_WEB`; customer-api `customer_api` + `FEATURE_CUSTOMER_API`; `/struk-pesanan` di customer-web dengan `profile.capability:receipt` tanpa `FEATURE_RECEIPT_WHATSAPP`; Android cut | Android `/pelanggan/*`, `/api/pesanan*`, `/struk-pesanan*` = 404; VPS/Vercel 200/302; receipt tetap 200 saat `FEATURE_RECEIPT_WHATSAPP=false` | `AndroidRouteCutTest`; `ReceiptWhatsAppGateTest`; `APP_PROFILE=android php artisan route:list`; `curl` 404 |
| 3 | P3-05 | L-AUTH | Backend + Security | `app/Http/Middleware/AndroidOwnerLogin.php`, `config/auth.php`, `tests/Feature/Auth/**` | P3-01/P3-03 | Auto-login device owner hanya Android; tidak aktif untuk `api/*`; audit event; perubahan model `User` lewat L-SCHEMA (P2-11) | Android web memakai owner; API tetap guest/404; profile lain tidak berubah | `APP_PROFILE=android vendor/bin/phpunit --filter=AndroidOwnerLoginTest`; cek log |
| 3 | P3-06 | L-FILAMENT | Filament Engineer | `app/Providers/Filament/AdminPanelProvider.php`, `app/Filament/**`, `tests/Feature/Admin/**` | P3-02 | Registry eksplisit per profile memakai capability `filament`/`admin_lite`; Android whitelist; auto-discovery hanya vps/vercel | 7 resource/4 page/5 widget Android; cut tidak termuat; `filament`/`admin_lite` mutually exclusive | `FilamentRegistryTest`; `php artisan filament:cache-components`; `route:list` |
| 3 | P3-07 | L-FILAMENT | Filament Engineer + Product | `app/Filament/**` (read-only) | P3-06 | Kontrak fallback `admin-lite` via capability `admin_lite`: layar minimum, route, cut; docs diserahkan ke L-DOCS | Disetujui sebelum P7-05; `filament`/`admin_lite` mutually exclusive; tidak ada implementasi ganda sebelum gate gagal | Review dokumen; checklist fallback |
| 3 | P3-08 | L-PROFILE | Backend Engineer | `app/Support/TerminalIdentity.php`, `app/Services/CashierHistoryService.php`, `config/profiles.php`, `tests/Feature/Profile/**` | P3-01/P2-04 | Identitas terminal via `POS_TERMINAL_CODE=T01`; device_id di `app_settings`; single-writer guard; tanpa tabel terminals | Satu terminal aktif; terminal kedua ditolak 409/503; tanpa tabel `terminals` | `TerminalSingleWriterTest`; `rg -n "terminals" app database/migrations` = 0 |
| 3 | P3-09 | L-PROFILE | Backend Engineer | `app/Console/Commands/ProfileCheck.php`, `app/Profiles/ProfileManager.php`, `tests/Feature/Profile/**` | P3-03/P3-04 | `profile:check`: validasi env, 13 capability key boolean, unknown/missing, route cut, storage, queue, scheduler | Exit 0 hanya konfigurasi konsisten; exit 1 daftar mismatch; Android dengan `customer_web`/`customer_api` gagal | `php artisan profile:check` untuk 3 profile di CI; `ProfileCheckCommandTest` |
| 3 | P3-10 | L-AUTH | Security + Backend | `config/session.php`, `config/auth.php`, `tests/Feature/Auth/**` | P1-08/P3-01 | Default Vercel cookie session/rate_limit (throttle password broker di `config/auth.php`); session lifetime/encrypt; **tidak** mengedit `config/cache.php`/`config/database.php` | Vercel `SESSION_DRIVER=cookie`; rate limit store database; VPS/Android session database | `VercelSessionTest`; `php artisan config:show session`; `config:show auth` |
| 3 | P3-11 | L-PROFILE | Backend Engineer | `routes/api.php`, `app/Http/Middleware/VerifyCronSecret.php`, `tests/Feature/Profile/**` | P3-04 | Route cron internal + verifikasi secret; dikonsumsi P6-06 | Cron tanpa secret 401; route hanya production; tidak ada duplicate run | `CronRouteTest`; `curl` tanpa secret = 401 |
| 3 | P3-12 | L-PROFILE | Backend Engineer | `routes/console.php` | P1-15/P3-03/P4-04/P4-11/P5-09 | Jadwalkan `exports:cleanup` harian, `stock:release-expired-reservations` per menit, `datamining:prune` harian (P4-04), `ops:prune` harian (P1-15), `qris:prune` harian (P4-11), `backup:verify` harian (P5-09); dieksekusi setelah command owner selesai; tanpa scheduler ganda | Enam entri terjadwal dengan timezone dan `withoutOverlapping`; `schedule:list` memuat semua; command owner tidak diedit; P5-05 tetap verifikasi final `schedule:list` | `php artisan schedule:list`; review cron expression |
| 4 | P4-01 | L-STORAGE | Backend Engineer | `app/Support/StorageUrl.php`, `config/filesystems.php`, `app/Services/MenuImageService.php`, `tests/Feature/Storage/**` | P1-01 | Abstraksi URL publik/privat: disk + path, signed URL bila private; hanya disk `media`/`private`/`exports`, tanpa `datamining`; model accessor `Menu` di P4-09 (L-SCHEMA), bukan task ini | Tidak ada `asset('storage/`/`url('storage/` di `StorageUrl`/config/`MenuImageService`; hanya tiga disk logis dan tidak ada disk `datamining`; URL benar local/S3; sisa model diverifikasi P4-09 | `rg -n "asset\('storage/\|url\('storage/" app/Support/StorageUrl.php app/Services/MenuImageService.php config/filesystems.php` = 0; `rg -n "datamining" app/Support/StorageUrl.php config/filesystems.php tests/Feature/Storage` = 0; `StorageUrlTest` |
| 4 | P4-02 | L-STORAGE | DevOps + Backend | `config/filesystems.php`, `tests/Feature/Storage/**` | P4-01 | R2/S3 disk config untuk `media`/`private`/`exports`, signed URL, CORS; tanpa disk `datamining`; adapter dependency belum diwajibkan dan ditambahkan nanti di P4-08 | Config disk `s3`/R2 resolve dengan fake disk; signed URL benar; hanya `media`/`private`/`exports`; tidak ada disk chart; adapter `league/flysystem-aws-s3-v3` belum diperlukan; test tidak gagal karena class adapter tidak ada | `vendor/bin/phpunit --filter=StorageS3ConfigTest` (fake disk, assert adapter belum ada); `rg -n "datamining" config/filesystems.php tests/Feature/Storage` = 0; review config; tidak ada `composer show` di task ini |
| 4 | P4-03 | L-STORAGE | Backend Engineer | `app/Actions/UploadQrisProofAction.php`, `app/Services/CafeProfileService.php`, `app/Services/MenuImageService.php`, `tests/Feature/Storage/**` | P4-01/P4-02 | QRIS proof, logo, menu image memakai disk profile-aware; cleanup terjadwal; test memakai fake/local disk, bukan S3 nyata; smoke S3 nyata ditunda ke P6-04 | Vercel tidak menulis `local`; Android lokal; file lama tidak 404; test fake/local disk lulus; tanpa dependency P4-08 | Test upload per profile dengan `Storage::fake`/local; cek disk path; `qris:prune`/`exports:cleanup`; tidak ada smoke S3 nyata |
| 4 | P4-04 | L-MINING | Backend Engineer | `app/Support/DataminingPayload.php`, `app/Support/DataminingSummary.php`, `app/Services/DataMiningRunner.php`, `app/Console/Commands/PruneDataminingRuns.php`, `tests/Feature/Datamining/**`, `tests/Unit/Support/DataminingSummaryTest.php` | P2-04/P2-11 | Kontrak payload data-only v2 (**current only**): `payload_schema_version` = **2**; payload v1 lama tidak didukung; `summary` skalar kanonis (`total_menu`, `total_ingredients`, `best_k`, `silhouette_score`, `total_rules`, `total_transactions`; `horizon_days` integer wajib prediction/null otherwise sesuai matriks per-run-type §6.11) + `tables` row-set bounded (`table_rows`, `preprocessing_logs`, row-set analisis lain) + `charts` spec; `options` JSON-safe (tanpa fungsi JavaScript/`RawJs`); summary + tables + charts <256 KB; hard row <1 MiB; `all_items` 44-subplot **default split per panel/series ≤20 series**, lalu bounded summary/tabel bila masih >256 KB/20 series, on-demand stream hanya bila keduanya gagal; `DataminingSummary` hanya membaca `summary`/`tables` kanonis, tanpa fallback; `datamining:prune` hanya prune run `datamining_runs` (90 hari/3 run tipe); tanpa file chart/chart pruner; perubahan cast/accessor model `DataminingRun` lewat L-SCHEMA (P2-11); heavy analytics dijaga capability `datamining_run` + `LimitGuard`; render widget bukan acceptance task ini (P4-13); tanpa `app/Filament/**` | `payload_schema_version=2` (hanya v2; payload lama tidak didukung); `summary`/`tables`/`charts` kanonis lulus; matriks summary per-run-type (association, clustering-menu, clustering-bahan-baku, prediction-menu, prediction-bahan-baku) tervalidasi; `horizon_days` required untuk prediction/null otherwise; `DataminingSummaryTest` + `DataminingSummaryWidgetContractTest` memuat satu fixture per run type; fixture `all_items` 44-subplot membuktikan split default ≤20 series (bounded summary/tabel hanya bila split gagal memenuhi cap); `DataminingSummaryTest` + `DataminingSummaryWidgetContractTest` lulus dengan kontrak kanonis; `MAX(LENGTH(payload)) < 1 MiB`; summary + tables + chart data total <256 KB; `options` JSON-safe; run lama terhapus; tidak ada file PNG/SVG/chart; tanpa edit `app/Filament/**`; payload contract only, tanpa klaim render widget | `SELECT MAX(LENGTH(payload)) FROM datamining_runs`; `php artisan datamining:prune --dry-run`; `DataminingPayloadSizeTest`; `DataminingChartSpecTest` (fixture `all_items` 44-subplot, `test_all_items_44_subplots_split_default`); `DataminingSummaryTest`; `DataminingSummaryWidgetContractTest`; `rg -n "summary\|tables\|payload_schema_version" app/Support/DataminingSummary.php app/Support/DataminingPayload.php`; `rg -n "payload\[" app/Support/DataminingSummary.php` (review hanya `summary`/`tables`); review tidak ada `app/Filament/**` |
| 4 | P4-05 | L-MINING | Backend + Python Engineer | `datamining/**`, `app/Services/DataMiningRunner.php`, `tests/Feature/Datamining/**` | P1-10/P4-04 | FastAPI stateless: dataset bounded masuk, summary/tables + chart spec keluar; tanpa PNG/base64/file chart di API path; hapus adapter DB dari runtime. Jika matplotlib dipertahankan untuk laporan offline non-API, output-nya tidak dipersist dan bukan bagian data-mining API; jika tidak, hapus dari API path | Python tidak punya kredensial DB; parity test membandingkan summary/tables + chart spec, bukan gambar; respons API tanpa PNG/SVG/base64/file chart; tanpa adapter Turso | `python -m pytest datamining/tests`; parity test summary/tables + chart spec; `rg -n "libsql\|turso" datamining/src` = 0; API contract test menolak PNG/SVG/base64; review import `matplotlib` hanya di modul offline non-API |
| 4 | P4-06 | L-MINING | Backend Engineer | `app/Jobs/RunDataMiningJob.php`, `config/datamining.php`, `tests/Feature/Datamining/**` | P4-04 | Job queue `datamining`; timeout profile-aware; retry idempoten; input keputusan Vercel mining; capability `datamining_run` + `LimitGuard` | Run melebihi batas gagal jelas, bukan 504; tidak ada job duplikat | Test timeout; `php artisan queue:work --queue=datamining --stop-when-empty`; cek `failed_jobs` |
| 4 | P4-07 | L-MINING | Backend Engineer | `app/Support/DataminingCacheKey.php`, `app/Services/DataMiningFingerprint.php`, `config/datamining.php`, `tests/Feature/Datamining/**` | P4-04 | Cache key memuat profile/selection/code version; TTL; invalidasi; tidak mengedit `config/cache.php` | Data antar profile tidak tercampur; cache hit benar | `DataminingCacheKeyTest`; run dua selection berbeda |
| 4 | P4-08 | L-INTEGRATION | Integrator | `composer.json`, `composer.lock` | P4-02 | Slot Composer: `league/flysystem-aws-s3-v3`; satu perubahan per PR | Paket terpasang dan terlihat di `composer show`; adapter class tersedia; smoke `class_exists` + config disk `s3`; `composer validate` lulus; tidak ada update massal | `composer validate`; `composer show league/flysystem-aws-s3-v3`; `php -r "exit(class_exists('League\\Flysystem\\AwsS3V3\\AwsS3V3Adapter') ? 0 : 1);"`; `php artisan config:show filesystems` |
| 4 | P4-09 | L-SCHEMA | Backend Engineer | `app/Models/Menu.php`, `tests/Feature/Models/**` | P4-01/P2-11 | Terapkan `StorageUrl` pada URL accessor model `Menu` (image/logo/hero path); path disk logis, bukan `asset('storage/...')` | Accessor mengembalikan URL disk `media` per profil; tidak ada `asset('storage/`/`url('storage/` di model; local/S3 benar | `rg -n "asset\('storage/\|url\('storage/" app/Models` = 0; `vendor/bin/phpunit --filter=MenuStorageUrlTest` |
| 4 | P4-10 | L-CUSTOMER | Backend + Frontend | `app/Http/Controllers/Customer/CustomerPaymentController.php`, `tests/Feature/Customer/**` | P4-01 | Storage URL call site di `CustomerPaymentController` memakai `StorageUrl` setelah kontrak beku; `CustomerPaymentController` tetap L-CUSTOMER | Tidak ada `asset('storage/`/`url('storage/` di controller; URL benar per profile | `rg -n "asset\('storage/\|url\('storage/" app/Http/Controllers/Customer` = 0; `CustomerPaymentStorageTest` |
| 4 | P4-11 | L-STORAGE | Backend Engineer | `app/Console/Commands/PruneQrisProofs.php`, `tests/Feature/Storage/QrisPruneTest.php` | P4-03 | Command `qris:prune`: hapus file bukti QRIS >90 hari setelah order selesai; record pembayaran tetap; dry-run + batch; disk `private` per profil; test fake/local disk; smoke S3 nyata ditunda ke P6-04 | File lama terhapus; record pembayaran utuh; dry-run tanpa hapus; idempoten; test fake/local disk; tanpa dependency P4-08 | `php artisan qris:prune --dry-run`; `vendor/bin/phpunit --filter=QrisPruneTest` (fake/local disk) |
| 4 | P4-12 | L-FILAMENT | Filament Engineer | `app/Filament/Pages/DataminingSnapshotPage.php`, `tests/Feature/Admin/**` | P2-08/P4-04 | Android snapshot page read-only summary/tables dari payload v2; tanpa chart spec/gambar chart; tanpa run/export/import UI; data dari CLI snapshot | Snapshot tampil read-only; tanpa aksi run; tanpa chart spec/gambar chart; tanpa UI export/import | Test page; `FilamentRegistryTest`; cek tidak ada job terdispatch; assert tidak ada file chart |
| 4 | P4-13 | L-FILAMENT | Filament Engineer | `app/Filament/Widgets/**`, `app/Filament/Support/ChartPalette.php`, `app/Filament/Support/DataminingChartSpec.php` (baru), `tests/Feature/Admin/**` | P4-04 | Renderer kanonis 22 widget mining dari payload v2 (inventory exact di Appendix H): widget chart membaca `charts` (type/labels/datasets/options); widget tabel non-summary membaca `tables`; widget summary/stat/preprocessing membaca `summary`/`tables`; key `null` di-skip atau ditampilkan “tidak berlaku”, bukan `0`; summary tidak dipaksa ke bentuk chart-spec; widget prediksi membaca `summary.horizon_days`. `DataminingChartSpec` adalah helper spec kanonis, bukan adapter kompatibilitas v1. `all_items` 44-subplot default split per panel/series ≤20 series; bila split masih >256 KB/20 series render bounded summary/tabel; on-demand stream hanya bila keduanya gagal. Pertahankan `RawJs` number formatting/tooltip di widget renderer dan `ChartPalette::idNumberFormat()`; `options` payload JSON-safe. Tidak ada key alternatif; hanya kontrak v2. Tidak mengedit `app/Support/**` (termasuk `app/Support/DataminingSummary.php` milik P4-04). | widget chart mengonsumsi `charts`; widget tabel non-summary mengonsumsi `tables`; widget summary/stat/preprocessing mengonsumsi `summary`/`tables` dan tidak dipaksa chart-spec; 22 widget mining render dari payload v2 (inventory Appendix H); `DataminingWidgetRenderTest` (22 widget) dan `DataminingTableWidgetRenderTest` (7 non-chart: `AssociationSummaryWidget`, `KategorisasiMenuWidget`, `FrequentItemsWidget`, `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, `PredictionsPerDayWidget`, `PredictionBacktestWidget`) lulus; `DataminingPredictionHorizonTest` dengan fixture prediksi memastikan `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, dan `PredictionsPerDayWidget` membaca `summary.horizon_days`; `DataminingSummaryWidgetContractTest` (P4-04) menyediakan satu fixture per run type (association, clustering-menu, clustering-bahan-baku, prediction-menu, prediction-bahan-baku); `DataminingChartWidgetRenderTest` (chart widgets + `DataminingChartWidgetRenderTest::test_all_items_44_subplots_render_as_split_panels`), `DataminingSummaryWidgetRenderTest` (`DataminingRunStatsWidget`, `DataminingPreprocessingLogsWidget`, `ClusteringSummaryWidget`, `ClusteringBahanBakuSummaryWidget`, `DataminingBusinessSummaryWidget`, `DataminingBusinessNarrativeWidget`) dengan fixture per run type lulus dan memastikan key `null` di `DataminingRunStatsWidget` tidak dirender `0` (skip atau “tidak berlaku”); tidak ada PNG/SVG/base64/file chart; tidak ada edit `app/Support/**`; `rg` key kompatibilitas = 0 | `vendor/bin/phpunit --filter=DataminingChartSpecTest`; `vendor/bin/phpunit --filter=DataminingWidgetRenderTest`; `vendor/bin/phpunit --filter=DataminingTableWidgetRenderTest`; `vendor/bin/phpunit --filter=DataminingPredictionHorizonTest`; `vendor/bin/phpunit --filter=DataminingSummaryWidgetContractTest`; `vendor/bin/phpunit --filter=DataminingChartWidgetRenderTest`; `vendor/bin/phpunit --filter=DataminingSummaryWidgetRenderTest`; `rg -n "DataminingRunStatsWidget" tests/Feature/Admin`; review fixture per run type: key `null` tidak menjadi `0`; `rg -n "payload\[" app/Filament/Widgets` (review hanya `charts`/`tables`/`summary`); review tidak ada PNG/SVG/file chart dan tidak ada edit `app/Support/**` |
| 5 | P5-01 | L-VPS | DevOps | — (read-only spec; konten runbook ke L-DOCS) | P0-03 | Spec VPS min/rekomendasi, topologi NGINX+FPM, port, TLS host, UPS; tidak mengedit docs | Spec disetujui; tidak ada klaim terpasang; runbook langkah demi langkah diserahkan L-DOCS | Review dokumen; `docker compose config`; `bash -n scripts/*.sh` |
| 5 | P5-02 | L-VPS | DevOps | `docker-compose.yml`, `docker-compose.worker.yml`, `docker-compose.lite.yml`, `docker-compose.vps.yml` (baru) | P1-09/P3-04 | Compose VPS: app NGINX+FPM, worker, mining-worker, scheduler, datamining; volume `minepos-data:/data`; tanpa pgsql | `docker compose config` exit 0; service sehat; volume persist; DB path `/data/database.sqlite` | `docker compose config`; `docker compose --profile prod up -d`; `docker compose ps` |
| 5 | P5-03 | L-VPS | DevOps | `Dockerfile`, `docker/nginx/**` | P1-01 | Image VPS tetap NGINX+PHP-FPM; hapus pgsql/mysql; healthcheck `/up`; user non-root | Build <5 menit; `php -m` tanpa pdo_pgsql/pdo_mysql; healthcheck lulus | `docker build -t minepos:vps .`; `docker run --rm minepos:vps php -m`; `curl /up` |
| 5 | P5-04 | L-VPS | DevOps + Security | `docker-compose.vps.yml` (host TLS diuji di host; `docker/host/Caddyfile` atau NGINX/Certbot) | P5-02 | TLS host-level, security headers, trusted proxies, HTTPS-only; **tidak** mengedit `Caddyfile` root (itu app config Vercel) | HTTP redirect HTTPS; cookie secure; `/up` 200; TLS A grade | `curl -I https://...`; `openssl s_client`; test cookie |
| 5 | P5-05 | L-VPS | DevOps | `docker-compose.vps.yml` | P5-02/P3-12 | Service worker `default,exports`, mining-worker `datamining`, scheduler `schedule:work`; retry/timeout; scheduler hanya menjalankan jadwal P3-12, termasuk `backup:verify` dari P5-09; tanpa `schedule:run` ganda | `schedule:list` memuat enam entri P3-12 termasuk `backup:verify` (P5-09); worker mengonsumsi job | `docker compose exec scheduler php artisan schedule:list`; `queue:work --stop-when-empty` |
| 5 | P5-06 | L-VPS | DevOps + QA | `scripts/backup-sqlite.sh`, `scripts/restore-sqlite.sh`, `tests/Feature/Vps/**` | P5-02 | Backup harian `.backup`/`VACUUM INTO`, checksum, offsite; restore drill dengan row count + `integrity_check` + `foreign_key_check`; verifikasi backup berulang diserahkan ke P5-09 | Checksum benar; restore ke DB baru `/tmp/restore.sqlite`; row count cocok; integrity/FK ok; RPO/RTO tercatat; `backup:verify` (P5-09) diuji setelah task ini | `SQLITE_DB_PATH=/data/database.sqlite ./scripts/backup-sqlite.sh`; `./scripts/restore-sqlite.sh ... /tmp/restore.sqlite`; `PRAGMA integrity_check; PRAGMA foreign_key_check;`; command `backup:verify` P5-09 smoke setelah P5-06 |
| 5 | P5-07 | L-VPS | DevOps | `docker/monitoring/**`, `tests/Feature/Vps/**` | P5-02 | Monitoring health, disk, WAL, `SQLITE_BUSY`, queue backlog, backup age; tidak mengedit app/docs | Alert punya ambang dan aksi; tidak ada alert tanpa runbook | Review; `php artisan db:doctor`; simulasi WAL besar |
| 5 | P5-08 | L-VPS | DevOps + QA | `scripts/deploy-vps.sh`, `scripts/rollback-vps.sh`, `tests/Feature/Vps/**` | P5-03/P5-06 | Deploy/rollback: image digest, backup pra-migrate, smoke, rollback | Deploy dari host bersih lulus; rollback image+snapshot lulus; downtime dicatat | `bash scripts/deploy-vps.sh`; `bash scripts/rollback-vps.sh`; smoke `curl` |
| 5 | P5-09 | L-VPS | DevOps | `app/Console/Commands/BackupVerify.php`, `scripts/backup-verify.sh`, `tests/Feature/Vps/BackupVerifyTest.php` | P5-06 | Command/script `backup:verify`: verifikasi backup terbaru (checksum, ukuran >0, `integrity_check`, `foreign_key_check`, umur backup) tanpa menimpa DB aktif; exit non-zero + alert | Backup baik exit 0; backup rusak/terlalu tua exit 1; tidak mengubah DB produksi | `php artisan backup:verify --path=<backup>`; `bash scripts/backup-verify.sh <backup>`; `vendor/bin/phpunit --filter=BackupVerifyTest` |
| 6 | P6-01 | L-VERCEL | DevOps | `Dockerfile.vercel`, `tests/Feature/Vercel/**` | P1-10/P1-14 | Image Vercel: hapus pgsql/mysql; pasang **candidate B** `tursodatabase/turso-driver-laravel` native extension jika spike GO (candidate A tidak dipakai); pin versi; healthcheck; hapus ENV default `SESSION_DRIVER=database`/`CACHE_STORE=database`/`FILESYSTEM_DISK=local` | Build sukses; `php -m` memuat `libsql`; image tanpa driver mati; ENV default tidak memaksa session/cache DB/local disk | `docker build -f Dockerfile.vercel .`; `docker run --rm ... php -m`; `composer check-platform-reqs` |
| 6 | P6-02 | L-VERCEL | DB + Backend | `.env.vercel.example`, `Dockerfile.vercel`, `tests/Feature/Vercel/**` | P1-13/P3-10/P6-01 | Env Vercel: libSQL, cookie session, array cache, queue database, `rate_limits`, disk S3/R2; smoke assertion `config('session.driver')`, `config('cache.default')`, default disk | 23 create-only migration + additive; session bertahan; rate limit 429 konsisten; tidak ada session/cache database; default disk S3 | `php artisan migrate --force`; `VercelConfigTest`; smoke Livewire; assert config |
| 6 | P6-03 | L-VERCEL | DevOps | `tests/Feature/Vercel/**` (runbook content ke L-DOCS) | P6-02 | Runbook Turso: database, token, region, branch/PITR, rotasi, kuota; tidak mengedit docs | Runbook diverifikasi atau `[PERLU VERIFIKASI: DevOps, G6]`; tidak ada token di repo; konten diserahkan L-DOCS | `turso db show`; `turso db shell ... ".tables"`; secret scan |
| 6 | P6-04 | L-VERCEL | DevOps + Backend | `.env.vercel.example`, `Dockerfile.vercel`, `tests/Feature/Vercel/**` | P4-02/P4-08 | R2/S3 hanya untuk media/private/exports; tanpa disk `datamining`/object storage chart; signed URL; lifecycle; **tidak** mengedit `config/filesystems.php` | Upload bertahan setelah redeploy; export dapat diunduh; tanpa file lokal; tidak ada bucket/disk chart; Blob tidak dipakai | Smoke upload media/private/exports; `curl` signed URL; redeploy lalu cek file; `rg -n "datamining.*disk\|disk.*datamining" .env.vercel.example tests/Feature/Vercel` = 0 |
| 6 | P6-05 | L-VERCEL | DevOps | `vercel.json`, `tests/Feature/Vercel/**` | P6-02/P6-04 | Daemon `worker` queue `default,exports,datamining` + **binding `mining`/`DATAMINING_URL`**; `scheduler`; Pro default dua daemon; Hobby pilot **satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work` ≤9 hari** (dua 2 GiB ~4,4 hari); production-only test atau local Docker; validasi shared root/Dockerfile dan bentuk binding | Job dieksekusi di luar request; tidak ada `QUEUE_CONNECTION=sync`; retry terlihat; binding `DATAMINING_URL` ada di worker; Hobby 420 GB-hours + 5 CPU-hours dipahami; `vercel build`/shared root valid atau gap dicatat | Review `vercel.json`; `vercel build`; production daemon log atau Docker daemon; kirim job; cek `jobs`/`failed_jobs`; cek `DATAMINING_URL`; `[PERLU VERIFIKASI: DevOps, G6]` |
| 6 | P6-06 | L-VERCEL | DevOps | `vercel.json`, `tests/Feature/Vercel/**` | P3-11/P6-02 | Daemon `scheduler` `schedule:work`; cron harian fallback; cleanup + reservation release; **tidak** mengedit `routes/api.php` | Cron/daemon hanya production; endpoint menolak tanpa secret; tidak ada duplicate run | `vercel crons ls`; `curl` tanpa secret = 401; cek log |
| 6 | P6-07 | L-VERCEL | DevOps | `vercel.json`, `Caddyfile`, `Dockerfile.vercel`, `tests/Feature/Vercel/**` | P6-01/P6-05/P6-06 | `vercel.json`: web+mining, daemons, **worker binding `mining`/`DATAMINING_URL`**, region `sin1`, rewrites; validasi shared `root: "."`/Dockerfile; `Caddyfile` hanya app config Vercel | `vercel build` sukses; config tervalidasi; binding mining ada; region/plan Q2/Q4; gap shared root/binding dicatat `[PERLU VERIFIKASI: DevOps, G6]` | `vercel build`; `vercel deploy --prebuilt`; review `vercel.json`; cek binding/env |
| 6 | P6-08 | L-VERCEL | QA + DevOps | `tests/Feature/Vercel/**` | P6-07 | Smoke Vercel: login, order, upload, export, mining, daemon/cron; config session/cache/disk; cold start; rollback | Semua smoke lulus atau gap dicatat; `config('session.driver')=cookie`, `config('cache.default')=array`, default disk S3; rollback deployment lulus; latency Turso dicatat | `curl /up`; `VercelConfigTest`; Playwright smoke; `vercel rollback`; `vercel inspect` |
| 6 | P6-09 | L-VERCEL | DevOps | `.env.vercel.example`, `tests/Feature/Vercel/**` | P6-02/P9-03 | Template env/secret Vercel (split P9-03): daftar key, rotasi, tanpa nilai asli | Semua key Appendix A ada; tidak ada secret; cookie/array/s3 konsisten | `gitleaks detect`; review env template; `VercelEnvTest` |
| 7 | P7-00 | L-INTEGRATION | Integrator | `composer.json`, `composer.lock` | P7-01 | Slot Composer NativePHP: `nativephp/mobile` **4.9.0** (pin ≥4.6.1) + `nativephp/mobile-ui` (0.11.x yang kompatibel dengan mobile ^4.9; exact `[PERLU VERIFIKASI: Android, P7-00]`); ICU-enabled binary dicatat untuk P7-02; satu perubahan per PR | Kedua paket terpasang; `nativephp/mobile` ≥4.6.1; `mobile-ui` tersedia/kompatibel; `composer validate` lulus; tidak ada perubahan lain | `composer validate`; `composer show nativephp/mobile nativephp/mobile-ui` (segera setelah require/install) |
| 7 | P7-01 | L-ANDROID | Android + Security | `tests/Feature/Android/**` | G3/P1-11 | **Preflight/security gate**: verifikasi `nativephp/mobile` 4.9.0 (pin ≥4.6.1), binary manifest 4.2.2 → PHP 8.4.28, checksum manifest, output `native:install`, `php -v` artefak, **ICU-enabled binary**, `nativephp/mobile-ui` version/kompatibilitas registry, Android 13+ device; **tidak build APK** dan **tidak** menjalankan `composer show` seolah terpasang; boleh baca docs/registry | Evidence lengkap dan artefak ≥4.6.1/≥8.4.27; jika tidak, gate FAIL dan Android diblokir; Android 10–12 tidak diklaim | Docs resmi/registry; evidence; security review |
| 7 | P7-02 | L-ANDROID | Android Engineer | `config/nativephp.php`, `app/Providers/NativeAppServiceProvider.php`, `nativephp/**`, `tests/Feature/Android/**` | P7-00/P7-01 | Install NativePHP v4 + **`nativephp/mobile-ui` plugin/WebView renderer**, `native:install` dengan **ICU-enabled binary**, `native:run`; minta L-FE-TOOL menerapkan Inertia 3 `http: axiosAdapter()` di `resources/js/app.jsx` dan plugin `nativephpMobile()` di `vite.config` lewat shared-file contract; first WebView/Inertia 3 smoke; `composer require` lewat P7-00 | App boot di Android 13+; halaman kasir tampil; navigasi Inertia jalan; WebView renderer mobile-ui terdaftar; `axiosAdapter()`/Vite plugin aktif dan diverifikasi; tanpa error bridge | `php artisan native:install`; `npm run build -- --mode=android`; `php artisan native:run android`; cek plugin/WebView; `rg -n "axiosAdapter\|nativephpMobile" resources/js/app.jsx vite.config.*`; `[PERLU VERIFIKASI: Android, P7-02]` |
| 7 | P7-03 | L-ANDROID | Android Engineer | `config/nativephp.php`, `app/Support/Android*`, `nativephp/**`, `tests/Feature/Android/**` | P1-13/P3-05/P7-02 | SQLite lokal, path DB, auto-login owner (kontrak P3-05), terminal `T01`, seed produksi lokal; **tidak** mengedit `config/database.php`/`AndroidOwnerLogin.php`; target perangkat Android 13+ | DB dibuat first boot; auto-login; tanpa login page; terminal tercatat; device API 33+ | `adb shell run-as <pkg> ls databases`; test auto-login; `php artisan migrate --force` |
| 7 | P7-04 | L-ANDROID | Backend Engineer | `tests/Feature/Android/**`, `nativephp/**` | P3-04/P3-06/P7-03 | Verifikasi/build cut list Android: customer web/API, QRIS proof, receipt, printing, mining run, user/QR table; **tidak** mengedit `routes/*.php`, `Capability.php`, `AdminPanelProvider.php` | Semua route cut 404; tanpa tautan mati; whitelist termuat | Test route; `adb shell am start` deep link; UI smoke |
| 7 | P7-05 | L-ANDROID | Android + QA | `tests/Feature/Android/**`, `nativephp/**` | P7-03 | Performance gate tablet **Android 13+ (API 33+)**/4 GB: cold start, dashboard, order, RAM, APK, ANR; `app/Filament/**` read-only | Ambang §7.3 terpenuhi atau fallback `admin-lite`; hasil perangkat fisik Android 13+ | `adb shell dumpsys meminfo`; `adb shell am start -W`; macrobenchmark/manual |
| 7 | P7-06 | L-ANDROID | Android Engineer | `tests/Feature/Android/**`, `nativephp/**` | P4-03 | Verifikasi eksplisit bundle tidak memuat `gd`/`imagick`/`exif`; scan boot/panel path untuk `Intervention\Image`; disable image processing; QR SVG; placeholder; jika ada path yang memanggil image, aktifkan `admin-lite`; **tidak** mengedit `MenuImageService`/`CafeProfileService` | `php -m` mengonfirmasi ketiadaan gd/imagick/exif; upload/resize tidak dipanggil; QR tetap tampil; tanpa fatal; tidak ada boot/panel path image | `php -m` di app; `rg -n "Intervention" app`; test render QR; cek log; `[PERLU VERIFIKASI: Android, G7]` |
| 7 | P7-07 | L-ANDROID | Backend Engineer | `nativephp/**`, `tests/Feature/Android/**` | P2-08/P7-03 | Backup/export Android-side saja (DB + payload v2 `summary`/`tables`/`charts` spec); tanpa file gambar chart; tanpa UI import; import VPS CLI; enkripsi `age`/`gpg` atau platform-equivalent, key di luar perangkat, restore test | Export menghasilkan manifest + checksum; tidak ada file PNG/SVG/chart; backup terenkripsi; restore test lulus; UI tidak tersedia | `php artisan offline:export`; `age`/`gpg` encrypt/decrypt; `adb pull`; verifikasi checksum; `rg -n "\.png\|\.svg" <export-dir>` = 0 |
| 7 | P7-08 | L-ANDROID | Android Engineer | `nativephp/**`, `tests/Feature/Android/**` | P7-04/P7-05/P7-06/P7-07 | APK release: signing, versionCode, 16 KB alignment, install perangkat | `zipalign` sukses; ELF align; install/upgrade lulus; tanpa crash 10 run | `zipalign -c -P 16 -v 4 app-release.apk`; `check_elf_alignment.sh`; `adb install -r` |
| 7 | P7-09 | L-ANDROID | Security + Tech Lead | `tests/Feature/Android/**` (konten sign-off ke L-DOCS) | P7-08 | Risk acceptance no-login: OS/DPC lock, no customer API, DB unencrypted, APP_KEY lokal/non-secret, backup, lost device; tidak mengedit docs | Sign-off; user paham konsekuensi; logout bukan security boundary; tidak ada klaim secure | Review dokumen; checklist sign-off; uji device lock |
| 8 | P8-01 | L-FE-TOOL | Frontend Engineer | `package.json`, `package-lock.json`, `tsconfig*.json`, `vite.config.*`, `eslint.config.js`, `resources/js/types/**`, `resources/views/app.blade.php`, `tests/js/setup.ts`, `vitest.config.ts` | G0 | Toolchain TS: typescript, tsconfig strict, script typecheck, allowJs awal, alias, tipe Ziggy/Inertia | `npm run typecheck` ada; `tsc` lulus file TS awal; build tetap jalan | `npm install`; `npm run typecheck`; `npm run build` |
| 8 | P8-02 | L-FE-SHARED | Frontend Engineer | `resources/js/lib/**`, `resources/js/Hooks/**`, `resources/js/theme.*`, `resources/js/helpers.*` | P8-01/P3-02 | Shared lib/theme/hooks; kontrak props backend | tsc scope 0; unit lib lulus; tidak ada `any` baru | `npm run typecheck`; `npm run test:unit`; review `HandleInertiaRequests` |
| 8 | P8-03 | L-FE-SHARED | Frontend Engineer | `resources/js/Components/**`, `resources/js/Layouts/**` | P8-02 | DS primitives/common/layouts ke TSX; props typed | RTL primitives; 0 `any`; layout render | `npm run typecheck`; `npm run test:unit`; Playwright layout smoke |
| 8 | P8-04 | L-CASHIER | Frontend Engineer | `resources/js/features/cashier/**` | P8-03/P8-11 | Cashier features ke TSX; tanpa `Pages/**` dan tanpa `app.*` | 0 `.jsx` di cashier; Playwright smoke kasir; visual sama | `npm run typecheck`; `rg --files resources/js/features/cashier -g '*.jsx'` = 0; Playwright |
| 8 | P8-05 | L-CUSTOMER | Frontend Engineer | `resources/js/features/customer/**` | P8-03/P8-11 | Customer features ke TSX; tanpa `Pages/**`, tanpa `customer.css` (P8-14) | 0 `.jsx` customer; E2E identitas/menu/cart/payment | `npm run typecheck`; `rg --files resources/js/features/customer -g '*.jsx'` = 0; Playwright |
| 8 | P8-06 | L-FE-TOOL | Frontend Engineer | `resources/js/Pages/**`, `resources/js/app.*`, `resources/js/bootstrap.*`, `resources/views/app.blade.php`, `components.json`, `tsconfig.json`, `vite.config.*` | P8-04/P8-05/P8-15 | Shims/entry/cutover atomik; Auth/Errors shell; set `allowJs:false` + glob/resolver `.tsx` only setelah shim dikonversi; **feature lanes tidak mengedit `Pages/**`/`app.*`** | Login/receipt/error E2E; entry `.tsx`; `allowJs:false`; 0 shim `.jsx` tersisa; `npm run typecheck` 0; build | `npm run typecheck`; `npm run build`; Playwright login/receipt/error |
| 8 | P8-07 | L-INTEGRATION | Integrator + QA | — (read-only) | P8-06 | Verifikasi akhir TS sweep: jalankan `rg` untuk `.js/.jsx`, `: any`, `@ts-ignore`, dan `npm run typecheck`; laporkan sisa per lane; **tidak mengedit file aplikasi** | Laporan sisa per lane (L-FE-SHARED/L-CASHIER/L-CUSTOMER/L-FE-TOOL) dari `rg` `.js/.jsx`, `: any`, `@ts-ignore`, dan `npm run typecheck`; 0 file aplikasi berubah; jika ada sisa, buka task cleanup per lane, bukan edit langsung | `rg --files resources/js -g '*.js' -g '*.jsx'`; `rg -n ": any" resources/js`; `rg -n "@ts-ignore" resources/js`; `npm run typecheck`; simpan output di `.omo/evidence/P8-07/` |
| 8 | P8-08 | L-FE-TOOL | Frontend Engineer + QA | `vitest.config.ts`, `tests/js/**`, `package.json` | P8-03/P8-07 | Vitest + RTL harness untuk cart, pembayaran, format uang, guard UI; tes komponen dimiliki lane fitur | Test unit jalan di CI; komponen kritis punya test; tanpa snapshot rapuh | `npm run test:unit`; `npm run test:unit -- --coverage` |
| 8 | P8-09 | L-QA | QA Engineer | `playwright.config.ts`, `tests/playwright/**`, `.github/workflows/ci.yml` | P8-04/P8-05/P8-06 | Playwright: 6 spec lama + cutover + visual; CI | 6 spec masuk CI; spec baru lulus; screenshot diff terdeteksi | `npx playwright test`; CI artifact; review diff |
| 8 | P8-10 | L-CSS | Frontend Engineer | `resources/css/system/tokens.css`, `resources/css/system/primitives.css`, `resources/css/system/typography.css`, `resources/css/app.css` | G0 | Audit token; pindahkan 6 hex primitives; stylelint config; hapus app.css/Tailwind non-Filament; tanpa customer/cashier | 0 hex luar token/Filament; stylelint 0; Filament theme tidak berubah | `npm run stylelint`; `rg -n "#[0-9a-fA-F]{3,8}" resources/css`; visual review |
| 8 | P8-11 | L-CSS | Frontend Engineer | `resources/css/index.css` (baru), `resources/css/system/base.css` (baru), `resources/css/app.css` | P8-10 | Base/index split untuk `app.tsx`; `@layer tokens, base, primitives, layout, components, utilities`; tanpa `customer.css`/`cashier*.css` | `index.css` menjadi entry; app.css/Tailwind non-Filament hilang; stylelint 0 | `npm run stylelint`; `npm run build`; review import graph |
| 8 | P8-12 | L-QA | QA Engineer + Frontend | `tests/playwright/**`, `playwright.config.ts` | P8-09/P8-13/P8-14 | Visual regression 8 halaman × 4 breakpoint; budget CSS; tanpa `package.json`/docs | Diff ≤1%; budget CSS ≤120 KB gzip total; axe critical 0 | `npx playwright test`; manifest build; axe report |
| 8 | P8-13 | L-CASHIER | Frontend Engineer | `resources/css/cashier*.css`, `resources/js/features/cashier/**/*.css` | P8-11 | Pecah cashier menjadi **10 file ≤400 baris** (kapasitas 4.000 untuk 3.758 baris); hapus Tailwind/inline | Tidak ada file cashier >400 baris; 0 inline struktural; visual sama | `wc -l` file cashier; `rg -n "style={{" resources/js/features/cashier`; Playwright screenshot |
| 8 | P8-14 | L-CUSTOMER | Frontend Engineer | `resources/css/system/customer.css`, `resources/js/features/customer/**/*.css` | P8-11 | Pecah customer menjadi **8 file ≤400 baris** (2.335 baris ≈292/file); hanya L-CUSTOMER | Tidak ada file customer >400 baris; 0 inline struktural; visual sama | `wc -l` file customer; `rg -n "style={{" resources/js/features/customer`; Playwright screenshot |
| 8 | P8-15 | L-CUSTOMER | Frontend Engineer | `resources/js/features/receipt/**` | P8-03 | Receipt feature ke TSX; bukan `Pages/**`/`app.*` | 0 `.jsx` receipt; E2E struk tetap hijau | `npm run typecheck`; `rg --files resources/js/features/receipt -g '*.jsx'` = 0; Playwright receipt |
| 9 | P9-01 | L-DOCS | Tech Writer | `docs/**`, `README.md`, `CLAUDE.md`, `CHANGELOG.md` | G3/G4 | Rewrite map §14.8 dieksekusi; docs index; status live jujur; koreksi klaim **Vercel Blob S3-compatible** di `docs/deployment/tidb-vercel.md` dan `.env.vercel.example` (perubahan env template diterapkan L-VERCEL lewat request) | Tidak ada dua dokumen bertentangan; path/perintah valid; 0 klaim driver lama; 0 klaim Blob S3-compatible di dua file | `bash tools/check-docs.sh`; link check; grep versi/driver lama; `rg -n "Blob.*S3\|S3.*Blob" docs/deployment/tidb-vercel.md .env.vercel.example` = 0 |
| 9 | P9-02 | L-AUTH | Security + Backend | `app/Services/Auth/**`, `app/Http/Controllers/Auth/**`, `app/Http/Middleware/EnsureIdempotent.php`, `tests/Feature/Auth/**`, `tests/Feature/Security/**` | P2-04 | Expiry recovery, admin recovery, konsumsi `audit_events`, rate limit seragam, idempotency keys, layer refactor; **tanpa migrasi `audit_events`** dan tanpa edit model (cast/accessor `User`/`PasswordRecoveryCode` lewat L-SCHEMA) | Kode kedaluwarsa ditolak; admin recovery jalan; audit DB; 422/409 konsisten | `RecoveryCodeExpiryTest`, `AdminRecoveryTest`, `RateLimitTest`, `IdempotencyTest`; query `audit_events` |
| 9 | P9-03 | L-AUTH | Security Engineer | `config/session.php`, `tests/Feature/Security/**` | P3-10/P9-02 | Cookie secure/encrypt, `APP_KEY` rotation, session lifetime; trusted-proxy diverifikasi lewat kontrak L-PROFILE (bukan edit `bootstrap/app.php`); **tanpa** `.env.example`, `.env.vercel.example`, docs | Cookie produksi secure+encrypted; sesi invalid setelah reset; tidak ada secret repo | `gitleaks detect`; `SessionSecurityTest`; review config |
| 9 | P9-04 | L-DOCS | Security + Tech Lead | `docs/security/**` | P7-09/P9-02 | Threat model per profile, no-login risk, PII/retention, lost-device runbook | Risiko diterima/ditolak eksplisit; retensi §3.3; tidak ada klaim enkripsi SQLite | Review; sign-off checklist; `PRAGMA` bukti tidak terenkripsi |
| 9 | P9-05 | L-QA | Tech Writer + QA | `tools/check-docs.sh`, `.github/workflows/ci.yml` | P9-01 | CI docs: link, path, env key, stale version/profile guard; L-DOCS menyediakan konten | CI gagal pada link mati/path tidak ada/klaim lama | `bash tools/check-docs.sh`; CI run |
| 9 | P9-06 | L-DOCS | Security + Tech Lead | `docs/security/secrets.md` | P6-09/P9-03 | Dokumen secret matrix (split P9-03): env, rotasi, least privilege, insiden | Semua key Appendix A terdokumentasi; tidak ada nilai secret | `gitleaks detect`; review dokumen |
| 10 | P10-01 | L-QA | QA Engineer | `.github/workflows/ci.yml`, `phpunit*.xml` | P5-08/P6-08/P7-09 (atau G4/G6/G7) | Matriks penuh: PHP 8.4/8.5 SQLite, memory, Python, Node, Playwright, Turso manual; **bukan G8** | Semua job wajib hijau; Turso hanya dengan secret; tanpa job pgsql | CI run; `gh run watch`; artifact |
| 10 | P10-02 | L-QA | QA Engineer | `tests/playwright/**`, `playwright.config.ts` | P5-08/P6-08 | E2E VPS/Vercel: login, order, cash, QRIS, piutang, export, mining snapshot; Android manual smoke | Semua alur kritis lulus di environment target; Android checklist manual | `npx playwright test`; `adb` smoke; evidence |
| 10 | P10-03 | L-QA | Performance Engineer | `k6/**` | P5-08/P6-08 | Load test: 100 order/hari, burst 10 concurrent, SQLite busy, Turso latency, payload | p95 sesuai §18.2; tanpa `SQLITE_BUSY` tak tertangani; error <0,1% | `k6 run k6/...`; `php artisan db:doctor`; log |
| 10 | P10-04 | L-QA | Security Engineer + Tech Lead | — (read-only audit; evidence only) | P9-01/P9-02/P9-05 | Audit dependency, secret scan, SAST, route exposure, APK scan, release sign-off; **tanpa edit `composer.lock`/`package-lock.json`/docs** | Tidak ada high/critical tanpa waiver; Android API 404; secret 0; sign-off lengkap | `composer audit`; `npm audit`; `gitleaks`; `semgrep`; `apksigner verify` |
| 10 | P10-05 | L-INTEGRATION | Tech Lead + QA | — (read-only acceptance) | P10-01/P10-02/P10-03/P10-04 | Release acceptance checklist; feeds G8 | Checklist lengkap; waiver/tanda tangan; G8 dapat dieksekusi | Review checklist; evidence index |
| 11 | P11-01 | L-INTEGRATION | Tech Lead + QA | — (read-only audit; evidence only) | P10-05 | Audit arsitektur/metrik: ukuran controller/service/model/Filament, DB call di controller, inline validation, service locator, duplikasi, policy hilang, god class; hotspot ranked severity P0/P1/P2; tanpa edit | Metrik reproducible; hotspot P0/P1/P2 terdokumentasi; 0 file app berubah; P2 punya catatan | `rg -n "DB::" app/Http/Controllers`; `rg -n "app\\(" app/Http/Controllers`; `find app -name '*.php' -exec wc -l {} +`; `rg -n "validate\\(" app/Http/Controllers`; review; `.omo/evidence/P11-01/` |
| 11 | P11-02 | L-DB (hotspot owner) | Backend Engineer | — (hotspot files assigned after P11-01; lane mengikuti owner file; default L-DB/backend) | P11-01 | Refactor top 5 hotspot P0/P1 menjadi Action/Service/DTO/Query/Policy; file-disjoint; tidak ada double ownership; no behavior change kecuali covered tests | Top 5 hotspot turun; diff hanya file hotspot; tests existing lulus; P2 tersisa terdokumentasi; owner file benar | Per-hotspot test; PHPStan target; `git diff --stat`; review ownership; `LayerBoundaryTest` P11-03 |
| 11 | P11-03 | L-QA | QA Engineer | `tests/Quality/**`, `.github/workflows/ci.yml` | P11-01/P11-02 | Architecture tests: `LayerBoundaryTest` (no DB in controllers, no business logic in Filament, no `app()` in controllers, no `env()` outside config), transaction boundaries | Test gagal pada pelanggaran; lulus setelah refactor; tidak ada pengecualian tanpa waiver | `vendor/bin/phpunit --filter=LayerBoundaryTest`; review rules; `.omo/evidence/P11-03/` |
| 11 | P11-04 | L-QA | QA Engineer | — (read-only audit; evidence only) | P10-05/P11-01 | Test-quality audit: runtime, slow/flaky/duplicate tests, weak assertions, legacy/v1 tests, critical path coverage, test data isolation | Laporan audit lengkap; slow/flaky/duplikat/weak assertion terdaftar; critical path gap terdaftar; tanpa ubah test/app | `php artisan test --log-junit .omo/evidence/P11-04/junit.xml`; parsing durasi; review test; `.omo/evidence/P11-04/` |
| 11 | P11-05 | L-QA | QA Engineer + Frontend | `tests/Quality/**`, `.github/workflows/ci.yml`, `phpunit*.xml` | P11-03/P11-04 | Coverage gate backend critical path + frontend lib/store/DS; definisikan threshold dan missing tests; threshold frontend diterapkan lewat L-FE-TOOL | Backend critical path ≥80%; frontend lib/store ≥90%, DS ≥80%, total ≥60%; missing test list ditutup/waived; CI gate aktif | `php artisan test --coverage`; `npm run test:unit -- --coverage`; CI coverage artifact |
| 11 | P11-06 | L-QA | QA Engineer | `.github/workflows/ci.yml`, `tests/Quality/**` | P11-04 | Test runtime budget + fix slow/hanging tests: full PHP suite ≤15 menit, tidak ada test >60 detik tanpa waiver; `SeedCorrectnessTest` ≤4 menit lewat owner request L-SCHEMA; no flaky di required jobs | Budget tercatat; `SeedCorrectnessTest` ≤4 menit; 0 flaky dalam 3 CI berturut; required jobs tidak menggantung | CI timing/JUnit; `php artisan test --log-junit`; 3 run CI; review |
| 11 | P11-07 | L-DOCS | Tech Writer + Tech Lead | `docs/**`, `README.md`, `CLAUDE.md`, `CHANGELOG.md` | P11-01/P11-02/P11-03/P11-04/P11-05/P11-06 | ADR/arsitektur docs final: layering, profiles, DB, frontend, test strategy; update docs index | ADR accepted; docs index owner/status/`last_verified`; link/path valid; tidak ada klaim audit PASS tanpa evidence | `bash tools/check-docs.sh`; markdownlint; link check; review ADR |

### 15.5 Gate definitions G0–G9

Satu tabel gate dipakai di seluruh plan. Alias lama dipetakan ke gate baru; tidak ada gate “P6-02”.

| Gate | Alias | Entry criteria | Exit criteria | Evidence | Jika gagal | Owner |
|---|---|---|---|---|---|---|
| G0 | Baseline | Branch bersih; manifest tersedia | Kontrak profile/DB/lock disetujui; baseline test dan ukuran payload tercatat; risk register awal | Manifest, test report, kontrak, lock map | Semua fase berhenti; jangan mulai P1 | Tech Lead |
| G1 | G-DB-01, G-TURSO-01 | G0; config SQLite-only; spike Turso siap | Tes SQLite file hijau; `DbDialect` unknown gagal; transaksi/retry terbukti; driver Turso dipilih; PHP 8.4/8.5 lock resolve; CI SQLite-first | Test report, ADR driver, concurrency evidence, composer validate | Vercel dan schema lanjut ditahan | DB Engineer |
| G2 | Schema/migrations | G1; audit 23 create-only selesai | `migrate:fresh`/rollback/re-run lulus dengan 23 create-only + additive schema migrations; 3 legacy data migration dihapus/diarsipkan; **0 legacy data migration / 0 data-writing migration**; seeder aman + seed correctness (batch code/MinePOS/menu unit); export/import dry-run lulus; `public_id` nullable/index, command code release B `public_ids:backfill`/`public_ids:verify` sebelum backfill, backfill/verify, unique-index migration release C setelah verify, NULL count 0 sebelum unique index, guard abort NULL > 0 dan tidak menandai migration run, migration idempoten re-run + `down()` drops 14 unique index + tests, rate_limits/audit/idempotency additive lulus | Migration log, seed test, manifest round-trip | VPS/Vercel tidak boleh migrate | DB Engineer |
| G3 | Profile/capability | G2; capability matrix §8.2 beku | Android `/api/pesanan*` 404; Filament whitelist; auto-login test; `profile:check` lulus 3 profil | Route test, registry test, profile check | Fase 5/6/7 ditahan | Backend Lead |
| G4 | Storage/mining | G1/G2; storage dan payload plan | Tidak ada hardcode storage; S3/R2 adapter lulus fake test; payload v2-only (`payload_schema_version` 2; payload lama tidak didukung), `summary`/`tables`/`charts` <256 KB; hard row <1 MiB; `options` chart JSON-safe; chart sebagai spec di payload, tanpa file gambar; `all_items` 44-subplot default split ≤20 series (bounded summary/tabel bila perlu); widget chart + summary/stat mining merender spec melalui P4-13; Python stateless handoff diputuskan | Test storage, SQL size, ADR mining, pytest, `DataminingChartSpecTest`, widget render P4-13 (chart + summary/stat), `DataminingSummaryTest` | Vercel mining dan Android snapshot ditahan | Backend Lead |
| G5 | G-VPS-01 | G3; host VPS atau environment setara tersedia | Compose VPS lulus; app+worker+scheduler sehat; backup/restore drill dengan row count + `integrity_check` + `foreign_key_check`; rollback image; host TLS | Compose ps, backup checksum, restore row count/integrity, deploy log | VPS rilis ditahan; status `UNVERIFIED LIVE` | DevOps |
| G6 | G-VER-01 | G3; project Vercel + Turso + storage + plan Pro dipilih; G4 hanya untuk mining conditional | Deploy Vercel sukses; Daemon/cron mengonsumsi job; worker daemon punya binding `mining`/`DATAMINING_URL`; cookie session/array cache/S3 disk terbukti; upload/export bertahan; rollback deployment; Turso PITR/branch terbukti; mining hanya jika G4 lulus | `vercel inspect`, daemon/cron log, storage smoke, config assert, binding evidence, Turso evidence | Vercel rilis dan mining Vercel ditahan | DevOps |
| G7 | G-AND-01, G-AND-02, G-SEC-01 | G3/G4; perangkat **Android 13+ (API 33+)**/4 GB; **P7-01 preflight PASS**; APK dibangun oleh P7-02 lalu release build P7-08 | **APK hasil build diverifikasi**: PHP 8.4.28/artefak ≥8.4.27, 16 KB alignment, performance gate, cut list 404, no-login sign-off, mobile-ui/ICU/axiosAdapter | APK hash, zipalign, benchmark, route test, risk sign-off | Android rilis ditahan; VPS/Vercel tidak terpengaruh | Android Lead |
| G9 | G-QUAL-01 | P10-05 selesai; P11-01..P11-07 selesai | Tidak ada hotspot struktural P0/P1; P2 terdokumentasi/waived; PHPStan target, Pint/ESLint/TS strict, architecture tests lulus; full suite hijau dalam runtime budget; coverage threshold terpenuhi; tidak ada test legacy/fallback aktif; ADR/docs final | Audit report P11, CI run, coverage artifact, ADR index | G8 ditahan | Tech Lead + QA |
| G8 | G-FE-01, G-TEST-01 | **P10-01..P10-05 + G9 PASS**; G5/G6/G7 PASS atau waiver eksplisit; docs/security selesai | TS strict 0 error; 0 JS/JSX; Vitest/Playwright/CI hijau; docs source of truth; sign-off lengkap; rollback drill; P10-05 checklist | CI run, tsc log, Playwright report, docs check, G9 audit, checklist | Rilis penuh ditahan | Tech Lead + QA |

Gate tidak boleh “PASS sebagian” tanpa waiver tertulis (§15.9). Alias lama tidak boleh dipakai lagi di dokumen baru.

### 15.6 File ownership dan lock matrix

#### A. Exclusive globs (satu owner per file)

| Lane | Exclusive globs | Catatan |
|---|---|---|
| `L-DB` | `config/database.php`, `config/cache.php`, `config/queue.php`, `config/app.php`, `app/Support/DbDialect.php`, `app/Support/Quantity.php`, `app/Support/CodeGenerator.php`, `app/Console/Commands/DbDoctor.php`, `app/Console/Commands/OpsPrune.php`, `app/Support/DbHealth.php`, `tests/Feature/Concurrency/**`, `tests/Feature/Database/**`; derived: `app/Support/Database/**`, `app/Support/BusinessTime.php`, `.env.example`, `.env.testing` | Semua perubahan dialek/transaksi/DB env lewat sini; `config/session.php` bukan milik lane ini |
| `L-SCHEMA` | `database/migrations/**`, `database/migrations-archive/**`, `database/seeders/**`, `database/factories/**`, `app/Console/Commands/OfflineExport.php`, `app/Console/Commands/OfflineImport.php`, `app/Console/Commands/RebrandPersistedData.php`, `app/Console/Commands/NormalizeBatchCodes.php`, `app/Console/Commands/BackfillMenuUnits.php`, `app/Console/Commands/BackfillPublicIds.php`, `app/Console/Commands/VerifyPublicIds.php`, `app/Support/Manifest.php`, `app/Support/PublicId.php`, `app/Models/**` (Phase 2 onward, P2-11/P4-09), `tests/Feature/Migrations/**`, `tests/Feature/Offline/**`, `tests/Feature/Models/**`, `tools/check-migrations.sh`; derived: `app/Services/Stock/**`, `app/Services/InventoryService.php`, `app/Services/StockReconciliationService.php` | Hanya satu migration run pada satu waktu; `audit_events` schema hanya di sini; model `User`/`Menu`/`DataminingRun` didelegasikan ke lane ini lewat P2-11/P4-09; `PasswordRecoveryCode` mengikuti `app/Models/**`; P2-10/P2-11/P4-09 dijalankan serial di lane ini |
| `L-PROFILE` | `config/profiles.php`, `config/features.php`, `app/Profiles/**`, `app/Enums/Capability.php`, `app/Http/Middleware/EnsureProfileCapability.php`, `app/Http/Middleware/BlockAndroidCustomerSurface.php`, `routes/web.php`, `routes/api.php`, `routes/customer-web.php`, `routes/customer-api.php`, `routes/profiles/**`, `bootstrap/app.php` (**sole owner**), `tests/Feature/Profile/**`; derived: `routes/console.php`, `app/Providers/ProfileServiceProvider.php`, `app/Http/Middleware/VerifyCronSecret.php`, `app/Support/TerminalIdentity.php`, `app/Services/CashierHistoryService.php`, `app/Console/Commands/ProfileCheck.php` | Auth changes ke `bootstrap/app.php` lewat lane ini; route gate beku sampai G3 |
| `L-FILAMENT` | `app/Filament/**` (semua, termasuk widget mining), `app/Providers/Filament/**`, `resources/css/filament/**`, `tests/Feature/Admin/**` | Satu-satunya pemilik `app/Filament/**` dan `AdminPanelProvider`; L-MINING tidak memiliki file Filament; L-FILAMENT tidak mengedit `app/Support/**` (`DataminingSummary.php` milik P4-04/L-MINING) |
| `L-VPS` | `Dockerfile`, `docker-compose*.yml`, `docker/**` kecuali `docker/host/**` (host TLS), `scripts/backup-*`, `scripts/restore-*`, `scripts/deploy-vps.sh`, `scripts/rollback-vps.sh`, `app/Console/Commands/BackupVerify.php`, `tests/Feature/Vps/**`; derived: `docker/monitoring/**` | Docs tidak dimiliki lane ini; `docker/host/**` adalah konfigurasi host TLS di luar lock repo |
| `L-VERCEL` | `Dockerfile.vercel`, `vercel.json`, `.env.vercel.example`, `Caddyfile` (app config Vercel), `tests/Feature/Vercel/**` | Docs tidak dimiliki lane ini; `Caddyfile` root bukan TLS host VPS |
| `L-ANDROID` | `nativephp/**`, `config/nativephp.php`, `app/Providers/NativeAppServiceProvider.php`, `app/Support/Android*`, `tests/Feature/Android/**` | Docs tidak dimiliki lane ini; build APK adalah output eksklusif |
| `L-STORAGE` | `config/filesystems.php`, `app/Support/Storage*`, `app/Services/MenuImageService.php`, `app/Services/CafeProfileService.php`, `app/Actions/UploadQrisProofAction.php`, `app/Console/Commands/PruneQrisProofs.php`, `app/Services/ReportExportService.php`, `app/Jobs/GenerateReportExportJob.php`, `app/Http/Controllers/Admin/ExportDownloadController.php`, `app/Actions/ChooseQrisAction.php`, `tests/Feature/Storage/**` | URL publik dan signed URL satu pintu; `app/Models/Menu.php` didelegasikan ke L-SCHEMA (P4-09); `CustomerPaymentController` bukan milik lane ini |
| `L-MINING` | `datamining/**`, `app/Services/DataMiningRunner.php`, `app/Services/DataMiningFingerprint.php`, `app/Jobs/RunDataMiningJob.php`, `app/Support/Datamining*` (termasuk `app/Support/DataminingSummary.php`), `config/datamining.php`, `tests/Feature/Datamining/**`; derived: `app/Console/Commands/PruneDataminingRuns.php` | Tidak memiliki `app/Filament/**`; pipeline Python wajib parity test; `app/Models/DataminingRun.php` didelegasikan ke L-SCHEMA (P2-11) |
| `L-FE-TOOL` | `package.json`, `package-lock.json`, `tsconfig*.json`, `vite.config.*`, `eslint.config.js`, `.prettierrc*`, `components.json`, `resources/js/app.*`, `resources/js/bootstrap.*`, `resources/js/types/**`, `resources/js/Pages/**` (semua shim Inertia), `resources/views/app.blade.php`, `tests/js/**`, `vitest.config.ts` | Satu-satunya pemilik entry/shims/dependency JS; feature lane tidak mengedit `Pages/**`/`app.*`; `tests/js/**` termasuk harness P8-08 |
| `L-FE-SHARED` | `resources/js/Components/**`, `resources/js/Layouts/**`, `resources/js/Hooks/**`, `resources/js/lib/**`, `resources/js/helpers.*`, `resources/js/theme.*` | Tipe props dan komponen bersama; `types/**` milik L-FE-TOOL |
| `L-CASHIER` | `resources/js/features/cashier/**`, `resources/css/cashier*.css` (termasuk `cashier-mobile.css`) | Perubahan komponen shared lewat L-FE-SHARED |
| `L-CUSTOMER` | `resources/js/features/customer/**`, `resources/css/system/customer.css`; derived: `resources/js/features/receipt/**`, `app/Http/Controllers/Customer/**`, `tests/Feature/Customer/**` | Satu-satunya pemilik `customer.css`; cut Android tidak boleh menambah route customer |
| `L-CSS` | `resources/css/system/tokens.css`, `resources/css/system/primitives.css`, `resources/css/system/typography.css`, `resources/css/app.css`, `resources/css/index.css` (baru), `resources/css/system/base.css` (baru) | **Bukan** `customer.css`, **bukan** `cashier*.css`; token/primitives/base source of truth |
| `L-AUTH` | `app/Http/Controllers/Auth/**`, `app/Services/Auth/**`, `app/Http/Middleware/AndroidOwnerLogin.php`, `TrackCashierHistory.php`, `EnsurePasswordChanged.php`, `RoleMiddleware.php`, `config/auth.php`, `config/session.php`, `app/Console/Commands/AdminRecover.php`, `GenerateRecoveryCodes.php`, `tests/Feature/Auth/**`, `tests/Feature/Security/**`; derived: `app/Http/Middleware/EnsureIdempotent.php` | Perubahan sesi/rate limit berdampak semua profile; `config/cache.php` bukan milik lane ini; semua `app/Models/**` (termasuk `User`/`PasswordRecoveryCode`) lewat L-SCHEMA setelah P2-11 |
| `L-DOCS` | `docs/**` (termasuk plan ini), `README.md`, `CLAUDE.md`, `CHANGELOG.md` | Feature lane memberi konten; hanya L-DOCS mengedit docs |
| `L-QA` | `.github/workflows/ci.yml`, `phpunit*.xml`, `playwright.config.ts`, `tests/playwright/**`, `tests/Quality/**`, `k6/**`, `tools/**` (kecuali `tools/check-migrations.sh` milik L-SCHEMA); `tools/check-plan-locks.php`, `.omo/evidence/**` | Feature-area test globs milik lane masing-masing; `tests/Unit/**` dimiliki lane pemilik kode yang diuji; `tests/Quality/**` untuk architecture/quality tests; evidence adalah output bersama per task |
| `L-INTEGRATION` | `composer.json`, `composer.lock` (shared slot; satu perubahan per PR) | Tidak ada lane lain yang mengedit lockfile PHP |

#### B. Shared files contract (satu owner; consumer request, owner applies)

| File/glob | Owner lane | Consumer lanes | Aturan |
|---|---|---|---|
| `bootstrap/app.php` | `L-PROFILE` | `L-AUTH`, `L-VPS`, `L-VERCEL`, `L-ANDROID` | Auth/middleware request lewat issue/PR kecil; L-PROFILE menerapkan urutan middleware dan mendokumentasikannya |
| `config/session.php` | `L-AUTH` | `L-DB`, `L-PROFILE`, `L-VERCEL`, `L-ANDROID` | Vercel cookie, VPS/Android database session; consumer tidak mengedit langsung |
| `config/cache.php` | `L-DB` | `L-MINING`, `L-VERCEL`, `L-PROFILE` | Array Vercel, database VPS/Android; lane lain minta perubahan |
| `routes/web.php`, `routes/api.php`, `routes/customer-web.php`, `routes/customer-api.php`, `routes/console.php` | `L-PROFILE` | `L-AUTH`, `L-VERCEL`, `L-ANDROID`, `L-VPS` | Cron/route baru lewat kontrak P3-11; jadwal command P3-12; consumer tidak mengedit |
| `app/Providers/Filament/AdminPanelProvider.php` | `L-FILAMENT` | `L-PROFILE`, `L-ANDROID` | Whitelist profile hanya kontrak; owner menerapkan registry |
| `app/Models/**` | `L-SCHEMA` (Phase 2 onward; P2-11/P4-09) | `L-AUTH`, `L-STORAGE`, `L-MINING`, `L-FILAMENT` | Setelah P2-11, perubahan `User`/`Menu`/`DataminingRun` lewat request ke L-SCHEMA; tidak ada lane lain yang mengedit `app/Models/**` |
| `resources/css/system/customer.css` | `L-CUSTOMER` | `L-CSS` | L-CSS hanya token/base; split/import customer lewat L-CUSTOMER |
| `tools/**` | `L-QA` (kecuali `tools/check-migrations.sh` → `L-SCHEMA`) | `L-SCHEMA`, `L-DOCS` | Script baru lewat PR kecil; `check-plan-locks.php` tetap L-QA |
| `composer.lock` (dan `composer.json`) | `L-INTEGRATION` | `L-DB`, `L-VERCEL`, `L-STORAGE`, `L-ANDROID` | Slot dependency: P1-14, P4-08, P7-00; satu paket per PR |
| `package-lock.json` (dan `package.json`) | `L-FE-TOOL` | `L-CASHIER`, `L-CUSTOMER`, `L-FE-SHARED`, `L-QA` | Hanya FE toolchain; lane lain minta lewat ticket |
| `resources/js/app.*`, `resources/js/bootstrap.*` | `L-FE-TOOL` | `L-CASHIER`, `L-CUSTOMER`, `L-FE-SHARED` | Rename entry harus update Blade + build; feature lane tidak mengedit |
| `resources/css/app.css`, `resources/css/index.css` | `L-CSS` | `L-CASHIER`, `L-CUSTOMER`, `L-FE-TOOL` | Entry CSS/import graph; tanpa style halaman |
| `.env.vercel.example` | `L-VERCEL` | `L-AUTH`, `L-DB`, `L-DOCS` | Setiap key baru masuk Appendix A dan `docs/security/secrets.md` |
| `vercel.json` | `L-VERCEL` | `L-QA`, `L-DOCS` | Perubahan daemon/cron disetujui QA; region di sini, bukan env |
| `Dockerfile` / `Dockerfile.vercel` | `L-VPS` / `L-VERCEL` | `L-QA` | File terpisah; build adalah resource eksklusif |
| `.github/workflows/ci.yml`, `phpunit*.xml` | `L-QA` | `L-DOCS`, `L-VPS`, `L-VERCEL` | Perubahan job harus lulus di branch sebelum merge |
| `docs/**`, `README.md`, `CLAUDE.md`, `CHANGELOG.md` | `L-DOCS` | Semua lane | Lane lain hanya memberi fakta/konten, bukan edit langsung |

Catatan ownership: `docker/host/**` adalah konfigurasi TLS host (Caddy/NGINX/Certbot) di luar lock repo app; hanya host/DevOps yang menerapkannya, dan task P5-04 memverifikasinya. `tests/Unit/**` mengikuti lane pemilik kode yang diuji; dua lane tidak boleh mengedit file unit test yang sama. `.omo/evidence/**` adalah output bersama per task. `app/Models/**` dimiliki `L-SCHEMA` mulai Phase 2 (P2-11 `public_id`, P4-09 `StorageUrl` `Menu`); `app/Services/Stock/**`/`InventoryService`/`StockReconciliationService` tetap derived `L-SCHEMA` (P2-10/P1-16). L-AUTH/L-STORAGE/L-MINING meminta perubahan model (`User`, `Menu`, `DataminingRun`, `PasswordRecoveryCode`) lewat L-SCHEMA. `app/Support/CodeGenerator.php` tetap L-DB. `app/Support/DataminingSummary.php` milik L-MINING (P4-04); L-FILAMENT/P4-13 tidak mengedit `app/Support/**`. **P11-01/P11-04 read-only (evidence only); P11-02 hotspot files ditetapkan P11-01 dan lane mengikuti owner file; `tests/Quality/**` milik L-QA.**

### 15.7 Protokol merge dan verifikasi

1. **Ambil task:** pastikan dependency gate sudah PASS dan file lock tidak dipegang lane lain.
2. **Branch dari integration:** rebase sebelum memulai; jangan branch dari branch task lain.
3. **Implementasi kecil:** commit atomik; jangan campur refactor tak terkait.
4. **Verifikasi lokal:** jalankan perintah di kolom Verification task; simpan stdout/exit code di `.omo/evidence/<ID>/`.
5. **Self-review diff:** `git diff --stat`, `git diff`; pastikan hanya glob milik task.
6. **PR:** judul `<ID>: <deliverable>`; isi acceptance, bukti, risiko, dan rollback.
7. **Review:** reviewer memeriksa diff, test, dan file ownership; berhak menolak file di luar lock.
8. **Merge queue:** integrator menjalankan test terdampak pada branch integration sebelum merge; jika merah, merge ditahan.
9. **Merge:** merge commit (bukan squash untuk task yang menyentuh migration), lalu hapus branch/worktree.
10. **Unblock:** tandai dependency selesai; worker berikutnya mengisi slot.
11. **Refill:** ambil task siap berikutnya; jangan menunggu saudara satu batch.
12. **Stop-the-line:** jika integration merah, tidak ada merge baru sampai diperbaiki; perbaikan menjadi task prioritas.

Verifikasi minimum per jenis perubahan:

| Jenis | Perintah minimum |
|---|---|
| PHP | `php -l`, `vendor/bin/pint --test`, `php artisan test --filter=<terkait>` |
| DB/migration | `php artisan migrate:fresh --seed` (dev), `migrate:rollback --step=1`, `db:doctor`, test constraint, seed correctness, `public_ids:verify` |
| Route/middleware | `php artisan route:list --json`, test 404/200 per profile |
| Filament | `php artisan filament:cache-components`, test registry, smoke page |
| Frontend | `npm run lint`, `npm run typecheck`, `npm run test:unit`, `npm run build` |
| CSS | Screenshot Playwright, grep Tailwind/inline style |
| Storage | Fake disk test + smoke upload/download |
| Mining | pytest parity, size query, queue test, `DataminingChartSpecTest`, `DataminingSummaryTest`, widget render P4-13 (chart + summary/stat) |
| Docker/VPS | `docker compose config`, build, `/up`, restore drill |
| Vercel | `vercel build`, preview smoke, daemon/cron log |
| Android | `native:run`, `adb install`, `zipalign`, benchmark perangkat |
| Docs | `bash tools/check-docs.sh`, markdownlint, link check |

Tidak ada merge tanpa verifikasi. “Sudah jalan di laptop” bukan bukti; bukti harus berupa perintah, exit code, dan artefak.

### 15.8 Hard barriers

| Barrier | Mengapa keras | Pemilik keputusan |
|---|---|---|
| G0 belum lulus | Kontrak profile/capability, DB, dan test matrix belum beku | Tech Lead |
| Migration sedang dijalankan | Schema global; tidak boleh ada writer lain | DB/Schema owner |
| Build image atau asset publish | Output tunggal dan mahal; dua build bersamaan saling menimpa | DevOps |
| Turso driver belum dipilih | Config `libsql` dan Vercel tidak boleh ditebak | DB owner + Tech Lead (G1) |
| PHP 8.4 patch CVE belum terverifikasi | Android tidak boleh dibangun di atas runtime yang belum aman | Tech Lead + Security (G7) |
| VPS/device/credential tidak tersedia | Gate live tidak bisa diklaim; hanya simulasi lokal | Pemilik operasi |
| Shared file dipegang lane lain | Merge akan konflik dan mencampur kepemilikan | Integrator |

### 15.9 Waiver

Waiver hanya untuk gate yang tidak bisa dijalankan karena resource eksternal (VPS/device/Turso credential), bukan untuk kegagalan kode. Waiver wajib memuat: gate, alasan, risiko, owner, tanggal kedaluwarsa, gate pengganti, dan bukti yang sudah ada. Waiver ditandatangani Tech Lead + Security; tidak ada waiver untuk G1 (driver), G3 (route cut), atau G8 (TS/docs) tanpa approval Product Owner.

### 15.10 Phase 11 — Architecture & Test Quality Audit

Phase 11 berjalan setelah `P10-05` dan sebelum `G9`/`G8`. Urutan: `P11-01` audit arsitektur (read-only) → `P11-02` refactor top 5 hotspot (file owner lane) → `P11-03` architecture tests → `P11-04` test-quality audit (read-only) → `P11-05` coverage gate → `P11-06` runtime budget/slow tests → `P11-07` ADR/docs final. `G9` tidak boleh PASS selama masih ada hotspot P0/P1, suite merah/melebihi budget, coverage di bawah threshold, test legacy/fallback aktif, atau docs final belum selesai.

## 16. Risiko dan mitigasi

Skala: **P** = probabilitas, **I** = dampak (`T` tinggi, `S` sedang, `R` rendah). Trigger harus berupa sinyal yang bisa diamati, bukan opini.

| ID | Risiko | P | I | Trigger | Mitigasi | Owner | Gate |
|---|---|---|---|---|---|---|---|
| R-01 | NativePHP `mobile` 4.9.0/binary 4.2.2/PHP 8.4.28 sudah di atas fixed 8.4.27 di manifest, tetapi artefak terpasang bisa berbeda atau kode memakai sintaks 8.5 | T | T | `php -v` artefak < 8.4.27 atau berbeda dari manifest; `composer install` gagal di 8.4; PHPCompatibility menemukan sintaks 8.5 | `composer.json` `^8.4` + platform 8.4; pin `nativephp/mobile` ≥4.6.1; P7-01 manifest checksum + artifact `php -v`; CI 8.4/8.5; jika mismatch Android diblokir; jangan memaksa server turun ke 8.4 | Android Lead + Security | G7 |
| R-02 | NativePHP v4 + Inertia 3 WebView + Filament 5 tidak kompatibel | T | T | Layar putih, bridge JS error, WebView renderer tidak terdaftar, `axiosAdapter` tidak aktif, Livewire/Filament gagal karena non-ICU, Inertia navigation rusak | P7-02: `mobile-ui` renderer terdaftar, `nativephpMobile()` + `http: axiosAdapter()`, ICU binary; uji Inertia/axios; fallback `admin-lite`; jangan membangun 14 resource sebelum smoke lulus | Android Lead | G7 |
| R-03 | Turso candidate B klaim Laravel 13/PHP 8.5 belum terbukti; native extension ABI/image belum stabil | T | T | Migrasi gagal, extension tidak load, transaksi tidak tersedia, error produksi | Spike P1-10 B-only; candidate A NO-GO; pin driver/installer/extension; wrapper `DbDialect`; gate G1; NO-GO B = Vercel ditunda | DB Engineer | G1 |
| R-04 | Vercel Daemons masih public beta; kuota/plan/perilaku berubah; tanpa autoscale; Hobby 420 GB-hours + 5 Active CPU-hours/bulan dan daemon berhenti saat habis | T | T | Daemon tidak start, job tidak diproses, daemon dibatasi kuota, cron tidak jalan | P6-05/P6-06; **Pro default dua daemon** untuk selalu-on; Hobby hanya pilot **satu 1 GiB daemon + Supervisor ≤9 hari** (dua 2 GiB hanya ~4,4 hari); fallback worker eksternal atau VPS-only; gate G6 | DevOps | G6 |
| R-05 | SQLite single-writer contention pada VPS/Android | T | T | `SQLITE_BUSY`, request timeout, antrean tulis panjang | `BEGIN IMMEDIATE`, busy timeout 5 detik, transaksi pendek, retry terbatas, satu writer Android, monitoring WAL | DB Engineer | G1/G5 |
| R-06 | Turso write amplification/kuota rows read/write | T | S | Tagihan naik, error `BLOCKED`, query scan besar | Index untuk filter/sort, pagination, cache, hindari `COUNT(*)` mahal, monitor kuota, prune | DB Engineer + DevOps | G6 |
| R-07 | Payload mining 19,43 MB/23,08 MB; hard row cap Turso belum diketahui | T | T | `MAX(LENGTH(payload))` > 1 MiB, timeout transfer, cache penuh | Payload v2-only; payload lama tidak didukung (dev reset `migrate:fresh --seed`); chart data-only; no image; payload cap (summary + tables + charts <256 KB, hard row <1 MiB); cap 3 run/tipe; prune 90 hari; batasi run Vercel | Backend + Python | G4 |
| R-08 | Filament 5 terlalu berat di tablet 4 GB | T | T | Cold start >8 detik, dashboard >3 detik, ANR, RAM >512 MB | Whitelist resource/widget, `filament:optimize`, lazy widget, fallback `admin-lite`, uji perangkat fisik | Android + Filament | G7 |
| R-09 | Android tanpa login/PIN: tablet hilang atau dipakai orang lain | T | T | Perangkat di luar kendali; data bisnis terbaca; admin terbuka | OS/DPC lock yang diuji, app sandbox, tanpa customer API, tanpa remote admin, FBE, runbook lost-device, sign-off risiko; **bukan kontrol keamanan**; logout bukan boundary | Security + Tech Lead | G7 |
| R-10 | Migrasi 105 file FE ke TypeScript | S | T | `tsc` ribuan error, build rusak, tipe props tidak cocok | Gelombang per direktori, `allowJs` → strict, tipe shared, CI typecheck, codemod | Frontend Lead | G8 |
| R-11 | Regresi CSS 7.685 baris dan 61 inline style | S | S | Screenshot diff, layout geser, tombol hilang | Token audit, screenshot baseline, migrasi per halaman, tidak mengubah Filament Tailwind | Frontend + QA | G8 |
| R-12 | Storage hardcode dan adapter S3 tidak terpasang | T | T | 404 gambar di Vercel/Android; upload gagal; `League\Flysystem\AwsS3V3... not found` | `StorageUrl` abstraction, `league/flysystem-aws-s3-v3`, fake disk test, signed URL, lifecycle | Backend + DevOps | G4/G6 |
| R-13 | Dokumentasi drift (profil/driver/status live) | T | S | Dua dokumen berbeda; perintah gagal; status PASS tanpa bukti | Satu source of truth, check-docs CI, review setiap gate, tandai `[PERLU VERIFIKASI: Tech Writer, G8]` | Tech Writer | G8 |
| R-14 | VPS belum tersedia sehingga gate live tidak bisa dijalankan | T | T | Tidak ada host/kredensial; hanya lokal | Spec/runbook sekarang; simulasi compose + restore; status `UNVERIFIED LIVE`; jangan klaim produksi | DevOps | G5 |
| R-15 | Backup/restore gagal saat dibutuhkan | S | T | Checksum salah, `integrity_check` gagal, file kosong, restore tidak boot | `.backup`/`VACUUM INTO`, checksum, offsite, drill restore, retensi 3-2-1, alert umur backup | DevOps | G5/G6 |
| R-16 | Vendor lock-in Turso/Vercel/NativePHP | S | T | Sulit pindah, biaya naik, fitur beta berubah | SQLite family + export/import, ADR exit plan, storage S3-compatible, jangan pakai fitur eksklusif tanpa fallback | Tech Lead | G6/G7 |
| R-17 | Android 16 KB page size: APK aktual belum diverifikasi meski NativePHP mengklaim 16 KB-compatible sejak 1.8.0 | S | T | `zipalign -P 16` gagal; ELF `align 2**13`; crash di perangkat 16 KB | P7-08 verifikasi `zipalign` + `llvm-objdump` pada APK hasil build; jangan rilis jika unaligned | Android Lead | G7 |
| R-18 | NativePHP tidak membawa `gd`/`imagick`/`exif` | T | T | Upload/resize gambar fatal; QR PNG gagal; boot/panel memanggil `Intervention\Image` | P7-06 `php -m` + scan `Intervention\Image`; disable image processing; QR SVG; placeholder; pre-sized seed image; fallback `admin-lite` | Android Lead | G7 |
| R-19 | SQLite Android tidak terenkripsi | T | T | Perangkat hilang/root; DB terbaca | Android FBE + device lock, app sandbox, `allowBackup=false` `[PERLU VERIFIKASI: Android, G7]`, larang root, risk acceptance, tanpa customer data | Security | G7 |
| R-20 | Handoff Python stateless gagal: dataset terlalu besar, durasi/memori Vercel tidak cukup, chart tidak dapat direpresentasikan sebagai data | T | T | FastAPI timeout/OOM; payload melebihi batas; chart spec tidak valid | P4-05 bounded dataset + chart spec; gate G4; payload v2-only; payload lama tidak didukung (dev reset `migrate:fresh --seed`); chart data-only tanpa gambar; chart yang tidak dapat menjadi data di-stream on demand tanpa dipersist; jika gagal, mining live VPS-only atau snapshot; **jangan** menambah adapter Turso langsung | Backend + Python | G4/G6 |
| R-21 | Cold start Vercel/Turso latency | S | S | Request pertama >5 detik; login lambat | Region `sin1`/Turso terdekat, `config:cache`/`filament:optimize`, index, connection reuse, ukur p95 | DevOps | G6 |
| R-22 | Migrasi data memakai Storage/Cache dan gagal di Vercel | S | T | `migrate` gagal karena file tidak ada/disk read-only | P2-02 hapus/arsipkan 3 legacy data migration; **0 legacy data migration / 0 data-writing migration**; additive schema migration boleh (nullable column/index); data fix/backfill via command/seeder; test storage read-only | DB Engineer | G2 |
| R-23 | Race kode order/batch/adjustment | S | T | Duplikat `order_code`/`batch_code`/`adjustment_code`, unique violation, 500 | P2-05 generator `MAX(SUBSTR)` + unique retry; adjustment keluar dari `COUNT`; test 20 paralel | DB Engineer | G1/G2 |
| R-24 | Kredensial R2/Turso bocor atau salah permission | S | T | Secret di log/repo; upload 403; data terbaca | Secret manager, least privilege, rotasi, gitleaks, signed URL, audit akses | DevOps + Security | G6 |
| R-25 | Update APK menjalankan migrasi di perangkat dan gagal di tengah | S | T | First boot/update crash, DB korup | Backup otomatis pra-migrasi, migrasi idempoten, `PRAGMA integrity_check`, version gate, export sebelum update | Android Lead | G7 |

Risiko yang **tidak** boleh diterima tanpa waiver: R-01, R-02, R-04, R-09, R-17, R-19. Waiver harus ditandatangani Tech Lead + Security dan memiliki tanggal kedaluwarsa.

## 17. Rollback

Prinsip: migration **forward-only** (rollback data = restore snapshot); snapshot sebelum migration (VPS `VACUUM INTO`, Vercel Turso branch/PITR, Android backup); rollback kode hanya aman jika schema kompatibel; feature flag lebih cepat daripada rollback image; rollback diuji minimal sekali per profil. Chart adalah data payload mining v2 di `datamining_runs.payload`, sehingga backup DB sudah mencakupnya; tidak ada file chart yang perlu disimpan/direstore dan tidak ada migrasi payload v1.

### 17.1 VPS

```bash
# Sebelum deploy: backup + maintenance
docker compose exec app php artisan down --retry=60
SQLITE_CONTAINER="$(docker compose ps -q app)" \
SQLITE_CONTAINER_PATH=/data/database.sqlite ./scripts/backup-sqlite.sh

# Rollback aplikasi (image sebelumnya)
docker compose down
IMAGE_TAG=previous docker compose --profile prod up -d
docker compose exec app php artisan migrate --force   # hanya jika kompatibel

# Rollback database (web/worker/scheduler berhenti)
docker compose stop app worker scheduler mining-worker
./scripts/restore-sqlite.sh storage/backups/sqlite-database-<ts>.sqlite \
  /data/database.sqlite
docker compose start app worker scheduler mining-worker
docker compose exec app php artisan db:doctor
sqlite3 /data/database.sqlite "PRAGMA integrity_check; PRAGMA foreign_key_check;"
```

Abort deploy jika backup/checksum gagal, tidak ada backup sebelum migration, disk <2x DB, atau `db:doctor` gagal. Setelah rollback cek row count vs backup manifest, `PRAGMA integrity_check`, `PRAGMA foreign_key_check`, login, order baru, laporan. Single source path DB adalah `/data/database.sqlite` (volume `minepos-data:/data`); jangan hardcode path container lama di target/runbook VPS.

### 17.2 Vercel

Catat deployment ID sebelumnya; buat Turso branch/snapshot `turso db create minepos-pre-<ts> --from-db minepos` `[PERLU VERIFIKASI: DevOps, G6]`; simpan env lama.

```bash
vercel ls
vercel rollback <previous-deployment-url>   # atau dashboard Instant Rollback
curl -fsS https://<project>.vercel.app/up
```

Rollback DB: (1) hentikan daemon/cron; (2) pulihkan branch/PITR Turso ke timestamp sebelum migration, atau dump `turso db shell <db> ".dump" > backup.sql` `[PERLU VERIFIKASI: DevOps, G6]` lalu restore ke database baru dan arahkan `TURSO_DATABASE_URL`; (3) redeploy kode lama; (4) cek `integrity_check`, login, order, upload, export; (5) re-enable daemon/cron setelah smoke.

Abort migration jika branch/token/backup gagal, `migrate --pretend` destruktif, atau R2 tidak siap. Jangan migrate di preview deployment.

### 17.3 Android

Simpan APK/keystore dan `versionCode`; backup DB sebelum update; update tidak boleh menurunkan `versionCode`.

```bash
php artisan offline:export --output=/sdcard/Download/minepos-backup-<ts>
age -r <backup-public-key> -o /sdcard/Download/minepos-backup-<ts>.tar.age \
  /sdcard/Download/minepos-backup-<ts>
adb pull /sdcard/Download/minepos-backup-<ts>.tar.age ./backup-android/
adb install -r minepos-previous.apk   # versionCode/signature harus cocok
```

Downgrade di bawah `versionCode` terpasang ditolak Android release. Jalur aman: backup, uninstall (data hilang), install APK lama, restore backup; dokumentasikan data yang hilang dan minta persetujuan pemilik. Backup wajib terenkripsi `age`/`gpg` (atau platform-equivalent) sebelum keluar perangkat; private key disimpan offline, bukan di tablet. Rollback DB: restore file saat app berhenti, cek `PRAGMA integrity_check` + row count, smoke order; jangan salin file saat app menulis (WAL). V1 tidak punya UI import (Q1); CLI `offline:import` dijalankan di VPS, restore manual/CLI.

### 17.4 Abort criteria untuk migration/import

Dry-run wajib. Abort jika: schema version tidak cocok manifest; checksum file salah; row count tidak sama (restore penuh); `PRAGMA foreign_key_check` tidak kosong; `PRAGMA integrity_check` bukan `ok`; unique violation pada `order_code`, `batch_code`, `adjustment_code`, `email`, `terminal_code`; disk <2x DB + file import; backup terakhir >24 jam; `APP_ENV`/`APP_PROFILE`/schema target salah; secret/credential kurang. Jika gagal: jangan commit, laporkan tabel/baris, pulihkan snapshot; import tidak boleh setengah jadi.

### 17.5 Feature flag rollback

| Flag/capability | Efek saat dimatikan | Kapan dipakai | Catatan |
|---|---|---|---|
| `FEATURE_CUSTOMER_WEB` | Route `/pelanggan/*` 404 | Insiden customer | Kasir tidak terpengaruh |
| `FEATURE_CUSTOMER_API` | `/api/pesanan*` 404 | Android/insiden | Selalu false di Android |
| `FEATURE_QRIS_PROOF` | Upload/bukti QRIS 404; QRIS tanpa bukti tetap bisa | Storage rusak | Jangan matikan penerimaan QRIS |
| `FEATURE_RECEIPT_WHATSAPP` | Link/share WhatsApp 404; route publik `/struk-pesanan` tetap | Nomor/template salah | Public receipt memakai capability `receipt`; Android cut |
| `FEATURE_DATAMINING` | Run/widget mining 404 | Turso/Vercel bermasalah | Snapshot read-only tetap |
| `LimitGuard` READ_ONLY | GET saja; tulis 503 | DB lock/insiden | Auth/logout dikecualikan |
| `FEATURE_EXPORTS` | Tombol/route export 404 | Worker/daemon bermasalah | Data tetap |
| `APP_PROFILE` | Tidak dapat diubah runtime | — | Perlu restart/redeploy |

Flag dibaca lewat `Feature`/`Profile`, bukan `env()` di call site. Setelah env berubah: `php artisan config:cache` (VPS) atau redeploy (Vercel). Android build-time; tidak bisa diubah jarak jauh.

## 18. Acceptance / definition of done

### 18.1 Functional acceptance

| Area | Kriteria selesai | Bukti |
|---|---|---|
| Auth server | Login kasir/admin, reset, recovery, throttle, session invalidation di VPS/Vercel | JUnit + smoke |
| Kasir | Order, item, stok, pembayaran tunai/QRIS/piutang, riwayat | Playwright + JUnit |
| Customer | `/pelanggan/*` + `/api/pesanan*` di server dengan `customer_web`/`customer_api`; 404 di Android | Route test |
| Admin | Filament VPS/Vercel 14/5/27; Android 7 resource/4 page/5 widget; cut tidak termuat | Registry test |
| Android platform | `nativephp/mobile` 4.9.0/binary 4.2.2/PHP 8.4.28, Android 13+, `mobile-ui`/ICU/`axiosAdapter`, gd/imagick/exif absent, no image path | P7-01/P7-02/P7-06 + device test |
| Vercel platform | Pro dua daemon; Hobby pilot satu 1 GiB + Supervisor ≤9 hari; worker binding `mining`/`DATAMINING_URL`; Vercel Blob tidak dipakai | `vercel` config + daemon log + G6 |
| Migration/seed | 23/23 create-only migration + additive schema migrations (nullable column/index; unique index setelah backfill command) jalan di SQLite/Turso; 0 legacy data migration / 0 data migration (data-writing); `migrate:fresh --seed` mereproduksi batch code/MinePOS/menu unit benar; `public_ids:backfill --dry-run` + `public_ids:verify` + unique-index migration tested; NULL count 0 sebelum unique index | Migration/seed test + `PRAGMA integrity_check` |
| Mining | Server run + `summary`/`tables`/`charts` spec yang dirender widget Filament chart dan summary/stat (P4-13); capability `datamining_run` + `FEATURE_DATAMINING` + `LimitGuard`; payload **v2-only** (`payload_schema_version` 2; payload v1 lama tidak didukung; dev reset `migrate:fresh --seed`); `all_items` 44-subplot default split ≤20 series; Android snapshot summary/tables only; tanpa gambar chart; summary + tables + chart <256 KB, row <1 MiB; test `DataminingSummary` + chart + summary/stat + table + horizon widget | SQL + fixture test + UI test |
| Export/receipt | XLSX; struk digital publik memakai capability `receipt` (bukan `FEATURE_RECEIPT_WHATSAPP`); WhatsApp share flag terpisah; CLI `offline:export`/`offline:import` di server/VPS; Android UI export/import cut | Smoke + route test + round-trip CLI |
| Backup/scheduler | Restore drill lulus/waiver; `schedule:work`/Daemon/boot tasks | Checksum + log |
| Quality audit (G9) | Tidak ada hotspot P0/P1; P2 terdokumentasi/waived; PHPStan target, Pint/ESLint/TS strict, architecture tests lulus; full suite hijau dalam runtime budget; coverage threshold; tidak ada test legacy/fallback aktif; ADR/docs final | P11 audit report + CI + coverage + ADR index |

### 18.2 Non-functional acceptance

| Metrik | Target | Cara ukur |
|---|---|---|
| VPS cashier page p95 | ≤500 ms | k6/log; 100 order/hari, burst 10 |
| VPS DB write p95 | ≤200 ms | Log query; `SQLITE_BUSY` = 0 |
| Vercel cold start | ≤5 s | `curl -w`; 5 request pertama |
| Vercel non-mining p95 | ≤1.000 ms | k6; region sama |
| Android 13+ cold start | ≤8 s | `adb shell am start -W` |
| Android order create | ≤1,5 s | Macrobenchmark/manual 10x |
| Android Filament dashboard | ≤3 s | Perangkat 4 GB |
| Android RAM peak | ≤512 MB | `dumpsys meminfo` |
| APK size | ≤150 MB | `ls -lh` |
| Mining summary + tables + chart data / row cap | <256 KB / <1 MiB | SQL `LENGTH(payload)`/`MAX(LENGTH(payload))` |
| Mining chart output | 0 file PNG/SVG; tidak ada disk `datamining`; `options` JSON-safe; `all_items` 44-subplot split default ≤20 series atau bounded summary/tabel; chart + summary/stat widget render test P4-13 | `rg` storage config; `DataminingChartWidgetRenderTest`; `DataminingSummaryWidgetRenderTest`; schema `options` test |
| Mining payload v2-only | 0 dukungan payload v1; `payload_schema_version` = 2; dev reset `migrate:fresh --seed`; produksi mulai fresh v2; tanpa fallback/purge/backfill | Review schema + `DataminingSummaryTest` |
| Mining active total | ≤5 MB | SQL sum |
| TS strict / JS tersisa | 0 error / 0 file | `npm run typecheck`; `rg --files` |
| CSS inline style | ≤2 dinamis | `rg 'style={{' resources/js` |
| PHP matrix | 8.4 + 8.5 lulus | CI |
| Test/E2E | 526 method **terdaftar** + baru; baseline PASS/FAIL dicatat P0-02 dengan `phpunit.sqlite.xml`; 6 spec + baru | PHPUnit; Playwright |

Angka ini adalah **target gate**, bukan hasil pengukuran. Jika gagal, tulis deviasi dan waiver; jangan mengklaim PASS.

### 18.3 Security, maintainability, docs, tests, rollout

| Aspek | Kriteria |
|---|---|
| Security | Tidak ada secret repo; `APP_DEBUG=false`; cookie Secure/HttpOnly/SameSite; `SESSION_ENCRYPT=true` VPS/Vercel; rate limit/recovery/audit/IDOR/QRIS teruji; `/api/pesanan*` 404 Android; Android no-login + SQLite unencrypted + `APP_KEY` lokal/non-secret yang dapat diekstrak dari APK, dengan sign-off (tidak disebut secure); lock OS/DPC diuji, logout bukan security boundary; backup terenkripsi; dependency audit tanpa high/critical tanpa waiver |
| Maintainability | Tidak ada `getDriverName()` di luar `DbDialect`/`DbDoctor`; tidak ada `env('APP_PROFILE')`/`env('FEATURE_*')` di call site; tidak ada `asset('storage/...')`; tidak ada Tailwind di cashier/customer; docblock §9.3; migration baru punya `down()` atau alasan; tanpa tabel `terminals` |
| Documentation | `docs/deployment/README.md` hanya 3 profil; env matrix Appendix A cocok; runbook backup/restore/rollback/lost-device/Turso diperbarui; klaim live bertanggal; 0 referensi DB lama; link/path check lulus; docs index owner/status/`last_verified` |
| Tests | 526 method terdaftar + baru; baseline run P0-02 dengan `phpunit.sqlite.xml` (expected/allowed failures dicatat, bukan diklaim PASS); SQLite file default + memory subset; PHP 8.4/8.5; Turso contract nightly/manual; 23 create-only migration + additive schema migrations; 0 legacy data migration / 0 data migration (data-writing); `public_ids:backfill` + `public_ids:verify` command + unique-index migration tested; NULL count 0 sebelum unique index; seed correctness batch code/MinePOS/menu unit; `FeatureTest` 6-flag allowlist + `ProfileConfigTest` 13 capability keys + `ReceiptWhatsAppGateTest`; tanpa job pgsql; Vitest; Playwright 6 spec + alur kritis; `tsc`, ESLint, Prettier, build; Python parity; Android 13+ checklist perangkat fisik; G9 architecture tests + coverage + full-suite runtime audit |
| Rollout | G0–G9 lulus/waiver; pilot VPS 1 minggu, Vercel preview 1 minggu, Android 1 tablet 1 minggu; tanpa P1/P2 terbuka; rollback drill per profil; monitoring/on-call jelas |

### 18.4 Sign-off

| Peran | Yang ditandatangani | Bukti |
|---|---|---|
| Tech Lead | Scope, gate, waiver, go/no-go | Checklist G0–G9 |
| DB Engineer | SQLite/Turso, migration, backup | `db:doctor`, restore drill |
| Backend Lead | Profile, route, storage, mining | Test report |
| Filament Engineer | Registry/whitelist/perf | Registry test, benchmark |
| Frontend Lead | TS strict, CSS, build | `typecheck`, Playwright |
| DevOps | VPS/Vercel, daemon/cron, rollback | Compose/vercel evidence |
| Android Lead | APK, 16 KB, perf | `zipalign`, benchmark |
| Security | Auth, no-login risk, secrets | Threat model, scan |
| QA | Test matrix, E2E, regression, G9 audit | CI/artefak |
| Product Owner | Cut list, Vercel plan, storage, VPS spec, risiko bisnis | Approval A1–A9 |

## 19. Open decisions dan asumsi yang perlu review

| ID | Pertanyaan | Opsi | Default rekomendasi | Owner | Keputusan/gate |
|---|---|---|---|---|---|
| Q1 | Apakah export/import Android ada di v1? | (a) CLI export/import + backup DB, UI Android cut, (b) export read-only UI, (c) export+import UI | **(a) Android UI cut; CLI `offline:export`/`offline:import` included; import runs on VPS.** Backup DB manual tetap ada; tidak ada UI v1 | Product + Android | Sebelum P7-07/G7 |
| Q2 | Vercel plan Hobby atau Pro? | Hobby (pilot timeboxed), Pro (produksi) | **Pro default dua daemon untuk deployment selalu-on**. Hobby hanya pilot **satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work` ≤9 hari** (420 GB-hours + 5 Active CPU-hours/bulan; dua 2 GiB hanya ~4,4 hari); fallback worker eksternal/VPS-only | Product + DevOps | Sebelum P6-05/G6 |
| Q3 | Object storage Vercel: R2 atau S3? | R2 S3-compatible, S3 | **R2** (S3-compatible, egress murah); wajib `league/flysystem-aws-s3-v3`. **Vercel Blob bukan S3-compatible, tidak dipakai tanpa adapter/spike terpisah** | DevOps | Sebelum P6-04/G6 |
| Q4 | Region Vercel/Turso? | `sin1` Singapore, region lain | **`sin1`** + Turso terdekat; ukur latency | DevOps | Sebelum P6-07/G6 |
| Q5 | Driver Turso: `turso/libsql-laravel` atau `tursodatabase/turso-driver-laravel`? | Candidate A Laravel 11/12-only; B native extension | **Candidate B only** (`tursodatabase/turso-driver-laravel` v1.7.1) masuk spike; **candidate A NO-GO** untuk Laravel 13 dan tidak dipakai sebagai fallback | DB Engineer | G1 |
| Q6 | Mining Vercel aktif atau VPS-only? | Live Vercel, snapshot, VPS-only | **Live hanya jika P4-05 dan batas durasi/memori Daemon lulus; jika tidak VPS-only** | Tech Lead | G4/G6 |
| Q7 | Apakah `terminal_code` menjadi prefix `order_code`? | Tanpa prefix, prefix `T01-` | **Tanpa prefix**; `terminal_code` tetap kolom | Product | Sebelum P2-05/G2 |
| Q8 | Apakah perlu tabel `code_sequences`? | Ya, tidak | **Tidak di v1**; tambah hanya jika tes kontensi menunjukkan retry storm | DB Engineer | G1/G2 |
| Q9 | Isi fallback `admin-lite` jika performance gate gagal? | Dashboard read-only, kasir saja, panel penuh | **Dashboard read-only + status pesanan + setting struk; tanpa user/export/mining** | Android + Product | G7 |
| Q10 | Metode kiosk/DPC Android? | MDM/DPC, lock task manual | **MDM/DPC** untuk perangkat produksi; lock task manual untuk pilot | Security + Product | G7 |
| Q11 | PII masking jangka panjang? | Simpan selamanya, mask 12/24 bulan | **Mask setelah 12 bulan**, total/item tetap; `ops:mask-pii` | Product + Legal | Sebelum go-live/G8 |
| Q12 | SQLCipher untuk Android/VPS? | Ya, tidak | **Tidak v1**; spike opsional, risiko diterima dengan FBE + backup terenkripsi | Security | Sebelum rilis Android/G7 |
| Q13 | Sizing VPS final? | 2 vCPU/4 GB, 4 vCPU/8 GB | **4 vCPU/8 GB/80 GB NVMe** untuk produksi; minimum 2/4/40 untuk pilot | DevOps + Product | G5 |
| Q14 | 2FA admin dan retensi audit? | Ya/tidak; 180/365 hari | **2FA tidak v1** (ADR dulu); audit 365 hari | Security + Product | Sebelum panel publik/G8 |
| Q15 | Versi/paket NativePHP dan path DB final? | 4.9.0/≥4.6.1, path app storage | **`nativephp/mobile` 4.9.0 (pin ≥4.6.1) + `mobile-ui`; path diverifikasi di perangkat Android 13+; package id `com.minepos.pos`** | Android | P7-01/P7-03/G7 |
| Q16 | Provider backup offsite dan retensi? | S3, B2, rsync VPS lain; 7/4/12 | **S3/B2 terenkripsi**; 7 harian/4 mingguan/12 bulanan; uji restore bulanan | DevOps | G5 |

Semua default adalah rekomendasi, bukan keputusan final. Perubahan default harus mengubah matriks §8.2, test, dan gate terkait.

## 20. Appendices

### A. Environment variable matrix per profil

Nilai rahasia ditulis placeholder.

| Variable | vps | vercel | android | test |
|---|---|---|---|---|
| `APP_NAME` / `APP_ENV` / `APP_DEBUG` | `MinePOS` / `production` / `false` | `MinePOS` / `production` / `false` | `MinePOS` / `production` / `false` | `MinePOS` / `testing` / `true` |
| `APP_PROFILE` | `vps` | `vercel` | `android` | `vps` |
| `APP_URL` / `APP_KEY` | `https://pos.example.com` / secret | `https://<project>.vercel.app` / secret | `http://localhost` / **lokal/non-secret, generated per install, extractable from APK** `[PERLU VERIFIKASI: Android, G7]` | `http://localhost` / test key |
| `APP_TIMEZONE` / `APP_DISPLAY_TIMEZONE` | `UTC` / `Asia/Jakarta` | `UTC` / `Asia/Jakarta` | `UTC` / `Asia/Jakarta` | `UTC` / `Asia/Jakarta` |
| `DB_CONNECTION` | `sqlite` | `libsql` | `sqlite` | `sqlite` |
| `DB_DATABASE` | `/data/database.sqlite` | — | `<app-storage>/database.sqlite` `[PERLU VERIFIKASI: Android, G7]` | `database/testing.sqlite` |
| `DB_FOREIGN_KEYS` / `DB_SQLITE_*` | `true` / WAL / 5000 / IMMEDIATE | `true` / — | `true` / WAL / 5000 / IMMEDIATE | `true` / WAL / 5000 / IMMEDIATE |
| `TURSO_DATABASE_URL` / `TURSO_AUTH_TOKEN` | — | `libsql://...` / secret | — | — |
| `SESSION_DRIVER` / `SESSION_LIFETIME` | `database` / `30` | `cookie` / `30` | `database` / `720` | `array` / `120` |
| `SESSION_SECURE_COOKIE` / `SESSION_ENCRYPT` | `true` / `true` | `true` / `true` | `false` / `true` | `false` / `false` |
| `CACHE_STORE` / `RATE_LIMIT_STORE` | `database` / `database` | `array` / `database` (`rate_limits`) | `database` / `database` | `array` / `array` |
| `QUEUE_CONNECTION` / `DB_QUEUE_RETRY_AFTER` | `database` / `1900` | `database` / `1900` | `sync` / — | `sync` / `1900` |
| `FILESYSTEM_DISK` / `EXPORT_DISK` | `local` / `exports` | `s3` / `s3` | `local` / `exports` | `local` / `exports` |
| `AWS_*` / R2 | — | secret | — | — |
| `DATAMINING_URL` / `DATAMINING_API_KEY` / `DATAMINING_QUEUE` | `http://datamining:8001` / secret / `datamining` | service binding / secret / `datamining` | — | — / — / `datamining` |
| `FEATURE_CUSTOMER_WEB` / `FEATURE_CUSTOMER_API` | `true` / `true` | `true` / `true` | `false` / `false` | `true` / `true` |
| `FEATURE_QRIS_PROOF` / `FEATURE_RECEIPT_WHATSAPP` / `FEATURE_DATAMINING` / `FEATURE_EXPORTS` | `true` / `true` / `true` / `true` | `true` / `true` / `true` / `true` | `false` / `false` / `false` / `false` | `true` / `true` / `true` / `true` |
| `POS_TERMINAL_CODE` / `ANDROID_DEVICE_ID` | `VPS-01` / — | `WEB` / — | `T01` / UUID di `app_settings` | `TEST` / — |
| `TRUSTED_PROXIES` | IP proxy host | platform | empty | empty |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` / `warning` | `stderr` / `warning` | `stderr` / `warning` | `stderr` / `debug` |
| `MAIL_MAILER` / `CRON_SECRET` | `smtp` atau `log` / — | `smtp` atau `log` / secret | `log` / — | `array` / — |
| `BACKUP_PATH` | `/srv/minepos/backups` | — | device export dir | temp |
| `NATIVEPHP_APP_ID` | — | — | `com.minepos.pos` `[PERLU VERIFIKASI: Android, G7]` | — |

Catatan: `DB_SQLITE_*` hanya untuk driver `sqlite`; `libsql` diuji di G1. **Enam flag allowlist:** `FEATURE_CUSTOMER_WEB`, `FEATURE_CUSTOMER_API`, `FEATURE_QRIS_PROOF`, `FEATURE_RECEIPT_WHATSAPP`, `FEATURE_DATAMINING`, `FEATURE_EXPORTS`; `FEATURE_RECEIPT_WHATSAPP` hanya share WhatsApp, route publik memakai capability `receipt`. Android tidak memakai `.env` runtime; nilai di-bake saat build; `APP_KEY` Android lokal/non-secret dan dapat diekstrak dari APK. Vercel **tidak** memakai session/cache database; queue tetap database dan `RATE_LIMIT_STORE=database` wajib. Region `sin1` diatur di project/`vercel.json`, bukan env. Vercel plan default Pro dua daemon; Hobby hanya pilot satu 1 GiB daemon + Supervisor ≤9 hari (420 GB-hours + 5 Active CPU-hours/bulan; dua 2 GiB hanya ~4,4 hari).

### B. Capability matrix dan registry

Matriks status fitur (master) ada di §8.2; registry 13 capability key beserta boolean per profil ada di §5.3. Kunci, config/env, dan titik penegakan ada di kolom “Penegakan” §8.2; detail route/panel ada di §8.3–§8.10. **Capability keys exact (13):** `customer_web`, `customer_api`, `receipt`, `qris_proof`, `image_upload`, `exports`, `datamining_run`, `datamining_snapshot`, `filament`, `queue`, `scheduler`, `auth`, `admin_lite`. **Kill-switch allowlist (6):** `customer_web`, `customer_api`, `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`; mapping `datamining`→`datamining_run`, `receipt_whatsapp`→`receipt`; `Feature::all()` hanya enam flag. Capability `datamining_snapshot`: read-only `summary`/`tables`; tanpa chart spec/gambar chart dan tanpa disk `datamining`; payload mining v2-only (`payload_schema_version` 2; payload lama tidak didukung, dev reset `migrate:fresh --seed`).

### C. Export/import manifest

```json
{
  "manifest_version": "1.0",
  "app": "MinePOS",
  "app_version": "1.0.0",
  "schema_version": 4,
  "profile": "android",
  "created_at": "2026-11-14T03:00:00Z",
  "source": {"terminal_code": "T01", "device_id": "<uuid>", "db_engine": "sqlite"},
  "counts": {"orders": 120, "order_items": 340, "order_payments": 116, "stock_movements": 980, "datamining_runs": 3},
  "files": [
    {"path": "data/orders.ndjson", "sha256": "<64 hex>", "bytes": 184320},
    {"path": "data/order_items.ndjson", "sha256": "<64 hex>", "bytes": 92160},
    {"path": "data/datamining_runs.ndjson", "sha256": "<64 hex>", "bytes": 40960}
  ],
  "checksum_algorithm": "sha256",
  "contains_secrets": false
}
```

- File NDJSON UTF-8, urutan FK: `users` (opsional) → `menu_categories` → `ingredients` → `menus` → `menu_ingredients` → `cafe_tables` → `ingredient_batches` → `orders` → `order_items` → `order_payments` → `batch_payments` → `stock_adjustments` → `stock_movements` → `cashier_histories` → `app_settings`.
- `manifest.json` source of truth; file tanpa entri ditolak; `sha256`/`bytes` cocok; `schema_version` = integer `app_settings`.
- Chart tidak pernah berupa file gambar. Bila run mining disertakan, chart spec berada di `data/datamining_runs.ndjson` sebagai payload JSON; manifest tidak memuat entri PNG/SVG/file chart.
- ID internal untuk restore penuh; v1 hanya `--mode=restore` ke DB kosong; `--mode=merge` butuh aturan konflik.
- Tanpa `APP_KEY`, token Turso, kredensial R2, session, password; `receipt_token` disertakan. HMAC opsional. `public_id` di setiap baris; FK via `public_id`.
- CLI export/import masuk v1 (P2-08/P2-09); Android hanya backup/export file, **tanpa UI import**; import dijalankan di VPS (Q1).

```bash
php artisan offline:import --dry-run /path/export
php artisan offline:import --mode=restore /path/export
php artisan db:doctor
```

### D. Backup/restore commands

```bash
SQLITE_DB_PATH=/data/database.sqlite ./scripts/backup-sqlite.sh
CID="$(docker compose ps -q app)"; SQLITE_CONTAINER="$CID" \
SQLITE_CONTAINER_PATH=/data/database.sqlite ./scripts/backup-sqlite.sh
cd storage/backups && sha256sum -c sqlite-database-<ts>.sqlite.sha256

./scripts/restore-sqlite.sh storage/backups/sqlite-database-<ts>.sqlite /tmp/minepos-restore.sqlite
sqlite3 /tmp/minepos-restore.sqlite "PRAGMA integrity_check; PRAGMA foreign_key_check;"
# Row count drill: bandingkan tabel bisnis dengan sumber/manifest, bukan checksum saja
sqlite3 /tmp/minepos-restore.sqlite "SELECT 'orders', COUNT(*) FROM orders UNION ALL SELECT 'order_items', COUNT(*) FROM order_items UNION ALL SELECT 'order_payments', COUNT(*) FROM order_payments;"

turso db shell minepos ".dump" > storage/backups/turso-<ts>.sql   # [PERLU VERIFIKASI: DevOps, G6]
turso db create minepos-pre-<ts> --from-db minepos                 # [PERLU VERIFIKASI: DevOps, G6]
turso db shell minepos "PRAGMA integrity_check; SELECT COUNT(*) FROM orders;"

php artisan offline:export --output=/sdcard/Download/minepos-<ts>
age -r <backup-public-key> -o /sdcard/Download/minepos-<ts>.tar.age /sdcard/Download/minepos-<ts>
adb pull /sdcard/Download/minepos-<ts>.tar.age ./backup-android/
adb shell run-as com.minepos.pos ls databases                       # package [PERLU VERIFIKASI: Android, G7]
sqlite3 /tmp/android.sqlite "PRAGMA integrity_check;"
```

Jangan `cp` file DB saat writer aktif. Restore drill: restore ke DB temp; bandingkan row count tabel bisnis dengan sumber/manifest; `PRAGMA integrity_check=ok`; `PRAGMA foreign_key_check` kosong; boot app, buat order, cek laporan; catat RTO/RPO. Checksum saja **bukan** drill. Backup tanpa drill tidak dihitung PASS.

### E. Task dependency quick reference

```text
P0: P0-01 -> P0-02, P0-03, P0-04, P0-05, P0-06
    P0-05 -> P0-07 -> P0-08
P1: P1-01 -> P1-02 -> P1-03; P1-01 -> P1-08, P1-09, P1-11, P1-12
    P1-02 -> P1-04, P1-05, P1-06; P1-03 -> P1-16
    P1-07 independen; P1-10 -> P1-13, P1-14 -> P6-01
    P2-01/P2-04 -> P1-15
P2: P1-02 -> P2-01 -> P2-02
    P2-02 -> P2-03, P2-06; P2-03 -> P2-04
    P2-04 -> P2-05, P2-08, P2-11; P2-11 -> P2-07, P4-04; P2-05 -> P2-10
    P2-02/P2-06/P2-08/P2-11 -> P2-09
P3: P2-04 -> P3-01 -> P3-02 -> P3-03 -> P3-04
    P3-01 -> P3-05, P3-06, P3-08; P3-03 -> P3-09
    P1-15/P3-03/P4-04/P4-11/P5-09 -> P3-12
    P3-04 -> P3-11 -> P6-06; P1-08/P3-01 -> P3-10 -> P6-02
P4: P1-01 -> P4-01 -> P4-02, P4-03, P4-10; P1-10 -> P4-05; P2-04/P2-11 -> P4-04
    P4-02 -> P4-08; P4-01/P2-11 -> P4-09
    P4-03 -> P4-11; P4-04 -> P4-05, P4-06, P4-07, P4-12, P4-13
P5: P3-04/P1-09 -> P5-02 -> P5-03, P5-04, P5-05; P3-12 -> P5-05
    P5-03 -> P5-06, P5-07, P5-08; P5-06 -> P5-09
P6: P1-10/P1-14 -> P6-01; P1-13/P3-10/P6-01 -> P6-02; P4-02/P4-08 -> P6-04
    P6-02 -> P6-03, P6-05, P6-06, P6-09; P6-01/P6-05/P6-06 -> P6-07 -> P6-08
P7: P7-01 (preflight hard gate) -> P7-00 -> P7-02 -> P7-03
    P7-03 -> P7-04, P7-05, P7-06, P7-07; P7-04/P7-05/P7-06/P7-07 -> P7-08 -> P7-09
P8: P8-01 -> P8-02 -> P8-03 -> P8-04/P8-05 -> P8-06 -> P8-07 (read-only)
    P8-03/P8-07 -> P8-08; P8-03 -> P8-15; P8-04/P8-05/P8-06 -> P8-09
    P8-10 -> P8-11 -> P8-13/P8-14; P8-09/P8-13/P8-14 -> P8-12
P9: P0-03 -> P9-01; P3-03 -> P9-02; P3-10/P9-02 -> P9-03; P9-01 -> P9-05
    P7-09/P9-02 -> P9-04; P6-09/P9-03 -> P9-06
P10: P5-08/P6-08/P7-09 -> P10-01; P5-08/P6-08 -> P10-02, P10-03
     P9-01/P9-02/P9-05 -> P10-04; P10-01..P10-04 -> P10-05
P11: P10-05 -> P11-01 -> P11-02 -> P11-03/P11-04 -> P11-05/P11-06 -> P11-07 -> G9 -> G8
```

Catatan ownership dependency: P4-04 (L-MINING) memiliki `app/Support/DataminingSummary.php` dan kontrak payload v2-only; P4-13 (L-FILAMENT) bergantung pada P4-04, merender chart + summary/stat, dan tidak mengedit `app/Support/**`. P4-13 tetap satu-satunya render gate 22 widget mining.

Catatan B-clean: P2-02 menghapus/mengarsipkan 3 data migration + scaffold command; P2-06 meng-hardening seed correctness; P2-09 rehearsal `migrate:fresh --seed` dengan 23 create-only dan seed correctness.

Catatan P3-12: dependency `P1-15`/`P3-03`/`P4-04`/`P4-11`/`P5-09`; `P5-05` tetap verifikasi final `schedule:list`.

Catatan P11: `P11-01`/`P11-04` read-only; `P11-02` file owner lane; `G9` wajib sebelum `G8`.

### F. Glossary

| Istilah | Definisi |
|---|---|
| **Profil** | Kombinasi runtime, database, storage, queue/scheduler, dan cakupan fitur. Hanya `vps`, `vercel`, `android`. |
| **`vps`** | Server tunggal NGINX + PHP-FPM 8.5.12, SQLite file persisten, worker + scheduler. |
| **`vercel`** | Container FrankenPHP 8.5.12, Turso/libSQL remote, object storage, Daemon `worker`/`scheduler` (beta), cookie session, array cache. |
| **`android`** | NativePHP 4.9.0/PHP 8.4.28 pada satu tablet **Android 13+**, `mobile-ui`/ICU/`axiosAdapter`, SQLite lokal, offline, tanpa customer/mining run/upload/print/login aplikasi; Filament whitelist. |
| **SQLite / libSQL-Turso** | SQLite: database file tunggal, satu penulis, dipakai `vps`/`android`/tes. libSQL/Turso: varian SQLite + layanan remote, dipakai `vercel`. |
| **FrankenPHP** | Runtime PHP berbasis Caddy; dipakai Vercel. VPS tetap NGINX + PHP-FPM. |
| **NGINX + PHP-FPM** | Runtime VPS: reverse proxy NGINX + PHP-FPM pool + Supervisor. |
| **NativePHP for Mobile** | Paket Laravel + PHP + WebView menjadi aplikasi Android; `mobile` 4.9.0, PHP 8.4.28 bundled, `mobile-ui` renderer, ICU binary untuk Filament. |
| **Filament / whitelist / `admin-lite`** | Panel admin Laravel; registrasi resource/page/widget eksplisit; fallback minimal bila performance gate gagal. |
| **Feature flag** | Config `config/features.php` dengan enam allowlist (`customer_web`, `customer_api`, `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`); dibaca `Feature`; mapping `datamining`→`datamining_run`, `receipt_whatsapp`→`receipt`; fail closed. |
| **Vercel Daemons** | Container worker selalu-on; public beta, production only, fixed instances, tanpa autoscale. |
| **Vercel Cron / ephemeral FS** | Penjadwal HTTP (Hobby sekali/hari, per-minute Pro); FS container hilang saat redeploy/cold start. |
| **Single writer / WAL** | Satu penulis SQLite; Write-Ahead Logging dengan `busy_timeout` + `IMMEDIATE`. |
| **`BEGIN IMMEDIATE`** | Transaksi SQLite mengambil write lock di awal. |
| **`public_id`** | ULID unik untuk route/API/export; nullable sampai command `public_ids:backfill`; unique index setelah P2-11; bukan pengganti otorisasi. |
| **`terminal_code` / `device_id`** | Kolom `orders` string(16)/string(64); identitas terminal/perangkat, bukan tabel. |
| **`receipt_token`** | UUID v4 token publik struk; tetap dibuat di Android. |
| **Snapshot mining / `offline:export`-`import`** | Ringkasan `summary`/`tables` read-only Android tanpa gambar chart/run; snapshot Android tanpa chart spec; CLI ekspor/impor berversi untuk upgrade tablet→VPS (v1; UI Android cut; import di VPS). |
| **`payload_schema_version`** | Versi kontrak payload mining; hanya **2** yang didukung (kanonis `summary`/`tables`/`charts`); payload v1 lama tidak didukung; dev reset `migrate:fresh --seed`. |
| **Payload mining v2-only** | Hanya `payload_schema_version` 2 yang didukung; payload v1 lama tidak didukung; data dev direset `migrate:fresh --seed`; tidak ada fallback/purge/backfill; perubahan schema berikutnya menaikkan versi + migrasi/regenerasi eksplisit. |
| **`DataminingSummary`** | `app/Support/DataminingSummary.php` milik P4-04/L-MINING; hanya membaca kontrak kanonis `summary`/`tables` untuk widget summary/stat; bukan milik L-FILAMENT/P4-13. |
| **`summary.horizon_days`** | Integer wajib untuk prediction run, `null` untuk run lain; dibaca `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, dan `PredictionsPerDayWidget`. |
| **44-subplot split default** | `all_items` dipecah menjadi chart per panel/series ≤20 series; bila masih >256 KB/20 series dipakai summary/tabel bounded; on-demand stream hanya bila keduanya gagal. |
| **Seed-only / Gate** | Data hanya dari seeder; kriteria go/no-go G0–G9. |
| **B-clean migration baseline** | 23 create-only migration dipertahankan; 3 data migration (`normalize_ingredient_batch_codes`, `rebrand_persisted_posmine_to_minepos`, `backfill_menu_ingredient_units`) dihapus/diarsipkan; 0 legacy data migration; additive schema migration boleh; data fix/backfill di seeder/command; `migrate:fresh --seed` jalur dev; tanpa squash. |
| **Risk acceptance / RPO-RTO / PITR** | Persetujuan exception keamanan; recovery objective; point-in-time recovery Turso. |

### G. References

- [Vercel — Deploy Laravel with Docker](https://vercel.com/kb/guide/laravel-php-with-docker)
- [Vercel — Cron Jobs](https://vercel.com/docs/cron-jobs)
- [Vercel — Background Workers/Daemons](https://vercel.com/docs/background-workers)
- [Turso — libSQL Laravel (technical preview; rejected for Laravel 13)](https://github.com/tursodatabase/libsql-laravel)
- [Turso — native Laravel driver](https://github.com/tursodatabase/turso-driver-laravel)
- [Turso — Laravel Quickstart](https://docs.turso.tech/sdk/php/guides/laravel)
- [Turso — Usage & Billing](https://docs.turso.tech/help/usage-and-billing)
- [NativePHP — Overview](https://nativephp.com/docs/mobile/4/the-basics/overview)
- [NativePHP — Embedded PHP](https://nativephp.com/docs/mobile/4/architecture/embedded-php)
- [NativePHP — Web View](https://nativephp.com/docs/mobile/4/edge-components/web-view)
- [NativePHP — mobile-ui](https://github.com/nativephp/mobile-ui)
- [Vercel — Daemons config reference](https://vercel.com/docs/daemons/config-reference)
- [Vercel — Blob is not S3-compatible](https://vercel.com/kb/guide/migrate-from-cloudflare-r2-to-vercel-blob)
- [SQLite — Write-Ahead Logging](https://www.sqlite.org/wal.html) dan [BEGIN IMMEDIATE](https://www.sqlite.org/lang_transaction.html)
- [Filament — Deploying to production](https://filamentphp.com/docs/5.x/deployment)
- [Android — Support 16 KB page sizes](https://developer.android.com/guide/practices/page-sizes)
- [Laravel — Deployment](https://laravel.com/docs/13.x/deployment)

### H. Mining widget inventory

22 widget mining milik P4-13/L-FILAMENT:

| Kelompok | Widget |
|---|---|
| Chart (9) | `AssociationChartWidget`, `ClusteringBahanBakuChartWidget`, `ClusteringChartWidget`, `ElbowChartWidget`, `FeatureImportanceChartWidget`, `ForecastVsActualChartWidget`, `PredictionBahanBakuChartWidget`, `PredictionChartWidget`, `SilhouetteChartWidget` |
| Non-chart table/stat (7) | `AssociationSummaryWidget`, `KategorisasiMenuWidget`, `FrequentItemsWidget`, `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, `PredictionsPerDayWidget`, `PredictionBacktestWidget` |
| Summary/stat/preprocessing (6) | `ClusteringBahanBakuSummaryWidget`, `ClusteringSummaryWidget`, `DataminingBusinessNarrativeWidget`, `DataminingBusinessSummaryWidget`, `DataminingPreprocessingLogsWidget`, `DataminingRunStatsWidget` |

`DataminingWidgetRenderTest` mencakup 22 widget. `DataminingTableWidgetRenderTest` mencakup 7 widget non-chart table/stat di atas. `DataminingChartWidgetRenderTest` mencakup widget chart. `DataminingSummaryWidgetRenderTest` mencakup 6 widget summary/stat/preprocessing. `DataminingPredictionHorizonTest` menguji `summary.horizon_days` pada `PredictionSummaryWidget`, `PredictionBahanBakuSummaryWidget`, dan `PredictionsPerDayWidget`.

## Approval checklist
Implementasi **hanya** dimulai setelah semua checkbox di bawah dicentang dan ditandatangani. Plan ini tidak memberikan izin untuk mengubah kode sebelum itu.

### Plan dan scope

- [ ] **Approve plan final** dan urutan gate G0–G9 (A1).
- [ ] Setuju bahwa hanya ada tiga profil: `vps`, `vercel`, `android`.
- [ ] Setuju bahwa VPS v1 tetap NGINX + PHP-FPM dan FrankenPHP VPS adalah non-goal.
- [ ] Setuju bahwa Vercel memakai FrankenPHP + Turso + Vercel Daemons (beta).
- [ ] Setuju bahwa Python mining menjadi stateless compute tanpa akses DB.
- [ ] Setuju bahwa `public_id` ULID ditambahkan ke 14 tabel dan tidak ada tabel `terminals`.
- [ ] Setuju B-clean: 23 create-only migration, 3 data migration dihapus/diarsipkan, 0 legacy data migration; additive schema migration boleh; data fix/backfill di seeder/command; tanpa squash.
- [ ] Setuju allowlist enam flag (`customer_web`, `customer_api`, `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`); `customer_api` setara `customer_web` di server dan false di Android; `receipt_whatsapp` hanya share WhatsApp, route publik memakai capability `receipt`.

### Keamanan dan Android

- [ ] **Approve exception Android tanpa login aplikasi** (A2); risk acceptance ditandatangani dan ditinjau +6 bulan.
- [ ] Setuju target Android **13+ (API 33+)**; Android 10–12 tidak didukung dan build diblokir sampai keputusan **A9**.
- [ ] Setuju bahwa Android tidak disebut “secure”; SQLite tidak terenkripsi; `APP_KEY` Android lokal/non-secret dan dapat diekstrak dari APK; lock OS/DPC adalah kontrol yang diuji; logout bukan security boundary.
- [ ] Setuju cut list Android: customer web/API, QR meja, upload gambar, QRIS proof, struk/WhatsApp/print, export XLSX, mining run, user management; CLI export/import tetap ada dengan import di VPS; target perangkat Android 13+.
- [ ] **Approve pemotongan UI export/import Android v1** (A6); CLI `offline:export`/`offline:import` masuk v1 dan import dijalankan di VPS; backup DB tetap ada.
- [ ] Setuju fallback `admin-lite` disiapkan jika performance gate gagal atau ICU/image path gagal.

### PHP dan build

- [ ] **Approve kompatibilitas PHP 8.4 dan perubahan `composer.json` ke `^8.4`** (A3); platform 8.4 terbaru; lock resolve di 8.4 dan 8.5.
- [ ] Setuju server VPS/Vercel tetap PHP 8.5.12; Android memakai PHP 8.4.28 bundled NativePHP 4.9.0.
- [ ] Setuju Android memakai `nativephp/mobile` 4.9.0 (pin ≥4.6.1), binary 4.2.2/PHP 8.4.28, serta `nativephp/mobile-ui`, ICU-enabled binary, dan Inertia 3 `axiosAdapter()`.
- [ ] Setuju Android diblokir jika artefak terpasang <4.6.1/<8.4.27 atau berbeda dari manifest CVE-2026-109618/109619.
- [ ] Setuju tidak ada sintaks/API 8.5-only di kode aplikasi.

### Vercel dan storage

- [ ] **Approve plan Vercel Pro vs Hobby** (A4); **Pro default dua daemon untuk deployment selalu-on**; Hobby hanya pilot **satu 1 GiB daemon + Supervisor `queue:work`+`schedule:work` ≤9 hari** (420 GB-hours + 5 Active CPU-hours/bulan; dua 2 GiB hanya ~4,4 hari).
- [ ] Setuju Vercel memakai cookie session + array cache + queue database + `rate_limits`; `Dockerfile.vercel` tidak memaksa session/cache database atau disk local.
- [ ] Setuju Vercel Daemons `worker` dan `scheduler`; worker punya binding `mining`/`DATAMINING_URL`; fallback worker eksternal/VPS-only disetujui.
- [ ] **Approve provider object storage Vercel** (A5); default rekomendasi R2/S3; Vercel Blob tidak dipakai karena bukan S3-compatible; `league/flysystem-aws-s3-v3` ditambahkan.
- [ ] Setuju chart data mining disimpan sebagai spec JSON di `datamining_runs.payload`, bukan file PNG/SVG; disk logis hanya `media`/`private`/`exports`; tidak ada disk `datamining`.
- [ ] Setuju reset data dev dan payload mining v2-only (`migrate:fresh --seed`); payload v1 lama tidak didukung, tanpa fallback/purge/backfill.
- [ ] Setuju region `sin1`/Turso terdekat sebagai default yang masih perlu verifikasi.

### VPS dan operasi

- [ ] **Approve spesifikasi VPS** (A7): minimum 2 vCPU/4 GB/40 GB SSD; rekomendasi 4 vCPU/8 GB/80 GB NVMe; Ubuntu 24.04; Docker; backup terpisah.
- [ ] Setuju VPS belum diprovision dan statusnya `UNVERIFIED LIVE` sampai gate G5.
- [ ] Setuju backup/restore drill wajib sebelum produksi.
- [ ] Setuju retensi data §3.3 dan keputusan PII Q11.

### Frontend, testing, dokumentasi

- [ ] Setuju TypeScript strict untuk 105 file dan penghapusan `.js/.jsx`.
- [ ] Setuju CSS native + token; Tailwind hanya Filament.
- [ ] Setuju default test SQLite file-backed, memory subset, Turso nightly.
- [ ] Setuju CI matrix PHP 8.4 + 8.5 dan penghapusan job PostgreSQL/MySQL.
- [ ] Setuju Phase 11/G9: audit arsitektur/test, architecture tests, coverage gate, runtime budget, ADR/docs final sebelum G8; **121 task**.
- [ ] Setuju docs rewrite map §14.8 dan target 0 referensi DB lama di dokumen aktif.

### Tanda tangan

| Peran | Nama | Tanda tangan | Tanggal |
|---|---|---|---|
| Product Owner |  |  |  |
| Tech Lead |  |  |  |
| Security Lead |  |  |  |
| DevOps Lead |  |  |  |
| Android Lead |  |  |  |
| QA Lead |  |  |  |

**Pernyataan:** dengan menandatangani checklist ini, approver menyetujui plan dan exception yang dicantumkan, serta memahami bahwa implementasi dimulai hanya setelah instruksi eksplisit. Plan ini tidak mengubah kode aplikasi, config, tes, atau dokumen lain.

## Appendix I — Status eksekusi akhir (P10-05, 2026-12-10)

Appendix ini ditambahkan di akhir plan oleh P10-05. Isi plan di atas tidak diubah.

- **Total task unik: 121** (P0-01..P11-07, termasuk P4-13 dan P11-01..P11-07).
- **Selesai: 118** — seluruh P0-01..P10-05 dan P11-01..P11-07, kecuali tiga task yang di-waive di bawah. P11-01..P11-07 dieksekusi sebagai evidence `A1`–`A7`; P10-05 adalah dokumen acceptance ini.
- **Waived/superseded: 3**
  - **P6-04** — R2/S3 untuk export: digantikan export streaming sinkron yang tidak menyimpan file (`path=null`).
  - **P6-05** — worker daemon Vercel: digantikan export dan mining sinkron. Koreksi pasca-review: `vercel.queue=false` (`afc6d6b9`), dan `CashierPasswordReset` memakai `notifyNow()` saat queue tidak tersedia, sehingga tidak ada job queue yang dikirim di Vercel.
  - **P6-06** — scheduler daemon: hanya pelepasan reservasi kedaluwarsa yang digantikan conditional `UPDATE` idempoten pada request path. `7ea8a98e` menambahkan sweep oportunistik untuk baris export/mining yang basi (export 600 s; mining timeout + 300 s), tetapi lima command harian (`exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`, `backup:verify`) tetap terjadwal dan **tidak berjalan di Vercel**; ini limitation/risiko, bukan klaim scheduler tergantikan penuh.
- **Gate akhir:** G0–G4 dan G9 **PASS**; G5 (VPS live), G6 (Vercel production), G7 (Android production), dan G8 (owner sign-off) **WAIVED**. G1 dan G4 PASS hanya karena failure path-nya kini tertutup test review-fix. Rincian dan alasan ada di `docs/acceptance.md`.
- **Angka akhir:** PHP **1540 tests / 18153 assertions / 0 failures / 0 errors / 19 skipped**, **08:23.488** (`3312b802`, setelah review fix putaran 1); full suite setelah putaran 2 (`b2919f8e`, `44570e6d`, `7ea8a98e`) masih **PENDING** dan tidak diklaim; PHP 8.4.28 **1495 / 17970 / 0 failures / 6 skipped** (matrix pra-review `b7bb07b9`, tidak dijalankan ulang setelah review fix); Vitest **231 tests**, lines **79.83%** (DS 100%); Playwright Chromium **97/97**; E2E kritis **8/8**; empat guard (`check-tests`, `check-docs`, `check-migrations`, `tools/turso/check-install.sh`) exit 0; **29** migrasi (23 create-only + 6 additive).
- **Waiver eksplisit: 6** (P6-04, P6-05, P6-06, VPS live, Vercel production use, Android release); **open risk: 12** (Turso `TRANSACTION_TIMEOUT`, WAN p99 5.05 s + 11.49 s, FFI teardown, order lokal ≈5 s, audit IP ingress, rate limit mining per instance, scheduler Vercel tidak jalan, storage Vercel butuh kredensial S3/R2, VPS `UNVERIFIED`, kontrol Android belum ada, rotasi password owner, tiga smoke order).
- **Keputusan rilis: belum ada.** Blok tanda tangan pemilik di `docs/acceptance.md` §9 sengaja kosong. Dokumen ini bukan klaim rilis; pemilik yang menandatangani.

## Appendix J — Post-acceptance review fixes (2026-12-10)

Appendix ini mencatat **dua putaran review** pasca-acceptance tanpa mengubah
jumlah task plan. Jumlah task tetap **121**, dengan **118 selesai** dan
**3 waived/superseded** (P6-04, P6-05, P6-06); review fix adalah koreksi di
dalam task yang sudah selesai, bukan task baru.

**Putaran 1** menemukan **2 blocker + 6 high + 6 medium + 5 low**. Blocker dan
high ditutup, tetapi H3/H6 baru tertutup sebagian di `7467de67`. Dari lima low,
L17 ditutup oleh `4bd3533c`; L15, L16, L18, dan L19 tetap OPEN/PARTIAL dan
dicatat apa adanya di `docs/acceptance.md` §5.

**Putaran 2** memverifikasi hasil putaran 1 dan menemukan **H3/H6 hanya tertutup
sebagian** di `7467de67`, plus empat item lanjutan: sweep baris basi, fallback
rate-limit customer, kegagalan mail reset yang senyap, dan business time di luar
exporter. Semua item putaran 2 ditutup oleh `b2919f8e`, `44570e6d`, dan
`7ea8a98e`; rincian per finding dan statusnya ada di `docs/acceptance.md` §5.

### Commit putaran 1

| Commit | Scope |
|---|---|
| `b134a717` | QRIS proof: `signed:relative` dan disk `private-s3` yang benar |
| `4bd3533c` | Export: `BusinessTime`, mid-stream failure, feature flag, `LimitGuard`, completed-row overwrite |
| `f9f9bc4a` | Test export: ekspektasi waktu Jakarta menggantikan UTC |
| `b6816ae4` | libSQL rollback-first; mining `running` orphan reap; timeout mining sadar profil |
| `ba8e93a0` | Rate limit berbasis identitas, bukan IP |
| `afc6d6b9` | `vercel.queue/scheduler=false`, password reset `notifyNow()`, `APP_URL` fail-fast |
| `805a5e06` | Endpoint mining publik: cap 20 MiB, 411 tanpa length, 10 req/60 s per instance |
| `3312b802` | Restore `set_time_limit` di setiap jalur export |
| `7467de67` | Rewrite acceptance: lokasi evidence, waiver, upload, failure path, angka, risiko |

### Commit putaran 2

| Commit | Scope |
|---|---|
| `b2919f8e` | Fallback rate-limit customer konstan (`customer`, `no-table`); mail reset gagal tidak lagi 500 dan tetap menulis audit |
| `44570e6d` | Business time di halaman export, widget dashboard, dan dataset mining |
| `7ea8a98e` | Sweep oportunistik baris export basi (600 s) dan mining basi (timeout + 300 s), throttle 60 s, tanpa scheduler |

Konsekuensi untuk status plan:

- **Task count tidak berubah:** 121 total, 118 selesai, 3 waived/superseded.
- **Gate tidak berubah:** G0–G4 dan G9 PASS; G5–G8 WAIVED. PASS G1/G4 sekarang
  didukung failure-path test dari review fix.
- **Angka suite:** PHP 1504/17773 (lama) menjadi **1540/18153**, 0 failures/0
  errors/19 skipped, 08:23.488 pada `3312b802` (putaran 1). Re-run full suite
  setelah putaran 2 masih **PENDING** dan tidak diklaim.
- **Open risk tetap 12:** semua risiko di `docs/acceptance.md` §7 masih terbuka;
  RK-07 lebih sempit karena baris basi disapu oportunistik, tetapi command
  terjadwal tetap tidak berjalan di Vercel.
- **Audit review:** tabel 19 finding putaran 1 + 4 item putaran 2 ada di
  `docs/acceptance.md` §5.
- **Rilis tetap belum diklaim:** blok tanda tangan pemilik di
  `docs/acceptance.md` §9 kosong.
