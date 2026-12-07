# Dependency dan upgrade

Dokumen ini mencatat versi dependency current, upgrade yang ditunda, dan cara
rollback. Diperbarui 8 Desember 2026. Tidak ada kredensial di dokumen ini.

Cakupan: PHP/Composer, JavaScript/npm, dan Python/FastAPI di `datamining/`.

## 1. Ringkasan

| Kelompok | Status current |
|---|---|
| Laravel | 13.45.0 |
| Filament | 5.12.5 |
| Inertia server | 3.8.0 |
| React / Inertia client | 19.3.1 / 3.11.0 |
| PHPUnit | 13.5.1 |
| Vite | 7.3.7 (Vite 8 ditunda) |
| ESLint | 9.39.5 (ESLint 10 ditunda) |
| OpenSpout | 4.33.0 (v5 ditunda) |
| Python data mining | 3.15.1 di image/CI |

Metode: versi dibaca dari `composer.lock`, `package-lock.json`,
`datamining/requirements.txt`, dan runtime lokal. Upgrade dependency tidak
otomatis menjalankan suite penuh; jalankan gate di `docs/testing.md` sebelum
rilis.

## 2. Runtime

| Komponen | Nilai | Sumber |
|---|---|---|
| PHP (CLI lokal) | 8.5.12 | `php -v` |
| PHP (constraint) | `^8.4` | `composer.json` |
| PHP (platform pin) | 8.4.28 | `composer.json` `config.platform.php` |
| PHP (image VPS) | 8.5.12 | `Dockerfile` (`php:8.5.12-fpm-alpine3.24`) |
| PHP (CI) | 8.4 dan 8.5 | `.github/workflows/ci.yml` |
| PHP (Android) | 8.4.28 | `nativephp/mobile` 4.9.0 |
| Node (lokal) | 26.13.0 | `node -v` |
| Node (engines) | `>=24.22.1` | `package.json` |
| Node (CI) | 24 | `.github/workflows/ci.yml` `NODE_VERSION` |
| Python (lokal) | 3.12.10 | `python --version` |
| Python (runtime/CI) | 3.15.1 | `datamining/Dockerfile`, `.github/workflows/ci.yml` |

Platform pin 8.4.28 menjaga `vendor/` cocok dengan runtime Android. Image VPS
memakai PHP 8.5.12. Perbedaan minor ini disengaja; jangan menurunkan constraint
`^8.4` tanpa gate parity.

## 3. Backend (Composer)

| Paket | Terpasang | Constraint | Status |
|---|---|---|---|
| `laravel/framework` | 13.45.0 | `^13.0` | current |
| `filament/filament` | 5.12.5 | `^5.0` | current |
| `inertiajs/inertia-laravel` | 3.8.0 | `^3.0` | current |
| `livewire/livewire` | 4.4.12 | transitif | current |
| `nativephp/mobile` | 4.9.0 | `4.9.0` (pin) | current |
| `nativephp/mobile-ui` | 0.11.0 | `^0.11` | current |
| `phpunit/phpunit` | 13.5.1 | dev | current |
| `phpunit/php-code-coverage` | 14.6.0 | dev | current |
| `nunomaduro/collision` | 8.9.6 | dev | current |
| `phpstan/phpstan` | 2.4.0 | dev | current |
| `openspout/openspout` | 4.33.0 | `^4.32` | **ditunda v5** |
| `intervention/image-laravel` | 4.x | `^4.1` | current |
| `tightenco/ziggy` | 2.x | `^2.6` | current |

Verifikasi (butuh jaringan):

```bash
composer outdated --direct
composer check-platform-reqs
composer validate --strict
```

## 4. Frontend (npm)

| Paket | Terpasang | Constraint | Status |
|---|---|---|---|
| `vite` | 7.3.7 | `^7.0.7` | **Vite 8 ditunda** |
| `eslint` | 9.39.5 | `^9.39.5` | **ESLint 10 ditunda** |
| `react` / `react-dom` | 19.3.1 | `^19.2.5` | current |
| `@inertiajs/react` | 3.11.0 | `^3.11.0` | current |
| `typescript` | 5.9.3 | dev | current |
| `tailwindcss` | 4.3.4 | `^4.0.0` | Filament saja |
| `@vitejs/plugin-react` | 5.2.0 | `^5.1.4` | current |
| `laravel-vite-plugin` | 2.1.0 | `^2.0.0` | current |
| `@base-ui/react` | 1.9.0 | `^1.4.1` | current (drawer/sheet) |

