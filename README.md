# MinePOS

Sistem POS kafe (studi kasus STIE Totalwin Semarang): satu codebase Laravel
untuk kasir, pelanggan, admin, dan data mining, dengan tiga profil deployment:
`vps`, `vercel`, dan `android`.

## Profil Deployment

| Profil | Database | Status gate | Catatan |
|---|---|---|---|
| `vps` | SQLite `/data/database.sqlite` | **UNVERIFIED LIVE** | NGINX + PHP-FPM; belum dibuktikan live. |
| `vercel` | Turso/libSQL | **WAIVED — Hobby smoke only** | Smoke Hobby; ganti password demo sebelum handover. Bukan production-ready. |
| `android` | SQLite app storage | **WAIVED — testing only** | NativePHP; tanpa login/PIN (auto-login owner) = risiko diterima. |

- `APP_PROFILE` wajib di produksi; nilai valid `vps`, `vercel`, `android`.
  Nilai tidak dikenal fail closed saat boot.
- Kontrak Turso (`phpunit.turso.xml`) **UNVERIFIED / belum PASS**; jangan
  dianggap terbukti.
- Status di atas adalah status gate, bukan klaim deploy live.

## Tech Stack

- Laravel 13, PHP 8.4–8.5, Filament 5 (Livewire 4)
- React 19 + Inertia 3 + TypeScript, Vite 7, Node 24
- Native CSS + token; Tailwind 4 hanya untuk Filament
- SQLite (VPS/local/Android) dan Turso/libSQL (Vercel)
- Python 3.15 + FastAPI stateless untuk data mining (payload v2)

Tidak ada driver database di luar keluarga SQLite.

## Setup Lokal

```bash
composer install
npm install

cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
# Opsional, hanya local/testing:
# php artisan migrate:fresh --seed

npm run dev        # atau: npm run build
php artisan serve  # terminal lain
```

Demo seed (`migrate:fresh --seed`) membuat akun:

| Akun | Peran |
|---|---|
| `admin@minepos.com` | admin |
| `kasir@minepos.com` | kasir |
| `siti@minepos.com` | kasir |
| `budi@minepos.com` | kasir |

Password demo konstan `password` kecuali `DEMO_PASSWORD` diatur saat seeding.
**Jangan pernah menjalankan demo seed di produksi.** Produksi memakai
`ProductionSeeder` dan wajib menyetel `MINE_OWNER_PASSWORD`.

## Rute Utama

| Area | URL |
|---|---|
| Admin Filament | `/admin` |
| Login kasir | `/kasir/login` |
| Dasbor kasir | `/kasir/dasbor` |
| Pesanan baru | `/kasir/pesanan-baru` |
| Pesanan aktif | `/kasir/pesanan-aktif` |
| Riwayat pesanan | `/kasir/riwayat-pesanan` |
| Pelanggan | `/pelanggan/menu` |
| Struk/pesanan terpadu | `/pesanan/{public_id}` |

`/pesanan/{public_id}` memakai UUID v4 `public_id`: pemilik melihat sebagai
owner, publik hanya read-only.

## Perilaku Penting

- **Identitas pelanggan:** sesi server adalah sumber kanonik; telepon wajib
  10–15 digit. `sessionStorage` hanya cache UI. Prop `customer` hanya
  dibagikan ke route `customer.*`.
- **QRIS:** pesanan tetap `Draft` sampai bukti diunggah atau pembayaran
  dikonfirmasi lewat jalur lewati (skip); setelah itu `Submitted`.
- **Struk terpadu:** satu halaman `/pesanan/{uuid}` untuk publik dan pemilik;
  Draft milik publik 404.
- **Feature flag:** `customer_web`, `customer_api`, `qris_proof`,
  `receipt_whatsapp`, `datamining`, `exports`; baca lewat `Feature::enabled()`.
- **Data mining v2:** stateless, data-only spec JSON; tidak menulis database
  aplikasi.

## Android (Cut Summary)

Android (`testing only`) memotong customer web/API, halaman publik
`/pesanan/*`/WhatsApp, upload gambar, bukti QRIS, export, run data mining, QR
meja, user management, dan printer. Panel admin memakai whitelist Filament.
Tanpa login/PIN aplikasi: auto-login owner, sehingga perangkat unlocked memberi
akses penuh (risiko diterima).

## Perintah

```bash
php artisan profile:check
php artisan db:doctor
php artisan migrate:status

# Test
php vendor/bin/phpunit -c phpunit.memory.xml
touch database/testing.sqlite && php vendor/bin/phpunit -c phpunit.xml
npx vitest run
PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium

# Frontend & style
npm run typecheck
npm run build
npm run lint
composer lint

# Guard
bash tools/check-tests.sh
bash tools/check-migrations.sh
bash tools/turso/check-install.sh
```

## Struktur Singkat

```text
app/                  # Actions, Services, Models, Http, Filament, Profiles, Support
resources/js/         # Pages shell, features (cashier/customer/receipt), components
database/migrations/  # 23 create-only + 6 additive = 29
database/seeders/     # demo/local vs ProductionSeeder
datamining/           # FastAPI stateless
docker/               # VPS/Android/Vercel entrypoint + monitoring
tests/                # PHPUnit + Playwright
```

## Tim

- **Ivan**: Fullstack Transaction
- **Nio**: Fullstack Inventory
- **Ruben**: Data Mining & FastAPI
