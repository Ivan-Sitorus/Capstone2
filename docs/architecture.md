# Arsitektur MinePOS

Dokumen ini menjelaskan arsitektur current: satu codebase Laravel dengan tiga
profil deployment, database keluarga SQLite, frontend TypeScript, dan layanan
data mining stateless.

## 1. Profil

Satu codebase, tiga profil. Perbedaan profil adalah komposisi konfigurasi,
bukan fork controller/service/model.

```text
┌────────────────────────── SHARED CORE ──────────────────────────┐
│ app/Actions, Services, Models, Policies, Enums                  │
│ app/Filament/{Resources,Pages,Widgets}                          │
│ resources/js (TypeScript + native CSS token)                    │
│ routes/web.php, routes/customer-*.php, routes/console.php       │
│ database/migrations (23 create-only + additive)                 │
└──────────────────────────────┬──────────────────────────────────┘
                               │
┌──────────────────────────────▼──────────────────────────────────┐
│ PROFILE LAYER                                                   │
│ app/Profiles/Profile + ProfileManager                           │
│ config/profiles.php + config/features.php                       │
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

`config/profiles.php` memuat 13 capability per profil. `config/features.php`
hanya enam kill switch dan tidak boleh menyalakan fitur yang dipotong profil.
`APP_PROFILE` adalah satu-satunya sumber profil; nilai tidak dikenal fail
closed.

Status: `vps` **UNVERIFIED LIVE**, `vercel` **BLOCKED**, `android` **BLOCKED**.
Detail: [`docs/deployment/`](deployment/README.md).

## 2. Layering backend

```text
Controller / Filament / Livewire
        ↓
Action (satu use case + batas transaksi)
        ↓
Service (kemampuan domain reusable)
        ↓
Model / DB / queue
```

| Kebutuhan | Pakai | Aturan |
|---|---|---|
| Satu use case/command | **Action** | satu method publik, stateless, batas transaksi, boleh memanggil Service |
| Kemampuan domain reusable | **Service** | beberapa method, stateless, tidak membuka transaksi default |
| Invariant entity | **Model/value object** | dekat data, mis. `Order::recalculatePaymentStatus()` |
| Authorization | **Policy** | tidak disembunyikan di Action/Service |
| Pekerjaan async | **Job** | idempotent, timeout/queue eksplisit |
| CRUD admin | **Filament Resource** | tidak perlu ceremony Action/Service |

Aturan:

- Controller/Filament hanya validasi input, panggil Action/Service, petakan
  response. Tidak ada penulisan order/stok langsung.
- Action tidak memanggil Action lain; ekstrak langkah bersama ke Service.
- Transaksi ditentukan oleh Action atau method Service yang menulis beberapa
  tabel. Service read-only tidak membuka transaksi.
- SQLite tidak punya row lock. Gunakan transaksi pendek, conditional update,
  unique index, dan retry terbatas untuk `SQLITE_BUSY`.
- Jangan menambah `app/Domain`, repository layer, atau DDD penuh.

## 3. Database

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
  engine.
- 23 create-only baseline + migrasi additive; tanpa data-writing migration.
- Python data mining tidak membuka database; Laravel mengirim dataset bounded.

Detail: [`docs/database-portability.md`](database-portability.md),
[`docs/migrations-baseline.md`](migrations-baseline.md),
[`docs/backup-restore.md`](backup-restore.md).

## 4. Frontend

```text
resources/js/
├── Pages/                 # shell Inertia tipis (.tsx)
├── features/
│   ├── cashier/{components,hooks,pages,types}
│   ├── customer/{components,hooks,store,pages,types}
│   └── receipt/pages
├── components/            # design system + UI
├── layouts/, hooks/, lib/
├── app.tsx                # entry Vite
└── bootstrap.ts           # axios/Ziggy
```

- React 19 + Inertia 3 + TypeScript; `npm run typecheck` wajib.
- Halaman `Pages` hanya re-export fitur; logika ada di `features`.
- CSS: native CSS + token di `resources/css/system`; komponen `.ds-*`.
  Filament tetap Tailwind; tidak ada framework CSS lain di halaman React.
- State cart memakai Zustand; tidak ada offline store browser.
- Chart data mining adalah spec JSON yang dirender widget Filament, bukan file
  gambar dan bukan surface React terpisah.

## 5. Filament

| Profil | Registrasi |
|---|---|
| `vps`/`vercel` | auto-discovery penuh (`discoverResources/Pages/Widgets`) |
| `android` | whitelist eksplisit: 7 resource, 3 page + snapshot, 5 widget |

Android cut: customer/QR meja/user management/5 resource mining, 2 page
export/receipt settings, 22 widget mining + `AccountWidget`. Order dan cashier
history read-only. Detail: [`docs/deployment/android.md`](deployment/android.md).

## 6. Data mining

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
- Retensi 90 hari atau 3 run/tipe; `datamining:prune` hanya baris.
- Android hanya snapshot read-only `summary`/`tables`.

## 7. Keamanan

- `SecurityHeaders` (CSP, X-Frame-Options, nosniff, Referrer-Policy,
  Permissions-Policy) untuk web/error response.
- Session cookie: `Secure`, `HttpOnly`, `SameSite=Lax`; `SESSION_ENCRYPT=true`
  di produksi server; Android `SESSION_SECURE_COOKIE=false` karena lokal.
- Rate limit login/API, CSRF, signed URL QRIS/export, policy ownership.
- Secret hanya dari env/secret store: `APP_KEY`, `TURSO_AUTH_TOKEN`,
  `DATAMINING_API_KEY`, kredensial S3/R2, password owner.
- SQLite tidak terenkripsi; enkripsi volume/host dan backup.
- Android no-login adalah risiko diterima (D8), bukan kontrol keamanan.
  Detail: [`docs/deployment/android.md`](deployment/android.md).

## 8. Testing

- PHPUnit default file-backed SQLite (`phpunit.xml`); subset memory
  (`phpunit.memory.xml`); kontrak Turso (`phpunit.turso.xml`, BLOCKED).
- CI PHP 8.4/8.5, Node 24, Python 3.15.1; security scan; Turso nightly/manual.
- Playwright smoke, k6 load, guard `tools/check-legacy-names.sh` dan
  `tools/check-tests.sh`.
- Detail: [`docs/testing.md`](testing.md).

## 9. Referensi

- [`docs/deployment/README.md`](deployment/README.md) — 3 profil.
- [`docs/database-portability.md`](database-portability.md) — SQLite/libSQL.
- [`docs/migrations-baseline.md`](migrations-baseline.md) — B-clean.
- [`docs/comment-style.md`](comment-style.md) — konvensi komentar.
- [`docs/export.md`](export.md) — format export.
- [`docs/receivables.md`](receivables.md) — ledger piutang.
