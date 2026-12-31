# Arsitektur MinePOS

Dokumen ini adalah ringkasan arsitektur current dan pintu masuk ke dokumen
detail. MinePOS adalah satu codebase Laravel 13 dengan tiga profil deployment,
database keluarga SQLite, frontend TypeScript, panel Filament, dan layanan
data mining stateless.

**Status:** dokumen ini tidak menyatakan deployment live. `vps`
**UNVERIFIED LIVE**, `vercel` **WAIVED — Hobby smoke only**, `android`
**WAIVED — testing only**. Bukti dan runbook ada di
[`docs/deployment/README.md`](deployment/README.md); verdict kanonik di
[`docs/acceptance.md`](acceptance.md).

## 1. Satu codebase, tiga profil

```text
┌────────────────────────── SHARED CORE ──────────────────────────┐
│ app/Actions, Services, Models, Enums, Support                   │
│ app/Filament/{Resources,Pages,Widgets}                          │
│ resources/js (TypeScript strict) + resources/css (native/token) │
│ routes/web.php, routes/customer-*.php, routes/console.php       │
│ database/migrations (23 create-only + additive)                 │
└──────────────────────────────┬──────────────────────────────────┘
                               │
┌──────────────────────────────▼──────────────────────────────────┐
│ PROFILE LAYER                                                   │
│ app/Profiles/{Profile,ProfileManager}                           │
│ config/profiles.php (13 capability) + config/features.php       │
│ ProfileServiceProvider: route, disk, queue, session, auth       │
│ Middleware: profile.capability, feature:*, system.writable      │
└───────┬──────────────────────┬──────────────────────┬───────────┘
        │                      │                      │
┌───────▼────────┐   ┌─────────▼────────┐   ┌─────────▼──────────┐
│ vps            │   │ vercel           │   │ android            │
│ NGINX + FPM    │   │ FrankenPHP       │   │ NativePHP v4       │
│ SQLite file    │   │ Turso/libSQL     │   │ SQLite app storage │
│ local disk     │   │ S3/R2            │   │ local app storage  │
│ database queue │   │ no worker/cron   │   │ sync queue         │
│ full Filament  │   │ full Filament    │   │ Filament whitelist │
└────────────────┘   └──────────────────┘   └────────────────────┘
```

`APP_PROFILE` adalah satu-satunya pemilih profil. Nilai valid hanya `vps`,
`vercel`, `android`; nilai kosong hanya boleh jatuh ke `vps` di
`local`/`testing`. Profil tidak dikenal, capability hilang, atau nilai
non-boolean menghentikan boot. Flag di `config/features.php` hanya boleh
mematikan fitur yang diizinkan capability.

Detail: [ADR-0001](adr/0001-one-codebase-three-profiles.md) dan
[`docs/architecture/profiles.md`](architecture/profiles.md).

## 2. Layering backend

```text
Controller / Filament / Livewire
        ↓
FormRequest (validasi input)
        ↓
Action (satu use case + batas transaksi)
        ↓
Service (kemampuan domain reusable)
        ↓
Model / value object / DB / queue
```

| Kebutuhan | Pakai | Aturan |
|---|---|---|
| Satu use case tulis | **Action** | Satu method publik, stateless, batas transaksi, boleh memanggil Service |
| Kemampuan domain reusable | **Service** | Beberapa method, stateless, transaksi hanya bila didokumentasikan |
| Invariant entity | **Model/value object** | Dekat data, mis. `Order::recalculatePaymentStatus()` |
| Authorization | **Policy** | Tidak disembunyikan di Action/Service |
| Pekerjaan async | **Job** | Idempotent, timeout/queue eksplisit |
| CRUD admin | **Filament Resource** | Tidak perlu ceremony Action/Service |

Aturan:

- Controller/Filament hanya validasi input, panggil Action/Service, petakan
  response. Tidak ada penulisan order/stok langsung.
- Action tidak memanggil Action lain; langkah bersama diekstrak ke Service.
- Transaksi ditentukan oleh Action atau method Service yang menulis beberapa
  tabel. Service read-only tidak membuka transaksi.
- SQLite tidak punya row lock. Gunakan transaksi pendek, conditional update,
  unique index, dan retry `SQLITE_BUSY` terbatas.
- Jangan menambah `app/Domain`, repository layer, atau DDD penuh.

