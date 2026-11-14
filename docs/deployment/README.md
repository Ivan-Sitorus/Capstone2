# Dokumentasi deployment MinePOS

Indeks profil deployment dan status gate. Semua dokumen di folder ini
menjelaskan konfigurasi dan runbook. Verifikasi live hanya dicatat bila benar
benar dijalankan.

## Profil

| Profil | Database | Target | Fitur | Dokumen |
|---|---|---|---|---|
| `prod-postgres` | PostgreSQL 18 | VPS / LAN kafe | semua | [lan-vps.md](lan-vps.md) |
| `prod-tidb` | TiDB Cloud Starter | Vercel | semua, analytics berat perlu gate | [tidb-vercel.md](tidb-vercel.md) |
| `lite-sqlite` | SQLite | satu server kecil / mini-PC | semua, concurrency terbatas | [lite-sqlite.md](lite-sqlite.md) |
| `nativephp-lite` | SQLite | satu tablet Android | fitur inti, cut list | [../nativephp-cut-features.md](../nativephp-cut-features.md) |

## Pola Compose: base + override (dev) + prod

Konfigurasi Docker dipisah menjadi base + overlay. Tidak ada tag vendor
(`!reset`/`!override`); minimum praktis Compose v2.3.3 (top-level `name`), jauh
di bawah 2.24.

| Berkas | Peran | Dimuat otomatis? |
|---|---|---|
| `docker-compose.yml` | Definisi kanonik: service, image/build, network, volume, healthcheck, `depends_on`, dan profile. Service inti (`pgsql`, `app`, `datamining-worker`, `worker`) tanpa profile; `datamining` opsional dengan profile `mining`. Tidak memuat port host, bind mount kode, atau nilai debug/produksi. | ya (selalu) |
| `docker-compose.override.yml` | Development: bind mount kode (termasuk `worker`), port DB/app (port datamining hanya saat `--profile mining`), `APP_ENV=local`, `APP_DEBUG=true`. | ya, saat `docker compose up` tanpa `-f` |
| `docker-compose.prod.yml` | Produksi: image bertag, `restart: unless-stopped`, `env_file: .env`, `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, hanya port app, volume `exports-data` bersama untuk `app` dan `worker`. | tidak; harus lewat `-f` |
| `docker-compose.worker.yml` | **Deprecated.** Shim kompatibilitas `services: {}`; tidak lagi mendefinisikan service. Service `worker` sudah pindah ke base + overlay. | tidak |

`docker-compose.worker.yml` sengaja tidak dihapus karena dua feature test
(`ExportStreamingTest`, `ReportExportQueueTest`) masih membacanya untuk
memastikan flag `--queue=default,exports`/`--timeout` worker. Berkas itu kini
no-op: tidak ada `image`, `volume`, `profile`, atau `restart` yang di-override.

### Development

```bash
docker compose up -d
docker compose exec app php artisan migrate
```

`docker compose` otomatis menggabungkan `docker-compose.yml` dan
`docker-compose.override.yml`. Perintah ini menjalankan `pgsql`, `app`,
`datamining-worker`, dan `worker`. Vite dev server tetap dijalankan di host
(`npm run dev`, port 5173); image PHP tidak memuat Node, jadi `VITE_*` tidak
dibaca container.

`datamining` (FastAPI) opsional dan tidak ikut secara default. Aktifkan
eksplisit dengan profile biasa:

```bash
docker compose --profile mining up -d
```

### Produksi

```bash
# 1. Bangun image bertag (opsional; sesuaikan registry lewat POS_IMAGE /
#    DATAMINING_IMAGE).
IMAGE_TAG=2026-11-05 \
    docker compose -f docker-compose.yml -f docker-compose.prod.yml build

# 2. Jalankan stack
IMAGE_TAG=2026-11-05 \
    docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d

# 3. Migrasi
docker compose -f docker-compose.yml -f docker-compose.prod.yml \
    exec app php artisan migrate --force
