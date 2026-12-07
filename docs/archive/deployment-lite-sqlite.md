<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/deployment/vps.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Profil `lite-sqlite`: satu server, SQLite

`docker-compose.lite.yml` menjalankan MinePOS dengan SQLite di satu mini-PC
atau server kecil. Profil ini tidak memakai PostgreSQL dan tidak memakai
Redis. Cocok untuk satu kafe dengan satu writer utama dan beberapa
kasir/pelanggan yang aktif bersamaan dalam jumlah kecil.

> SQLite **bukan** profil Vercel. Filesystem Vercel bersifat sementara
> (ephemeral), jadi database akan hilang saat redeploy atau cold start. Untuk
> Vercel gunakan TiDB, lihat `docs/deployment/tidb-vercel.md`.

## Apa yang berjalan

| Service | Fungsi | Persistence |
|---|---|---|
| `app` | Image FrankenPHP/NGINX/PHP-FPM dari `Dockerfile` | `lite-database`, `lite-uploads`, `lite-private` |
| `worker` | `php artisan queue:work --queue=datamining` | berbagi `lite-database` |
| `datamining` | FastAPI di port 8001 | berbagi `lite-database` (baca + WAL) |

Nama project Compose adalah `minepos-lite`, jadi nama volume sebenarnya:

| Volume logis | Nama Docker |
|---|---|
| `lite-database` | `minepos-lite_lite-database` |
| `lite-uploads` | `minepos-lite_lite-uploads` |
| `lite-private` | `minepos-lite_lite-private` |

Gunakan nama lengkap itu saat memanggil script restore atau tool Docker di
luar Compose.

## Requirements

- Docker Engine + Compose v2. Perintah di repo ini memakai `docker compose`,
  bukan `docker-compose`.
- Minimum 2 vCPU / 2 GB RAM. Rekomendasi 4 GB karena image data mining
  mengimpor Prophet dan scikit-learn.
- Disk lokal saja. Jangan taruh volume SQLite di NFS/SMB, karena WAL butuh
  POSIX file locking.
- `sqlite3` di host untuk mode host pada script backup/restore.
- `sha256sum` (coreutils) untuk sidecar checksum.

## Menjalankan pertama kali

```bash
cp .env.example .env
# Isi minimal:
#   APP_KEY=$(php artisan key:generate --show)
#   LITE_APP_URL=http://<ip-server>:8081
#   LITE_APP_PORT=8081            # opsional, default 8081
#   DATAMINING_API_KEY=<secret>   # wajib; dipakai Laravel dan service datamining

docker compose -f docker-compose.lite.yml up -d --build
docker compose -f docker-compose.lite.yml ps
```

Entrypoint `app` melakukan tiga hal sebelum menyerahkan proses ke
`startup.sh`:

1. Menolak start bila `APP_KEY` kosong.
2. Membuat `database/database.sqlite` di dalam volume.
3. Mengubah ownership ke `www-data` (UID 82) dan permission `664/775`.

Volume `lite-database` menutupi direktori `database/` dari image. Karena itu
compose mem-bind ulang `migrations/`, `seeders/`, dan `factories/` secara
read-only di atas volume tersebut. Tanpa bind itu, `artisan migrate` tidak
menemukan file migrasi.

## Setelan SQLite

Setelan berikut ditetapkan di `docker-compose.lite.yml` dan dibaca oleh
`config/database.php`:

| Env | Nilai | Arti |
|---|---|---|
| `DB_CONNECTION` | `sqlite` | driver SQLite |
| `DB_DATABASE` | `/var/www/html/database/database.sqlite` | lokasi file di container |
| `DB_FOREIGN_KEYS` | `true` | foreign key aktif |
| `DB_SQLITE_TRANSACTION_MODE` | `IMMEDIATE` | transaksi menulis mengambil reserved lock di awal, mengurangi `SQLITE_BUSY` |
| `DB_SQLITE_BUSY_TIMEOUT` | `5000` | tunggu 5 detik sebelum menyerah |
| `DB_SQLITE_JOURNAL_MODE` | `WAL` | pembaca tidak memblokir penulis |
| `DB_SQLITE_SYNCHRONOUS` | `NORMAL` | kompromi aman untuk WAL di server dengan UPS |

Jangan ubah ke `journal_mode=DELETE` pada profil ini. Pola aksesnya adalah
satu writer (`app`) plus satu pembaca (`datamining`), dan WAL yang membuat
keduanya bisa berjalan bersamaan.

## Migrasi

```bash
docker compose -f docker-compose.lite.yml exec app php artisan migrate --force
docker compose -f docker-compose.lite.yml exec app php artisan migrate:status
```

File migrasi di-bind mount, jadi migrasi baru tidak perlu rebuild image.
Perubahan kode PHP/JS memerlukan rebuild (`up -d --build`).

## Seeder

Jangan jalankan `php artisan db:seed` di instalasi produksi. `DatabaseSeeder`
hanya untuk demo dan `DemoCafeSeeder` mengosongkan tabel bisnis.

```bash
# Setting default, idempotent, aman di produksi
docker compose -f docker-compose.lite.yml exec app \
    php artisan db:seed --class=SettingSeeder --force

# Admin pertama, interaktif, tanpa password demo bersama
docker compose -f docker-compose.lite.yml exec app php artisan make:filament-user
```

Data demo hanya untuk mesin lokal/lab:

```bash
docker compose -f docker-compose.lite.yml run --rm --no-deps \
    --entrypoint php -e APP_ENV=local app artisan db:seed --force
```

Jangan pakai `UserSeeder` di kafe sungguhan kecuali semua password langsung
diganti.