Pengecualian current: `ReceivableService` adalah facade yang mendelegasikan
write ke Action piutang, dan `OrderProcessingService` masih menjadi batas use
case transisi order. Arah default untuk use case tulis baru tetap Controller →
Action → Service.

Status implementasi dan gap (FormRequest belum menyeluruh, sebagian Action
masih HTTP-coupled, belum ada policy layer, `Order` masih besar) ada di
[`docs/architecture/backend.md`](architecture/backend.md).

## 3. Profil dan gate

| Profil | Runtime | Database | Status |
|---|---|---|---|
| `vps` | NGINX + PHP-FPM | SQLite file | **UNVERIFIED LIVE** |
| `vercel` | FrankenPHP container | Turso/libSQL | **WAIVED — Hobby smoke only** |
| `android` | NativePHP 4.9.0 + PHP 8.4.28 | SQLite app storage | **WAIVED — testing only** |

- `config/profiles.php` memuat 13 capability boolean per profil.
- `config/features.php` memuat enam kill switch: `customer_web`,
  `customer_api`, `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`.
- Route memakai `profile.capability` dan `feature:*`; request tulis memakai
  `system.writable`.
- Android memblokir route customer/API dan memakai Filament whitelist.
- `filament` dan `admin_lite` saling eksklusif; `admin-lite` belum
  diimplementasikan.

Detail: [`docs/architecture/profiles.md`](architecture/profiles.md).

## 4. Database

Satu keluarga SQLite:

| Profil | Koneksi | Lokasi |
|---|---|---|
| `vps` | `sqlite` | `/data/database.sqlite` |
| `vercel` | `libsql` | Turso remote |
| `android` | `sqlite` | app storage |
| local/testing | `sqlite` | `database/database.sqlite` / `:memory:` |

- PRAGMA: foreign key ON, WAL, busy timeout 5000, synchronous NORMAL,
  transaction IMMEDIATE.
- `app/Support/DbDialect.php` adalah satu-satunya tempat fragmen SQL spesifik
  engine; driver yang didukung hanya `sqlite`, `libsql`, `turso`.
- 23 create-only baseline + 6 migrasi additive = 29; tanpa data-writing
  migration (0 legacy names). `create_orders_table` tidak lagi membuat
  `receipt_token`; `public_id` UUID v4 36 karakter untuk 14 tabel; database
  existing dari sebelum batch single-UUID wajib reset penuh
  `migrate:fresh --seed` (tanpa data migration/legacy).
- Satu penulis per file SQLite; satu terminal aktif lewat
  `TerminalIdentity`.
- Python data mining tidak membuka database; Laravel mengirim dataset bounded.
- Race, retensi, dan command data fix ada di
  [`docs/architecture/database.md`](architecture/database.md).

Detail: [ADR-0002](adr/0002-sqlite-turso-family.md),
[ADR-0003](adr/0003-b-clean-23-create-only.md),
[`docs/database-portability.md`](database-portability.md),
[`docs/migrations-baseline.md`](migrations-baseline.md).

## 5. Frontend

```text
resources/js/
├── Pages/                 # shell Inertia tipis (.tsx)
├── features/
│   ├── cashier/{components,hooks,pages,types}
│   ├── customer/{components,hooks,lib,pages,store,types}
│   └── receipt/pages
├── Components/            # design system + UI
├── Layouts/, Hooks/, lib/, types/
├── app.tsx                # entry Vite
└── bootstrap.ts           # axios/Ziggy
```

- React 19 + Inertia 3 + TypeScript strict; `npm run typecheck` wajib.
- Halaman `Pages` hanya re-export fitur; logika ada di `features`.
- CSS native + token di `resources/css/system`; komponen `.ds-*`.
  Tailwind hanya untuk theme Filament.
- State cart memakai Zustand + `sessionStorage`; tidak ada offline store
  browser.
