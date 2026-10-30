# Dependency dan Upgrade

Dokumen ini mencatat versi dependency yang terpasang, hasil upgrade terakhir,
paket yang sengaja ditunda, dan cara rollback. Diperbarui 29 Oktober 2026.

Cakupan: PHP/Composer, JavaScript/npm, dan Python/FastAPI di `datamining/`.
Tidak ada kredensial di dokumen ini.

## 1. Ringkasan

| Kelompok | Status |
|---|---|
| Laravel | naik ke 13.39.0 |
| Filament | naik ke 5.11.0 (`filament/upgrade` 5.10.3 terpasang sebagai dev tool) |
| PHPUnit | naik ke 13.4.5 |
| symfony/mime | 8.1.10, ikut `laravel/framework` |
| Vite 8 | ditunda, masih 7.3.7 |
| ESLint 10 | ditunda, masih 9.39.5 |
| Node 26 | ditunda, mesin lokal masih 20.20.2, CI 24 |
| OpenSpout 5 | ditunda, masih 4.32.0 |
| FastAPI | 0.162.0 di `.in` dan lock, paritas data mining hijau |

Catatan metode: upgrade PHP/JS dijalankan lewat Composer dan npm. Verifikasi
penuh (suite PHPUnit, pytest, build Vite) **tidak** dijalankan dalam sesi
pembaruan dokumen ini. Yang diperiksa hanya versi terpasang dan
`tools/check-legacy-names.sh`. Jalankan gate di `docs/testing.md` sebelum rilis.

## 2. Runtime

| Komponen | Terpasang / dipakai | Sumber |
|---|---|---|
| PHP (CLI lokal) | 8.5.5 | `php -v` |
| PHP (target platform) | 8.5.12 | `composer.json` `config.platform.php`, `Dockerfile` (`php:8.5.12-fpm-alpine3.24`) |
| PHP (constraint) | `^8.5` | `composer.json` |
| PHP (CI) | 8.5 | `.github/workflows/ci.yml` `PHP_VERSION` |
| Node (lokal) | 20.20.2 | `node -v` |
| Node (engines) | `>=24.22.1` | `package.json` |
| Node (CI) | 24 | `ci.yml` `NODE_VERSION` |
| Python (lokal) | 3.12.3 | `python3 --version` |
| Python (runtime Docker) | 3.15.1 | `datamining/Dockerfile` (`python:3.15.1-slim`) |
| Python (CI parity) | 3.15.1 | container `python:3.15.1-slim` di `ci.yml` |
| Python (CI security scan) | 3.13 | `ci.yml` `PYTHON_SECURITY_VERSION` (`pip-audit`, `semgrep`) |

Selisih yang perlu diketahui: mesin pengembangan lokal belum memenuhi
`config.platform.php` (8.5.5 lawan 8.5.12) dan belum memenuhi
`package.json` `engines` (Node 20 lawan 24.22.1). Composer memakai nilai
platform untuk resolusi, sedangkan `composer check-platform-reqs` akan
melaporkan selisih PHP tersebut. CI dan image Docker sudah di angka target.

## 3. Backend (Composer)

Versi diambil dari `composer.lock` dan `php artisan --version`.

| Paket | Terpasang | Jalur target | Status |
|---|---|---|---|
| `laravel/framework` | 13.39.0 | 13.x terbaru | sudah di jalur terbaru |
| `filament/filament` | 5.11.0 | 5.x terbaru | sudah di jalur terbaru |
| `phpunit/phpunit` | 13.4.5 | 13.x terbaru | sudah di jalur terbaru |
| `phpunit/php-code-coverage` | 14.4.1 | ikut PHPUnit 13 | otomatis |
| `nunomaduro/collision` | 8.9.5 | 8.x | otomatis |
| `symfony/mime` | 8.1.10 | 8.1.x | sudah di jalur terbaru |
| `symfony/http-foundation` | 8.1.10 | 8.1.x | ikut framework |
| `openspout/openspout` | 4.32.0 | 5.x | **ditunda** |
| `inertiajs/inertia-laravel` | `^3.0` | 3.x | tidak berubah |
| `tightenco/ziggy` | `^2.6` | 2.x | tidak berubah |