## Health check

```bash
curl -fsS http://localhost:8081/up          # Laravel
docker compose -f docker-compose.lite.yml exec datamining \
    python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8001/health')"
docker compose -f docker-compose.lite.yml exec app php artisan migrate:status
docker compose -f docker-compose.lite.yml ps
```

`/up` hanya membuktikan PHP melayani request. `migrate:status` membuktikan
file SQLite bisa dibaca dan skema sesuai.

Port 8001 tidak dipublikasikan ke host; service hanya bisa dijangkau dari
network compose. Untuk debugging, pakai `docker compose ... exec app curl`
seperti contoh di [Keamanan API data mining](../deployment/datamining-api-security.md).
Jangan menambahkan `ports:` untuk 8001.

## Data mining

Web app memasukkan `RunDataMiningJob` ke queue `datamining`. Service `worker`
mengonsumsinya, lalu service `datamining` menjalankan pipeline terhadap file
SQLite yang sama. Payload hasil disimpan di `datamining_runs`, jadi jangan
mematikan worker terlalu lama. Cek kedalaman queue:

```bash
docker compose -f docker-compose.lite.yml exec app php artisan queue:monitor datamining
```

Di server sangat kecil, Prophet adalah bagian terberat. Batasi rentang tanggal
dan pertimbangkan mematikan Prophet. Catatan: flag `FEATURE_PYTHON_PROPHET`
belum dibaca oleh kode saat dokumen ini ditulis, jadi pemotongan fitur masih
manual (lihat `docs/nativephp-cut-features.md` dan
`docs/datamining-optimization.md`).

## Backup dan restore

Backup boleh dijalankan saat stack hidup. Script memakai `VACUUM INTO` di
dalam container `app`, sehingga snapshot konsisten meski WAL aktif.

```bash
CID="$(docker compose -f docker-compose.lite.yml ps -q app)"
SQLITE_CONTAINER="$CID" \
SQLITE_CONTAINER_PATH=/var/www/html/database/database.sqlite \
    ./scripts/backup-sqlite.sh
```

Hasil default ada di `storage/backups/sqlite-database-<timestamp>.sqlite`
beserta sidecar `.sha256`. Verifikasi:

```bash
sha256sum -c storage/backups/sqlite-database-<ts>.sqlite.sha256
```

Restore memerlukan stack berhenti. Script menolak volume yang masih dipakai
container.

```bash
docker compose -f docker-compose.lite.yml stop app worker datamining
SQLITE_VOLUME=minepos-lite_lite-database \
    ./scripts/restore-sqlite.sh storage/backups/sqlite-database-<ts>.sqlite --force
docker compose -f docker-compose.lite.yml up -d
docker compose -f docker-compose.lite.yml exec app php artisan migrate --force
```

Script restore memverifikasi `.sha256`, menulis salinan pre-restore ke
`storage/backups/`, menghapus `-wal`/`-shm` yang basi, lalu menjalankan
`PRAGMA integrity_check`. Prosedur lengkap, RPO/RTO, dan drill ada di
`docs/backup-restore.md`.

Litestream adalah opsi replikasi kontinu (P6-03). Litestream belum dipasang
atau dikonfigurasi di repo ini. Baseline yang dipakai adalah backup
`VACUUM INTO` di atas.

## Upgrade dan rollback

```bash
# 1. Backup dulu (lihat di atas)
git pull
docker compose -f docker-compose.lite.yml up -d --build
docker compose -f docker-compose.lite.yml exec app php artisan migrate --force
```

Sebelum upgrade, tag image yang sedang berjalan supaya rollback mungkin:

```bash
docker tag minepos-lite:latest minepos-lite:before-<tanggal>
docker tag minepos-datamining:latest minepos-datamining:before-<tanggal>
```

Rollback berarti restore backup pra-upgrade, checkout revisi sebelumnya, lalu
rebuild. Rollback skema tidak otomatis.

## Batasan dan masalah umum

- **Satu writer.** SQLite menyerialkan tulisan. Jangan menjalankan dua replika
  `app` terhadap file yang sama dan jangan pakai profil ini untuk banyak
  tablet dengan trafik tinggi. Kafe dengan banyak kasir simultan sebaiknya
  memakai `prod-postgres`.
- **Tidak untuk Vercel.** Filesystem ephemeral dan tidak dibagi antar
  instance.
- Pembacaan data mining yang panjang bisa menunda writer. Jaga rentang tanggal
  tetap terbatas.
- `database is locked` biasanya berarti ada writer kedua (container `app`
  kedua atau tool eksternal) atau transaksi sangat panjang. Cek
  `docker compose -f docker-compose.lite.yml logs app worker` dan `lsof` pada
  file database.
- Backup `lite-private` (bukti QRIS) dan `lite-uploads` (gambar menu/kafe)
  bersama database. Script di repo hanya menyalin file SQLite.
- Aplikasi melayani HTTP di `:8081`. PWA dan kamera butuh HTTPS. Terminasi
  TLS dengan Caddy, lihat `docs/deployment/lan-vps.md`.
- UPS tetap wajib. WAL tahan crash, tetapi power cut tanpa shutdown rapi
  memperpanjang recovery dan bisa memicu `-wal` yang perlu dipulihkan.

## Status gate

| Item | Status | Bukti |
|---|---|---|
| Compose parse (`docker compose -f docker-compose.lite.yml config`) | PASS lokal | exit 0 |
| Script backup/restore lolos `bash -n` | PASS lokal | 4 script |
| Uji restore penuh di mesin bersih | BELUM | butuh waktu henti terjadwal |
| Litestream | BELUM | belum dipasang |