- Identitas pelanggan kanonik ada di Laravel session (`CustomerSession`:
  nama/phone, `customer_discount_access`, meja); phone valid wajib 10–15 digit
  (`isValidPhone`, trim) dan `hasIdentity()` mensyaratkan nama + phone valid;
  sesi legacy phone invalid dirender Identity (tanpa redirect loop) dan dapat
  diperbaiki lewat POST valid. `sessionStorage.minepos_customer` hanya
  cache/prefill. Shared prop `customer` hanya dikirim di route `customer.*` dan
  tidak pernah ke `/pesanan/{order}` publik. `POST /pelanggan/identitas`
  memvalidasi phone 10–15 digit dan mengembalikan JSON 200 untuk axios atau
  redirect menu untuk form browser; `GET /pelanggan?meja=...` redirect ke menu
  bila identity valid + meja sudah ada. Checkout: bila identity server ada,
  nama/phone **selalu** dari server dan discount payload ditimpa hanya bila
  `discountAccess() !== null` (eksplisit false dipertahankan); identity ada
  tetapi discount null → payload discount fallback dan di-bind; tanpa identity
  server → payload identity/discount dipakai dan di-bind. Riwayat memakai phone
  server valid + `rememberedOrderIds` fallback (`?phone=` diabaikan; phone
  invalid/null hanya remembered IDs). Identity/Menu/Cart/History hydrate/sync
  cache-only ke server; cache invalid/corrupt/empty-phone ditolak, Cart redirect
  entry dan tidak checkout, `CustomerCartPanel` mensyaratkan nama + phone valid
  sebelum checkout; table mismatch server vs cache tidak POST/reload, clear
  cache+cart, redirect sekali ke Identity dengan meja server; History reload
  `orders`/`filters`/`customer` setelah sync.
- Navigasi pelanggan: bottom nav <768px, top nav ≥768px; satu sumber tab
  `resources/js/features/customer/components/customerNav.ts` (`f6f57a8a`).
  Badge jumlah di cart bar dihapus (`f33d2132`).
- Katalog menu pelanggan memakai pagination/filter server-side
  (`customer.menu.data`, default 50 via `limits.customer_menu_per_page`) dan
  snapshot ID 60 detik (`customer.menu.snapshot`); klien menyimpan pool +
  cache hasil per filter key di memori dengan fast path scope lengkap dan
  generation guard. Filter memakai `FilterChips`; tidak ada payload katalog
  penuh di Inertia. Menu `index`/`data` fallback ke meja sesi saat query
  `meja`/`table` tidak dikirim dan UI menyembunyikan segmen meja bila nomor
  tidak diketahui.