```

Untuk registry, tarik image lebih dulu lalu jalankan `up -d --no-build` agar
Compose tidak membangun image lokal dengan nama registry tersebut.

Perintah prod menjalankan set yang sama: `pgsql`, `app`,
`datamining-worker`, dan `worker`. Untuk ikut menjalankan `datamining`:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml \
    --profile mining up -d
```

> **Peringatan:** `docker-compose.override.yml` **hanya untuk development**
> dan dimuat otomatis oleh `docker compose up`. Selalu sebutkan
> `-f docker-compose.yml -f docker-compose.prod.yml` secara eksplisit untuk
> produksi. Bila `-f` diberikan, Compose **tidak** memuat override otomatis.
> Perintah lama seperti `docker compose --profile prod up` sekarang memuat
> override development; jangan dipakai untuk produksi.

Service `worker` (queue `default,exports`) ikut terdefinisi di
`docker-compose.yml`, jadi tidak perlu berkas `-f` tambahan:

```bash
# Dev (base + override otomatis, worker ikut berjalan)
docker compose up -d

# Prod (base + prod eksplisit, worker ikut berjalan)
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d

# Hanya worker (mis. setelah deploy image baru)
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d worker
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs -f worker
```

`docker-compose.worker.yml` masih bisa disebut (mis. skrip lama) tetapi tidak
mengubah apa pun karena isinya hanya `services: {}`. Jangan menambahkan
definisi service ke berkas itu lagi; ubah base atau overlay yang sesuai.

### Port, volume, dan profile

- `ports` bersifat **aditif** saat merge. Base tidak mempublikasikan port host
  (hanya `expose: 80` dan `expose: 8001`), sehingga overlay dev dan prod
  menambah port masing-masing tanpa tag vendor. Dev membuka DB dan app; port
  datamining hanya berlaku bila profile `mining` aktif. Prod hanya membuka
  port app (`${PROD_APP_PORT:-127.0.0.1:8081}`), idealnya di belakang
  Caddy/reverse proxy.
- Bind mount kode (`.:/var/www/html`) hanya ada di override dev, untuk `app`,
  `datamining-worker`, dan `worker`. Prod memakai kode dari image; satu-satunya
  mount persisten di `app` adalah named volume `storage-data` (public upload)
  dan `exports-data`. File init SQL PostgreSQL tetap di base karena hanya satu
  berkas konfigurasi, bukan kode aplikasi.
- `worker` menulis ekspor ke disk privat (`storage_path('app/exports')`), bukan
  ke `storage/app/public`. Di dev keduanya berbagi lewat bind mount kode. Di
  prod keduanya memakai named volume `exports-data`; tanpa itu filesystem
  `app` dan `worker` terpisah dan unduhan ekspor 404. Volume hanya
  dideklarasikan di overlay prod. Untuk multi-host, arahkan `EXPORT_DISK` ke S3.
- Nama service, network (`pos`), dan volume (`pos-pgsql`, `storage-data`) tidak
  berubah, sehingga stack dan data lama tetap kompatibel. `exports-data`
  adalah volume baru khusus prod (mulai kosong; aman).
- Pastikan `APP_URL` di `.env` menunjuk ke port yang benar-benar
  dipublikasikan (`PROD_APP_PORT`, default `127.0.0.1:8081` untuk prod dan
  `8081` untuk dev). `.env.example` memakai `APP_PORT=8080`/`APP_URL=...:8080`;
  selaraskan bila memakai port default Compose.
- Service inti (`pgsql`, `app`, `datamining-worker`, `worker`) tidak memakai
  profile dan selalu berjalan. `datamining` opsional memakai
  `profiles: [mining]` biasa; aktifkan dengan `--profile mining` di dev maupun
  prod. `worker` tidak lagi memakai profile `prod`.