Catatan: `symfony/mime` bukan dependency langsung. Versi 8.1.10 masuk lewat
`laravel/framework` (dan dipakai untuk validasi unggahan berkas), jadi
menaikkannya dilakukan dengan memperbarui lock, bukan menambah baris di
`composer.json`.

Verifikasi ulang (butuh jaringan):

```bash
composer outdated --direct
composer check-platform-reqs
composer validate --strict
```

## 4. Frontend (npm)

Versi terpasang dibaca dari `node_modules` dan `package.json`.

| Paket | Terpasang | Constraint | Status |
|---|---|---|---|
| `vite` | 7.3.7 | `^7.0.7` | **ditunda ke 8** |
| `eslint` | 9.39.5 | `^9.39.5` | **ditunda ke 10** |
| `@eslint/js` | 9.39.5 | `^9.39.5` | ikut ESLint |
| `@vitejs/plugin-react` | 5.2.0 | `^5.1.4` | tidak berubah |
| `laravel-vite-plugin` | 2.1.0 | `^2.0.0` | tidak berubah |
| `tailwindcss` | 4.3.3 | `^4.0.0` | dipertahankan sampai Filament dan login selesai migrasi |
| `react` / `react-dom` | 19.3.1 | `^19.2.5` | tidak berubah |
| `@inertiajs/react` | 3.9.1 | `^3.7.1` | tidak berubah |
| `@base-ui/react` | 1.9.0 | `^1.4.1` | tidak berubah, dipakai drawer/sheet kasir |

Verifikasi ulang:

```bash
npm outdated
npm ls --depth=0
npm run lint
npm run build
```

## 5. Python (FastAPI)

| Berkas | Versi FastAPI | Keterangan |
|---|---|---|
| `datamining/requirements.in` | 0.162.0 | sumber kebenaran |
| `datamining/requirements.txt` | 0.162.0 | lock dengan hash, diregenerasi 29 Oktober 2026 |
| venv lokal | tidak terpasang | cek runtime dilakukan di image `mining` |

Patch FastAPI 0.162.0 tidak memerlukan kenaikan Starlette atau Pydantic:
`fastapi==0.162.0` masih meminta `starlette>=0.46.0` dan `pydantic>=2.9.0`,
sedangkan lock sudah berisi Starlette 1.9.0 dan Pydantic 2.14.1.

Lock diregenerasi di image `minepos-datamining` (Python 3.15.1, sama dengan
`datamining/Dockerfile`) memakai `pip-tools==7.6.2`. Lock lama dipakai sebagai
constraint sehingga paket lain tidak ikut naik; header satu baris dipertahankan
lewat `--no-header` lalu ditulis ulang secara manual:

```bash
cd datamining
pip install pip-tools==7.6.2
pip-compile --generate-hashes --no-header --output-file=requirements.txt requirements.in
grep -E '^(fastapi|starlette|pydantic)==' requirements.txt
```

Diff lock hanya berisi:

- `fastapi` 0.161.0 → 0.162.0 (dua hash wheel + sdist ikut berubah);
- `PyMySQL` → `pymysql` (ejaan kanonis dari pip-compile, versi dan hash sama;
  entri ini sudah ditambahkan ke `.in` oleh perubahan portabilitas DB);
- format komentar `# via` (pip-tools 7.6.2 menulis satu baris untuk satu sumber).

Tidak ada paket yang ditambah, dihapus, atau berubah versi: 41 paket sebelum
dan sesudah. Verifikasi runtime dan paritas:

```bash
cd datamining
PYTHONPATH=. python -c "import api, fastapi, starlette, pydantic; print(fastapi.__version__, starlette.__version__, pydantic.VERSION)"
PYTHONPATH=. python -m pytest -q test_db_portability.py test_pipeline_parity.py \
  test_optimization_parity.py test_kmeans_parity.py
```