- Halaman pesanan/struk terpadu `/pesanan/{order}` (`order.show`,
  `Receipt/Show`) melayani publik dan pemilik untuk tunai maupun QRIS;
  `public_id` adalah UUID v4 36 karakter dan tidak ada `receipt_token`,
  `receipt_footer`, halaman `QrisStatus`, atau halaman `Customer/Order/Status`
  terpisah. Payload `order` publik tidak memuat `phone` pelanggan maupun shared
  prop `customer`; props top-level `qrisProofEnabled`/`whatsappShareEnabled`
  mengikuti flag
  `qris_proof`/`receipt_whatsapp`. Tampilan publik read-only tanpa back/aksi
  pemilik/polling; satu-satunya aksi opsional adalah tombol share WhatsApp
  (`wa.me`) bila `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur.
  Navigasi/aksi pemilik bottom-only di `.receipt-page__actions` (tanpa top
  back; `.receipt-page__top`/`.receipt-page__back` dihapus): awaiting primary
  **Kembali ke Riwayat** + upload opsional QRIS hanya bila
  `qrisProofEnabled`; rejected proof-enabled primary **Upload Ulang Bukti** +
  secondary **Kembali ke Riwayat** (flag mati fallback **Kembali ke Riwayat**);
  `completed` primary **Pesan Lagi** + secondary **Kembali ke Riwayat**;
  `cancelled` **Kembali ke Riwayat** (tanpa banner "Pesanan Dibatalkan");
  accepted pending/processing/unpaid/default **Lihat Riwayat**; polling 15
  detik hanya pada status aktif non-rejected. Untuk QRIS, konfirmasi
  `qrisProofEnabled=true` tidak memanggil `qris-init` dan langsung menuju
  halaman unggah `/pelanggan/pesanan/{order}/pembayaran/qris` dengan order
  tetap `Draft` (`payment_method = null`); unggah bukti Draft adalah
  upload-and-submit atomik (`Draft → Submitted`, `qris_status =
  proof_submitted`, TTL di-reset), skip Draft memanggil `qris-init` lalu
  `/pesanan/{order}`; bila `qrisProofEnabled=false` Choose QRIS memanggil
  `qris-init` lalu langsung ke `/pesanan/{order}` (route unggah tetap 404);
  tunai ke `/pesanan/{order}`; setelah unggah/lewati bukti klien menuju
  `/pesanan/{order}`. `showChoose` hanya merender Draft (non-draft dialihkan ke
  `order.show`); `showQrisUpload` merender Draft pemilik serta
  submitted/pending belum diterima atau rejected. Setelah submit/upload sukses,
  `Choose`/`QrisUpload` menjaga kontrol tetap loading dan nonaktif selama
  navigasi Inertia (reset hanya saat error) (`0afef8de`). Riwayat memakai
  filter status server-side
  (`all|pending|processing|completed`, 10 baris/halaman, query string
  dipertahankan) dengan `Pagination` DS `.ds-pagination*` netral (tanpa
  `cashier-pagination` di nav; wrapper `.cashier-pagination` hanya
  `OrderHistory`); Detail membuka halaman pesanan di tab yang sama. Cart mobile
  memakai kartu ringkas satu baris padding `var(--space-2) var(--space-3)` (8px
  vertikal/12px horizontal) dengan urutan harga efektif, meta qty, lalu harga
  asli dicoret; jarak nama→harga 4px pada halaman dan aside (tinggi kartu
  diskon qty=2 ~95.84px, ≤100px test Playwright); kartu menu stabil saat
  menambah item pada pointer kasar.
- Chart data mining adalah spec JSON yang dirender widget Filament, bukan file
  gambar dan bukan surface React terpisah.

Detail: [ADR-0005](adr/0005-typescript-strict.md),
[ADR-0006](adr/0006-native-css-tokens.md),
[`docs/architecture/frontend.md`](architecture/frontend.md).

## 6. Filament

| Profil | Registrasi |
|---|---|
| `vps`/`vercel` | auto-discovery penuh (`discoverResources/Pages/Widgets`) |
| `android` | whitelist eksplisit: 7 resource, 4 page, 5 widget |

Android cut: customer/QR meja/user management/5 resource mining, 2 page
export/receipt settings, 22 widget mining + `AccountWidget`. Order dan cashier
history read-only. Detail: [ADR-0009](adr/0009-filament-whitelist-admin-lite.md)
dan [`docs/deployment/android.md`](deployment/android.md).

## 7. Data mining

```text
Filament action
  → DataMiningRunner (flag, capability, LimitGuard, QueryGuard)
  → dataset bounded via HTTP sinkron (POST /run, X-API-Key)
  → FastAPI stateless
  → payload v2 {summary, tables, charts spec, warnings}
  → datamining_runs.payload (completed/failed)
  → widget Filament