- Tidak ada `!reset` atau `!override` di base, override dev, prod, maupun shim
  worker; semuanya YAML standar. Minimum praktis Compose v2.3.3 (top-level
  `name`); fitur yang dipakai (`profiles`, `depends_on.condition`, `env_file`,
  `logging`) tidak memerlukan Compose 2.24.

Dokumen pendukung:

- [Backup dan restore](../backup-restore.md): RPO/RTO, perintah PostgreSQL dan
  SQLite, checksum, drill.
- [Database portability](../database-portability.md): perbedaan driver dan SQL.
- [Optimasi data mining](../datamining-optimization.md): beban Prophet dan
  scikit-learn.
- [Keamanan API data mining](datamining-api-security.md): shared secret
  `POST /run`, allowlist CORS, port internal, dan container non-root.
- [Design system kasir](../design-system-cashier.md): token, layout, breakpoint,
  status migrasi Tailwind.
- [Dependency dan upgrade](../dependency-upgrades.md): versi terpasang, paket
  yang ditunda, rollback.

## Status gate

Status per 5 November 2026; baris "historis" merujuk pemeriksaan 29 Oktober
2026 sebelum pemisahan berkas Compose. Kolom "Lokal" berarti diperiksa di
mesin pengembangan tanpa kredensial cloud atau perangkat fisik.

| Gate | Lokal | Live | Blocker |
|---|---|---|---|
| Compose `lite-sqlite` parse | PASS (`docker compose -f docker-compose.lite.yml config`, exit 0) | BELUM | belum dijalankan di server target |
| Compose split base + override + prod | PASS (`js-yaml` parse 4 berkas + simulasi merge base+override dan base+prod; Docker tidak tersedia di mesin ini) | BELUM | `docker compose config` belum dijalankan |
| Compose `prod-postgres` parse (sebelum split) | PASS historis (`docker compose --profile prod config`, exit 0) | BELUM | perintah lama sekarang memuat override dev |
| Syntax script backup/restore | PASS (`bash -n` 4 script) | BELUM | restore nyata belum diuji |
| Guard nama legacy (`tools/check-legacy-names.sh`) | PASS (exit 0, 0 pelanggaran) | tidak berlaku | tidak ada |
| Versi dependency terpasang | PASS (`php artisan --version` 13.39.0; versi npm dari `node_modules`) | tidak berlaku | suite penuh belum dijalankan |
| T0 TiDB (instance, migrasi, FK, order simultan, RU/memori) | tidak berlaku | **BLOCKED** | kredensial TiDB Cloud |
| P6-02 Vercel deploy | tidak berlaku | **BLOCKED** | project/token Vercel + plan daemon/service |
| TLS ke gateway TiDB | tidak berlaku | BELUM | belum ada instance |
| Caddy + HTTPS LAN/VPS | tidak berlaku | BELUM | butuh domain/DNS dan server |
| Uji UPS dan shutdown rapi | tidak berlaku | BELUM | butuh hardware UPS |
| Drill restore PostgreSQL | tidak berlaku | BELUM | butuh stack berjalan |
| Drill restore SQLite | tidak berlaku | BELUM | butuh stack berjalan |
| N0 Chaquopy (numpy/sklearn/mlxtend) | tidak berlaku | **BLOCKED** | tidak ada perangkat Android + SDK/NDK |
| Build APK NativePHP | tidak berlaku | **BLOCKED** | dependensi NativePHP belum ada di repo |
| Litestream / WAL archiving | tidak berlaku | BELUM | belum dikonfigurasi |

Ringkasan: lokal PASS untuk parsing YAML Compose dan simulasi merge (tanpa
Docker), syntax shell, guard nama legacy, dan pembacaan versi dependency.
`docker compose config` untuk pola baru **belum** dijalankan karena Docker
tidak tersedia di mesin ini. TiDB, Vercel, dan NativePHP **BLOCKED**. Tidak
ada klaim verifikasi TLS, UPS, restore live, atau suite PHP penuh.

## Perintah validasi cepat

