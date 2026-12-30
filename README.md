# MinePOS: Sistem Point of Sale

Sistem POS untuk kafe (studi kasus MinePOS STIE Totalwin Semarang). Satu
codebase Laravel dengan **tiga profil deployment**: `vps`, `vercel`, dan
`android`. Perbedaan profil adalah komposisi konfigurasi, bukan fork kode.

**Fase aktif:** transaksi kasir + pelanggan, panel admin Filament, data mining,
dan modernisasi SQLite/Turso.

---

## Tech Stack

| Layer | Teknologi |
|---|---|
| Backend | Laravel 13 (13.40), PHP 8.4–8.5 |
| Admin Panel | Filament 5.11 (Livewire 4) |
| Frontend | React 19.3 + Inertia 3.11, TypeScript |
| CSS | Native CSS + token; Tailwind 4 hanya untuk Filament |
| Build | Vite 7, Node 24 (engines `>=24.22.1`) |
| Database | SQLite (VPS/local/Android), Turso/libSQL (Vercel) |
| Queue/scheduler | Database queue; worker + `schedule:work` per profil server |
| Auth | Session multi-guard (`web`/`admin`); Android auto-login owner |
| Data Mining | Python 3.15 + FastAPI stateless, payload v2 data-only |
| Payment | Manual (tunai/QRIS) |
| Deployment | Docker Compose (VPS), Vercel container (draft), NativePHP (draft) |

Tidak ada driver database di luar keluarga SQLite. Chart data mining adalah
spec JSON di `datamining_runs.payload`, bukan file gambar.

---

## Profil Deployment

| Profil | Database | Runtime | Status | Dokumen |
|---|---|---|---|---|
| `vps` | SQLite `/data/database.sqlite` | NGINX + PHP-FPM 8.5.12 | **UNVERIFIED LIVE** | [docs/deployment/vps.md](docs/deployment/vps.md) |
| `vercel` | Turso/libSQL | FrankenPHP + daemon | **WAIVED — Hobby smoke only** | [docs/deployment/vercel.md](docs/deployment/vercel.md) |
| `android` | SQLite app storage | NativePHP 4.9.0 / PHP 8.4.28 | **WAIVED — testing only** | [docs/deployment/android.md](docs/deployment/android.md) |

`APP_PROFILE` wajib di produksi. Nilai valid: `vps`, `vercel`, `android`.
Profil tidak dikenal fail closed saat boot.

Status di atas adalah status gate, bukan klaim deploy. VPS belum diprovision;
Vercel hanya Hobby smoke dengan Turso; release APK Android terverifikasi di
SM-T225 untuk testing saja.

---

## Cara Install (local)

```bash
# 1. Dependency
composer install
npm install

# 2. Environment
cp .env.example .env
php artisan key:generate

# 3. Database SQLite lokal
touch database/database.sqlite
php artisan migrate
# Opsional data demo (hanya local/testing):
# php artisan migrate:fresh --seed

# 4. Build frontend
npm run dev
# atau: npm run build
```

Jalankan `php artisan serve` di terminal lain. Login admin pertama:

```bash
php artisan make:filament-user
```

Seed demo (`migrate:fresh --seed`, hanya local/testing) membuat `admin@minepos.com`
dan tiga akun kasir demo dengan password konstan `password`, kecuali `DEMO_PASSWORD`
diatur saat seeding. Jangan memakai `DatabaseSeeder`/`DemoCafeSeeder`/`UserSeeder`
di produksi. Instalasi produksi memakai `ProductionSeeder` dengan `MINE_OWNER_PASSWORD`.

---

## Perintah Penting

```bash
# Profil dan database
php artisan profile:check
php artisan db:doctor
php artisan migrate:status

# Test (default file-backed SQLite; buat file dulu)
touch database/testing.sqlite
php artisan test
vendor/bin/phpunit -c phpunit.memory.xml

# Frontend
npm run lint
npm run typecheck
npm run build

# Code style
composer lint
```

Kontrak Turso (`phpunit.turso.xml`) belum punya bukti PASS; driver libSQL
vendor + patch terpasang, tetapi secret/instance Turso belum tersedia. Jangan
melaporkannya sebagai PASS.

---

## Struktur Singkat

```text
app/
├── Actions, Services, Models, Policies
├── Filament/{Resources,Pages,Widgets}
├── Http/{Controllers,Middleware,Requests}
├── Profiles/{Profile,ProfileManager}
├── Providers/ProfileServiceProvider
└── Support/{DbDialect,LimitGuard,QueryGuard,...}

resources/js/
├── Pages/            # shell Inertia tipis
├── features/         # cashier, customer, receipt
└── components/       # design system + UI

database/migrations/  # 23 create-only + 6 additive (29)
database/migrations-archive/  # 3 data migration lama
datamining/           # FastAPI stateless
docs/                 # dokumentasi + indeks
```

Arsitektur lengkap: [docs/architecture.md](docs/architecture.md). Indeks
dokumentasi dengan owner/status/last_verified: [docs/README.md](docs/README.md).

---

## Halaman Utama

| Area | URL |
|---|---|
| Admin Filament | `/admin` |
| Login kasir | `/kasir/login` |
| Dashboard kasir | `/kasir/dasbor` |
| Pesanan baru | `/kasir/pesanan-baru` |
| Pesanan aktif | `/kasir/pesanan-aktif` |
| Riwayat pesanan | `/kasir/riwayat-pesanan` |
| Pelanggan | `/pelanggan/menu` |
| Halaman pesanan/struk publik | `/pesanan/{public_id}` |

Android memotong customer web/API, halaman pesanan publik `/pesanan/*`,
upload gambar/QRIS proof, export, dan run data mining. Panel Android memakai
Filament whitelist.

---

## Data Mining

Layanan FastAPI di `datamining/` bersifat stateless: Laravel mengirim dataset
bounded, Python mengembalikan `summary`/`tables`/`charts` spec JSON
(`payload_schema_version` 2), dan tidak menulis database. Widget Filament
merender chart dari spec data-only; tidak ada PNG/SVG/base64.

Run disimpan di `datamining_runs` dengan retensi 90 hari atau 3 run/tipe.
Payload v1 lama tidak didukung; data dev direset dengan `migrate:fresh --seed`.

---

## Tim

- **Ivan**: Fullstack Transaction
- **Nio**: Fullstack Inventory
- **Ruben**: Data Mining & FastAPI