Hasil 29 Oktober 2026: FastAPI 0.162.0, Starlette 1.9.0, Pydantic 2.14.1;
`import datamining.api` berhasil; 22 test lulus dalam 63,60 detik. Rebuild
image `mining` sebelum deploy. Versi Python lain yang ikut terkunci:
`uvicorn` 0.54.0, `pandas` 3.1.0, `numpy` 2.5.4, `scikit-learn` 1.9.1,
`prophet` 1.5.0, `mlxtend` 0.25.0, `pymysql` 1.1.2.

Sejak 30 Oktober 2026, CI parity berjalan di container `python:3.15.1-slim`
(sama dengan image runtime). Probe wheel `python:3.15.2-slim` menunjukkan
pandas, scikit-learn, Prophet, mlxtend, numpy, dan scipy sudah punya wheel
`cp315`; runtime tetap 3.15.1 sampai ada task upgrade tersendiri. Lazy import,
angka import/RSS, dan perintah reproduksi ada di
[`datamining/runtime-lazy-imports.md`](datamining/runtime-lazy-imports.md).

## 6. Yang ditunda dan alasannya

| Paket | Ditunda ke | Alasan | Syarat untuk naik |
|---|---|---|---|
| Vite | 8 | Rantai plugin (`@vitejs/plugin-react` 5, `laravel-vite-plugin` 2, `@tailwindcss/vite` 4) belum diverifikasi di Vite 8. `npm run build` adalah gate rilis | Semua plugin menyatakan dukungan Vite 8, build dan Playwright smoke hijau |
| ESLint | 10 | Perubahan flat config dan peer range `eslint-plugin-react` / `eslint-plugin-react-hooks` / `eslint-plugin-react-refresh` | Semua plugin mendukung ESLint 10, `npm run lint` 0 error |
| Node | 26 | `engines` baru `>=24.22.1`, CI memakai 24, mesin lokal 20.20.2. Naik ke 26 harus serentak di tiga tempat | `engines`, `NODE_VERSION` di CI, dan mesin dev disamakan dulu |
| OpenSpout | 5 | `app/Exports/AbstractXlsxExport.php` memakai API v4 (`Writer\XLSX\Writer`, `Common\Entity\Row`, `Writer\XLSX\Options`). Upgrade butuh perubahan kode export | Ada tiket khusus export, uji unduhan XLSX dan CSV |

Aturan: jangan menaikkan satu paket ditunda tanpa menutup syarat di kolom
terakhir. Perubahan setengah jalan (misalnya `.in` naik tetapi lock tidak)
menghasilkan build yang versinya tidak sesuai dokumen.

## 7. Rollback

Prinsip: `composer.lock` dan `package-lock.json` adalah sumber kebenaran versi.
Tidak ada migrasi database di paket upgrade ini, jadi rollback tidak menyentuh
skema.

**Composer**

```bash
# Kembalikan lock ke revisi sebelumnya, lalu pasang ulang dari lock.
git checkout -- composer.lock
composer install --no-interaction
php artisan config:clear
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
docker compose build mining   # atau rebuild image mining di Vercel
```

Catatan rollback:

- Jangan memakai `composer update` saat rollback, itu justru menaikkan ulang.
- `vendor/` dan `node_modules/` tidak masuk version control, jadi wajib
  `composer install` / `npm ci` setelah checkout lock.
- Rollback Vercel mengembalikan kode, bukan data. Untuk profil `prod-tidb`,
  lihat `docs/deployment/tidb-vercel.md`.
- Setelah rollback, jalankan ulang `php artisan optimize:clear` agar config
  cache tidak menyimpan nilai dari versi sebelumnya.
- Bila rollback dilakukan karena kegagalan boot, periksa `storage/logs` dan
  `composer check-platform-reqs` lebih dulu, karena selisih PHP platform bisa
  menjadi penyebab, bukan versi paket.

## 8. Inkonsistensi yang tercatat

- `composer.json` mematok platform PHP 8.5.12, CLI lokal 8.5.5.
- `package.json` `engines` menuntut Node `>=24.22.1`, mesin lokal 20.20.2,
  CI 24.
- `CLAUDE.md` masih menulis React 18 dan Inertia v2, padahal terpasang React
  19.3.1 dan `@inertiajs/react` 3.9.1. Dokumen itu belum diperbarui.
