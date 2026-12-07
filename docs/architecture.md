# Arsitektur MinePOS

Dokumen ini adalah ringkasan arsitektur current dan pintu masuk ke dokumen
detail. MinePOS adalah satu codebase Laravel 13 dengan tiga profil deployment,
database keluarga SQLite, frontend TypeScript, panel Filament, dan layanan
data mining stateless.

**Status:** dokumen ini tidak menyatakan deployment live. `vps`
**UNVERIFIED LIVE**, `vercel` **BLOCKED**, `android` **BLOCKED**. Bukti dan
runbook ada di [`docs/deployment/README.md`](deployment/README.md).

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
│ database queue │   │ daemon + cron    │   │ sync queue         │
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
| `vercel` | FrankenPHP container | Turso/libSQL | **BLOCKED** |
| `android` | NativePHP 4.9.0 + PHP 8.4.28 | SQLite app storage | **BLOCKED** |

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
- 23 create-only baseline + 6 migrasi additive; tanpa data-writing migration.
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
  → RunDataMiningJob (queue datamining)
  → dataset bounded via HTTP
  → FastAPI stateless
  → payload v2 {summary, tables, charts spec, warnings}
  → datamining_runs.payload
  → widget Filament
```

- `payload_schema_version` = 2; payload v1 lama tidak didukung.
- Chart data-only: `type`, `labels`, `datasets`, `options`; tanpa PNG/SVG/
  base64/path/file.
- Batas: summary + tables + charts < 256 KB; hard row < 1 MiB; 500 baris/tabel,
  100 rules, 365 titik/seri, 20 series/chart; `all_items` 44 subplot dipecah.
- Retensi 90 hari atau 3 run/tipe; `datamining:prune` hanya menghapus baris.
- Android hanya snapshot read-only `summary`/`tables`.

Detail: [ADR-0004](adr/0004-datamining-payload-v2.md).

## 8. Keamanan

- `SecurityHeaders` memasang CSP, `X-Frame-Options`, nosniff,
  Referrer-Policy, dan Permissions-Policy.
- Session cookie: `Secure`, `HttpOnly`, `SameSite=Lax`; `SESSION_ENCRYPT=true`
  di produksi server; Android `SESSION_SECURE_COOKIE=false` karena HTTP lokal.
- Rate limit login/API, CSRF, signed URL QRIS/export.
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
| PHPUnit SQLite file | `phpunit.xml` | Default PR |
| PHPUnit SQLite memory | `phpunit.memory.xml` | PR PHP 8.4; testsuite sama |
| Vitest/RTL | `npm run test:unit` | 231 test, threshold aktif; belum job CI |
| Playwright | `npm run test:e2e` | Tersedia; PR Chromium, nightly semua browser |
| Turso contract | `phpunit.turso.xml` | **BLOCKED** |
| Python mining | pytest | Stateless + parity |

Tidak ada klaim full-suite PASS. Runtime budget 900 s masih berisiko; backend
coverage belum terukur. Detail strategi dan gap ada di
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
| [0011](adr/0011-vercel-daemons-turso-blocked.md) | Vercel Daemons/Turso blocked |
| [0012](adr/0012-retention.md) | Retensi data |

Indeks ADR dan aturan penulisan ada di [`docs/adr/README.md`](adr/README.md).

## 11. Gap utama

- `vercel` belum memiliki driver Turso, adapter S3/R2, daemon, atau project.
- `android` belum memiliki paket NativePHP, APK, atau uji perangkat.
- `vps` belum diprovision; belum ada bukti live.
- FormRequest belum menyeluruh; belum ada policy layer.
- Backend coverage belum terukur; architecture test belum menjadi gate CI.
- Vitest belum menjadi job CI.
- Turso contract, Android device test, dan Playwright flake audit belum
  dijalankan sebagai gate.
- Guard test (`tools/check-tests.sh`, `tools/check-legacy-names.sh`) masih
  merah per 2026-12-08.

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