Verifikasi:

```bash
npm outdated
npm ls --depth=0
npm run lint
npm run typecheck
npm run build
```

## 5. Python (FastAPI)

| Berkas | Isi |
|---|---|
| `datamining/requirements.in` | sumber kebenaran: FastAPI 0.162.0, uvicorn 0.54.0, pandas 3.1.0, numpy 2.5.4, scikit-learn 1.9.1, Prophet 1.5.0, mlxtend 0.25.0 |
| `datamining/requirements.txt` | lock dengan hash; Starlette 1.9.0, Pydantic 2.14.1 |
| Runtime | `python:3.15.1-slim`; CI parity memakai image yang sama |

Python **stateless**: tidak ada dependency koneksi database, tidak ada adapter
libSQL/Turso, dan pipeline tidak menulis tabel aplikasi. Jangan menambah paket
database ke layanan mining.

Lock diregenerasi di image Python 3.15.1:

```bash
cd datamining
pip install pip-tools==7.6.2
pip-compile --generate-hashes --no-header \
    --output-file=requirements.txt requirements.in
grep -E '^(fastapi|starlette|pydantic)==' requirements.txt
```

Verifikasi:

```bash
PYTHONPATH=datamining/src:. python -m pytest datamining -q
pydocstyle --select=D100 datamining/src
```

## 6. Yang ditunda dan alasannya

| Paket | Ditunda ke | Alasan | Syarat naik |
|---|---|---|---|
| Vite | 8 | Rantai plugin (`@vitejs/plugin-react` 5, `laravel-vite-plugin` 2, `@tailwindcss/vite` 4) belum diverifikasi | build + Playwright hijau |
| ESLint | 10 | flat config dan peer range plugin | semua plugin mendukung, lint 0 error |
| OpenSpout | 5 | `AbstractXlsxExport` memakai API v4 | perubahan kode export + test XLSX |

Jangan menaikkan satu paket yang ditunda tanpa menutup syaratnya. Jangan
mengubah `.in` tanpa meregenerasi lock.

## 7. Rollback

`composer.lock` dan `package-lock.json` adalah sumber kebenaran versi.
Dependency upgrade tidak mengubah skema database.

**Composer**

```bash
git checkout -- composer.lock
composer install --no-interaction
php artisan optimize:clear
php artisan --version
```

**npm**

```bash
git checkout -- package-lock.json
npm ci
npm run build
```

**Python**

```bash
cd datamining
git checkout -- requirements.txt
docker compose -f docker-compose.vps.yml build datamining
```

Catatan:

- Jangan memakai `composer update` saat rollback.
- `vendor/` dan `node_modules/` tidak masuk version control; jalankan
  `composer install`/`npm ci` setelah checkout lock.
- Rollback Vercel mengembalikan kode, bukan data. Lihat
  [`docs/deployment/vercel.md`](deployment/vercel.md).
- Setelah rollback, `php artisan optimize:clear` agar config cache tidak
  menyimpan nilai versi sebelumnya.
- Bila boot gagal, periksa log dan `composer check-platform-reqs`; selisih
  platform PHP bisa menjadi penyebab.

## 8. Inkonsistensi yang tercatat

- Composer platform pin 8.4.28 (Android) vs PHP CLI lokal/image VPS 8.5.12.
- CI menguji PHP 8.4 dan 8.5; jangan menganggap satu leg saja cukup.
- Node lokal 26.13.0, CI 24, `engines >=24.22.1`. CI tetap di 24 sampai ada
  task upgrade Node tersendiri.
- Python lokal 3.12.10, runtime/CI 3.15.1. Selalu jalankan parity di container
  runtime.
- Versi di dokumen ini harus diselaraskan ulang setelah `composer update` atau
  `npm update`; jangan menyalin angka lama ke dokumen lain.