```bash
# Syntax script
for f in scripts/backup-postgres.sh scripts/backup-sqlite.sh \
         scripts/restore-postgres.sh scripts/restore-sqlite.sh; do
    bash -n "$f" && echo "OK $f"
done

# Compose
docker compose -f docker-compose.lite.yml config >/dev/null
# Development: base + override otomatis
docker compose config >/dev/null
# Production: base + prod eksplisit (override dev tidak ikut)
docker compose -f docker-compose.yml -f docker-compose.prod.yml config >/dev/null
```

Ketiga perintah Compose di atas membutuhkan Docker/Compose v2. Pada mesin tanpa
Docker, validasi minimal bisa memakai parser YAML dan simulasi merge (lihat
catatan di ringkasan status gate).

## Catatan inkonsistensi yang diketahui

- `docs/deployment/database-backup-restore.md` adalah dokumen lama berbasis
  nama container hardcoded. Dokumen itu sekarang hanya menunjuk ke
  `docs/backup-restore.md`.
- Feature flag `FEATURE_CUSTOMER_WEB`, `FEATURE_DATAMINING`,
  `FEATURE_PYTHON_PROPHET`, `FEATURE_QRIS_PROOF`, dan
  `FEATURE_RECEIPT_WHATSAPP` dibaca lewat `App\Support\Feature`
  (`config/features.php`). Pemotongan fitur per profil masih manual di call
  site; helper belum dipanggil otomatis oleh route/UI.
- `docs/limit-runbook.md`, `config/limits.php`, `App\Support\QueryGuard`,
  `App\Support\LimitGuard`, dan `App\Support\Feature` sudah ada. Integrasi ke
  endpoint/UI (banner mode, guard tanggal pada laporan, flag pada route) masih
  langkah berikutnya.
- `vercel.json` belum mendefinisikan queue worker/daemon. Dua service yang ada
  hanya `web` dan `mining`, dan `mining` adalah FastAPI, bukan worker Laravel.
- Bukti QRIS masih ditulis ke disk `local`, yang ephemeral di Vercel.
- `datamining/requirements.in` dan `datamining/requirements.txt` sudah sama-sama
  memakai FastAPI 0.162.0; image perlu di-rebuild agar versi lock ikut terpasang.
- `package.json` `engines` menuntut Node `>=24.22.1` dan CI memakai Node 24,
  sedangkan mesin lokal masih Node 20.20.2. `composer.json` mematok platform
  PHP 8.5.12, CLI lokal 8.5.5.
- Setelah pemisahan berkas Compose, perintah lama di `README.md` root,
  `docs/deployment/lan-vps.md`, `docs/backup-restore.md`, `docs/export.md`, dan
  `docs/testing.md` yang memakai `docker compose --profile prod ...` tanpa
  `-f` sekarang ikut memuat `docker-compose.override.yml` (development). Ganti
  dengan perintah `-f docker-compose.yml -f docker-compose.prod.yml` saat
  mengerjakan dokumen tersebut. `docs/export.md` juga masih menampilkan
  `-f docker-compose.worker.yml --profile prod`; perintah itu tetap jalan
  (shim no-op) tetapi tidak diperlukan lagi. Dokumen-dokumen itu dikerjakan
  terpisah, bukan oleh perubahan Compose ini.
- Project Compose di-pin `name: minepos` di `docker-compose.yml`, sehingga
  project baru memakai prefix `minepos-*`, network `minepos_pos`, dan volume
  `minepos_pos-pgsql` serta `minepos_storage-data`. Volume lama
  (`capstone2_pos-pgsql`, `capstone2_storage-data`) menjadi orphan dan
  database baru kosong. Untuk memakai data lama, hentikan stack lama
  (`docker compose -p capstone2 down`) agar port 8081/5432 bebas, lalu salin
  volume ke prefix baru; alternatifnya terima DB kosong lalu jalankan
  `php artisan migrate --seed`. Container lama yang masih hidup memegang port
  8081, sehingga `up` pertama bisa gagal "port is already allocated".