```

- `payload_schema_version` = 2; payload v1 lama tidak didukung.
- Chart data-only: `type`, `labels`, `datasets`, `options`; tanpa PNG/SVG/
  base64/path/file.
- Batas: summary + tables + charts < 256 KB; hard row < 1 MiB; 500 baris/tabel,
  100 rules, 365 titik/seri, 20 series/chart; `all_items` 44 subplot dipecah.
- Mining berjalan sinkron tanpa queue worker; kegagalan/timeout dicatat `failed`.
- Retensi 90 hari atau 3 run/tipe; `datamining:prune` hanya menghapus baris.
- Android hanya snapshot read-only `summary`/`tables`.

Detail: [ADR-0004](adr/0004-datamining-payload-v2.md).

## 8. Keamanan

- `SecurityHeaders` memasang CSP, `X-Frame-Options`, nosniff,
  Referrer-Policy, dan Permissions-Policy.
- Session cookie: `Secure`, `HttpOnly`, `SameSite=Lax`; `SESSION_ENCRYPT=true`
  di produksi server; Android `SESSION_SECURE_COOKIE=false` karena HTTP lokal.
- Rate limit login/API, CSRF, signed URL QRIS/export.
- Halaman pesanan/struk publik `/pesanan/{order}` memakai `public_id` UUID v4
  sebagai bearer capability tanpa expiry/signed URL; tidak ada `receipt_token`;
  payload publik tidak memuat `phone` pelanggan dan tampilan publik read-only
  (`isOwner` dari sesi server) dengan satu-satunya aksi opsional share WhatsApp
  bila flag `receipt_whatsapp` aktif dan `cafe.whatsapp_number` diatur; aksi
  QRIS mengikuti flag `qris_proof`.
- Secret hanya dari env/secret store: `APP_KEY`, `TURSO_AUTH_TOKEN`,
  `DATAMINING_API_KEY`, kredensial S3/R2, `CRON_SECRET`.
- SQLite tidak terenkripsi; enkripsi volume/host dan backup.
- Android no-login adalah risiko diterima (D8), bukan kontrol keamanan.

Detail: [`docs/architecture/security.md`](architecture/security.md),
[ADR-0007](adr/0007-android-13-no-login-risk.md), dan
[`docs/security/`](security/secrets.md).

## 9. Testing

| Lapisan | Tool | Status |
|---|---|---|
| PHPUnit SQLite file | `phpunit.xml` | Default PR; suite lokal terbaru 2026-12-31: **1728 test / 21345 assertion / 0 failure / 0 error / 6 skipped** (memory at `4c2486fd` 06:27.829, memory 232.50 MB; final file-DB clean rerun at `4c2486fd` 05:17.365, memory 232.50 MB; clean file-DB rerun alone setelah run paralel sempat transient AndroidBootstrapTest 500 yang tidak terulang; 6 skip = `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in `RUN_RACE_TESTS=1`); targeted customer 69/741, 13 test phone/invalid-session baru; sebelumnya lokal `490eea64` (historis, 2026-12-31): 1715 test / 21207 assertion / 6 skipped (memory 06:15.446, final file-DB 06:19.664, memory 230.50 MB; targeted identity 48/404, customer/order/payment/receipt 263/2815); sebelumnya lokal `af876b6e` (historis, 2026-12-31): 1697 test / 20990 assertion / 6 skipped (memory 04:29.898, memory 230.50 MB); sebelumnya lokal `4d566515`/`70b0f382` (historis, 2026-12-31): 1697 test / 20989 assertion / 6 skipped (memory 05:21.203, final file-DB 12:02.052, memory 230.50 MB, paralel dengan Playwright); sebelumnya lokal `3dad9df7` (historis, 2026-12-31): 1690 test / 20832 assertion / 6 skipped (memory 04:44.708, memory 230.50 MB); sebelumnya lokal `54499965` (historis, 2026-12-31): 1688 test / 20784 assertion / 6 skipped (memory 04:20.540, memory 230.50 MB; file-DB belum dijalankan ulang); sebelumnya lokal `c92ff373` (historis, 2026-12-17): 1686 test / 20724 assertion / 6 skipped (memory 05:47.382, file-DB 07:28.716 saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`); sebelumnya lokal `757de2e4`/`4f782c77` (historis): 1684 test / 20642 assertion / 6 skipped (file-DB 05:35.029, memory 230.50 MB, memory suite ±5m03s); sebelumnya lokal `0afef8de` (historis): 1674 test / 20148 assertion / 6 skipped, 06:16.911, memory 228.50 MB; sebelumnya lokal `6819403b` (historis): 1674 test / 20148 assertion / 6 skipped, 10:08.255, memory 230.50 MB; sebelumnya lokal `1af814f9` (historis): 1667 test / 20069 assertion / 6 skipped, 04:21.285, memory 230.50 MB; historis `47cc7266`: 1663 test / 20025 assertion / 6 skipped, 06:26.618, memory 228.50 MB; historis `a19552f0`: 1614 test / 18999 assertion / 0 failure / 0 error / 19 skipped, 12:44.708 (lokal, bukan klaim rilis) |
| PHPUnit SQLite memory | `phpunit.memory.xml` | PR PHP 8.4; testsuite sama |
| Vitest/RTL | `npm run test:unit` | **390 test di 34 file** (latest `4c2486fd`, 58.87s; parallel final run 81.08s historical; typecheck pass; mencakup identity server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard, penolakan cache invalid/corrupt/empty-phone, validasi checkout nama + phone valid, trim helper, hydration/sync Menu/Cart/History/Layout, `customerSession`, QRIS defer/upload/back/skip, bottom-only receipt nav, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, loading guard; sebelumnya 367/34 di `490eea64` 50.42s historis, frontend lane prior run 58.39s historical/parallel; 333/32 di `af876b6e` 67.66s historis, 74.24s di `1a26a4af`, 328/32 di `452ba01e` historis, 323/32 di `757de2e4` historis, 317/33 di `0afef8de` historis, 313/33 di `6819403b` historis, dan 299/32 pada 2026-12-15 historis); eslint/stylelint/prettier lulus per lane (hanya warning file ignored pre-existing); peringatan stderr React `preserveScroll` pre-existing/non-failing; threshold aktif; belum job CI |
| Playwright | `npm run test:e2e` | Lokal terakhir: **116 passed / 0 failed / 0 skipped** Chromium di `4c2486fd` (8.3m final rerun clean; run paralel pertama 115/116 karena satu timeout screenshot visual 5000ms dengan baseline byte-identical; targeted subset 9 passed; no spec/baseline changes), termasuk 2 regresi identity server-canonical (returning customer via Identity; cache-only sync di Riwayat; order lama muncul tanpa POST order baru) + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; axe 0 critical / 0 serious (32 skenario visual; 29 moderate); console errors kosong; CSS budget 20,540 B gzip (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded 71,340 B gzip (69.67 KB); build succeeded; evidence `.omo/evidence/ux/playwright-customer-session-lowfix/`. Previous lokal `4391f76e` (historis): 116/116 (5.7m), 2 regresi identity server-canonical, 7 spec berubah, CSS 20,540 B gzip, tanpa baseline berubah. Previous lokal `67f3921a` (historis): 114/114 (7.7m), bottom-only receipt nav, CSS budget 20,540 B gzip. Previous lokal `987b0b7b` (historis): 114/114 (366.19 s / 6.1m), e2e-critical 8/8, baseline berubah 1 `customer-cart-360.png`, CSS budget 20,602 B gzip. Previous lokal `757de2e4` (historis): 114/114 (340 s / 5.6m), e2e-critical 8/8, 8 baseline disegarkan, CSS budget 20,601 B gzip. Previous lokal `0afef8de` (historis): 114/114 (~415 s / 6.9m), no spec/baseline changes, CSS budget 20,544 B gzip, e2e-critical alur QRIS/pembayaran terpadu lulus. Historis `6819403b`: 114/114 (~490 s / 8.1m), CSS budget 20,573 B gzip, 8 baseline disegarkan, e2e-critical diadaptasi ke alur status QRIS terpadu. Historis: 107/107 di `d09e9103` dan `201e01ed`, 105/105 di `a19552f0`; PR Chromium, nightly semua browser |
| Turso contract | `phpunit.turso.xml` | Driver vendor + patch terpasang; butuh secret Turso; belum ada bukti PASS kontrak remote |
| Python mining | pytest | Stateless + parity |

Suite lokal terbaru 2026-12-31: **1728 test / 21345 assertion** (memory
`4c2486fd` 06:27.829, 232.50 MB; final file-DB clean rerun `4c2486fd` 05:17.365,
232.50 MB; clean rerun alone setelah run paralel sempat transient
AndroidBootstrapTest 500 yang tidak terulang), sebelumnya lokal `490eea64`
(historis; memory 06:15.446, final file-DB 06:19.664, 230.50 MB; 1715 test /
21207 assertion), sebelumnya lokal `af876b6e` (04:29.898 memory, 230.50 MB;
1697 test / 20990 assertion, historis), sebelumnya lokal `4d566515`/`70b0f382` (05:21.203 memory,
230.50 MB; final file-DB 12:02.052; 1697 test / 20989 assertion, historis),
sebelumnya lokal `3dad9df7` (04:44.708 memory, 230.50 MB;
1690 test / 20832 assertion, historis), sebelumnya lokal `54499965` (04:20.540
memory, 230.50 MB; 1688 test / 20784 assertion, historis), sebelumnya lokal
`c92ff373` (05:47.382 memory; 07:28.716 file-DB saat CSS-only `452ba01e`
mendarat di tengah run; 1686 test / 20724 assertion, historis),
sebelumnya lokal `757de2e4`/`4f782c77` (05:35.029 / ±5m03s; 1684 test / 20642 assertion),
`0afef8de` (06:16.911), `6819403b` (10:08.255), `1af814f9` (04:21.285), dan
`47cc7266` (06:26.618), serta historis `a19552f0` (12:44.708) berada di bawah
budget 900 s; evidence JUnit ada di operator machine (gitignored). Backend
coverage gate berjalan di CI (PCOV, 80% critical path).
Detail strategi dan gap ada di
[`docs/architecture/testing.md`](architecture/testing.md) dan perintah/gate
di [`docs/testing.md`](testing.md).

## 10. Keputusan arsitektur

| ADR | Keputusan |
|---|---|
| [0001](adr/0001-one-codebase-three-profiles.md) | Satu codebase, tiga profil |
| [0002](adr/0002-sqlite-turso-family.md) | SQLite file + Turso/libSQL |
| [0003](adr/0003-b-clean-23-create-only.md) | B-clean 23 create-only + additive |
| [0004](adr/0004-datamining-payload-v2.md) | Payload mining v2 data-only |
| [0005](adr/0005-typescript-strict.md) | TypeScript strict |
| [0006](adr/0006-native-css-tokens.md) | CSS native + token |
| [0007](adr/0007-android-13-no-login-risk.md) | Android 13+ tanpa login |
| [0008](adr/0008-customer-server-only.md) | Fitur pelanggan server-only |
| [0009](adr/0009-filament-whitelist-admin-lite.md) | Filament whitelist/admin-lite |
| [0010](adr/0010-vps-single-writer.md) | VPS single-writer |
| [0011](adr/0011-vercel-daemons-turso-blocked.md) | Vercel Daemons + Turso (status kini WAIVED — Hobby smoke only) |
| [0012](adr/0012-retention.md) | Retensi data |

Indeks ADR dan aturan penulisan ada di [`docs/adr/README.md`](adr/README.md).

## 11. Gap utama

- `vercel` hanya Hobby smoke: driver Turso/libSQL vendor + patch terpasang dan
  smoke deployment berjalan, tetapi kredensial S3/R2 belum diverifikasi,
  `queue=false`/`scheduler=false`, tanpa failover/PITR drill; status **WAIVED —
  Hobby smoke only**, bukan production-ready.
- `android` release APK sudah terverifikasi di SM-T225 (16 KB aligned), tetapi
  kiosk/DPC, production keystore, dan lost-device procedure belum ada; status
  **WAIVED — testing only**.
- `vps` belum diprovision; belum ada bukti live (`UNVERIFIED LIVE`).
- FormRequest belum menyeluruh; belum ada policy layer.
- Architecture test belum menjadi gate CI; backend coverage gate ada di CI
  tetapi angka aktualnya ada di artefak CI.
- Vitest belum menjadi job CI.
- Kontrak Turso remote belum punya bukti PASS, dan flake Playwright belum
  diaudit dengan retries 0.
- `tools/check-tests.sh`, `check-docs`, `check-migrations`, dan
  `tools/turso/check-install.sh` sudah exit 0 (2026-12-31 di `4c2486fd`:
  pre-docs-sync `check-docs` 60 active docs, 374 links, 0 broken, 453 inline
  paths, 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env
  keys; `check-migrations` 29 = 23+6; `check-install` exit 0; docs sync
  2026-12-31 di `4c2486fd`: 60 active docs, 374 links, 0 broken,
  453 inline paths, 105/9/113 env counts; sebelumnya `490eea64`
  pre-docs-sync 455 inline paths, docs sync 2026-12-31 di `4391f76e` 453
  inline paths; sebelumnya `af876b6e`, `67f3921a`/`70b0f382`, `3dad9df7`, dan
  2026-12-17); `tools/check-legacy-names.sh` masih exit 1.

## 12. Referensi

- [`docs/architecture/profiles.md`](architecture/profiles.md) — profil/gate.
- [`docs/architecture/backend.md`](architecture/backend.md) — layering.
- [`docs/architecture/frontend.md`](architecture/frontend.md) — frontend/CSS.
- [`docs/architecture/database.md`](architecture/database.md) — SQLite/Turso.
- [`docs/architecture/security.md`](architecture/security.md) — keamanan.
- [`docs/architecture/testing.md`](architecture/testing.md) — strategi test.
- [`docs/deployment/README.md`](deployment/README.md) — 3 profil.
- [`docs/testing.md`](testing.md) — perintah dan gate.
- [`docs/comment-style.md`](comment-style.md) — konvensi komentar.
- [`docs/acceptance.md`](acceptance.md) — sumber kebenaran verdict dan waiver.
