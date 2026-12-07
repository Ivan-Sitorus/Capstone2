<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/backup-restore.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Backup dan restore database

Dokumen ini adalah acuan tunggal untuk backup dan restore MinePOS. Git hanya
mengembalikan kode, bukan data. Backup database inilah yang melindungi data
kafe.

Script yang dipakai:

| Script | Database | Mode |
|---|---|---|
| `scripts/backup-postgres.sh` | PostgreSQL | container Compose atau host |
| `scripts/restore-postgres.sh` | PostgreSQL | container Compose atau host |
| `scripts/backup-sqlite.sh` | SQLite | container (online) atau host |
| `scripts/restore-sqlite.sh` | SQLite | volume Docker atau host |

Semua script menulis sidecar `.sha256`, menolak file kosong, dan memverifikasi
format file sebelum publish.

## RPO dan RTO

RPO (Recovery Point Objective) adalah seberapa banyak data yang boleh hilang.
RTO (Recovery Time Objective) adalah target waktu pemulihan.

| Profil | Backup baseline | RPO realistis | RPO target | RTO target |
|---|---|---|---|---|
| `prod-postgres` | `pg_dump` harian | sampai 24 jam | 24 jam | 1 sampai 2 jam |
| `lite-sqlite` | `VACUUM INTO` harian | sampai 24 jam | 24 jam | 30 sampai 60 menit |
| `prod-tidb` | backup TiDB Cloud / `mysqldump` | tergantung kebijakan cloud | 24 jam | 1 sampai 2 jam |

Catatan penting:

- Angka di atas adalah **target**, bukan jaminan. Tanpa WAL archiving,
  Litestream, atau backup kontinu, RPO sebenarnya sama dengan interval backup
  terakhir. Kalau backup terakhir 23 jam lalu, 23 jam data bisa hilang.
- `prod-postgres` belum dikonfigurasi dengan WAL archiving. Untuk RPO di bawah
  24 jam, tambahkan `archive_mode` + `pgBackRest`/`wal-g`, atau backup lebih
  sering.
- `lite-sqlite` belum memakai Litestream. Backup hanya snapshot berkala.
- `prod-tidb` belum punya instance. Backup cloud belum bisa diverifikasi.
- Simpan minimal satu salinan di luar mesin. Backup di disk yang sama dengan
  database bukan backup.

## Lokasi dan retensi

Default output: `storage/backups/` (diabaikan git). File berisi data bisnis,
jadi:

- Permission `600` untuk file dan `700` untuk direktori.
- Jangan commit, jangan taruh di folder yang disajikan web server.
- Enkripsi sebelum dikirim ke cloud pihak ketiga, misalnya
  `age` atau `gpg`.
- Retensi yang disarankan: 7 harian, 4 mingguan, 12 bulanan. Sesuaikan dengan
  kebijakan kafe dan kapasitas disk.

Cek umur backup:

```bash
ls -lh storage/backups/
find storage/backups -name '*.dump' -mtime +1 -print
find storage/backups -name '*.sqlite' -mtime +1 -print
```

## PostgreSQL

### Backup

Script memilih container Compose secara otomatis bila `docker` tersedia dan
service `pgsql` berjalan. Password tidak pernah ditulis di command line:
mode container memakai autentikasi lokal di dalam container.

```bash
# Stack Compose hidup
PG_COMPOSE_SERVICE=pgsql ./scripts/backup-postgres.sh
```

Hasil:

```
storage/backups/postgres-minepos-<YYYYmmddTHHMMSSZ>.dump
storage/backups/postgres-minepos-<YYYYmmddTHHMMSSZ>.dump.sha256
```

Environment yang dikenali:

| Env | Default | Fungsi |
|---|---|---|
| `BACKUP_DIR` | `storage/backups` | direktori output |
| `DB_NAME` | `$POSTGRES_DB` atau `minepos` | database yang di-dump |
| `PG_CONTAINER` | kosong (auto-detect) | container tujuan `docker exec` |
| `PG_COMPOSE_SERVICE` | `pgsql` | service Compose untuk auto-detect |
| `PG_COMPOSE_FILE` | `docker-compose.yml` | file Compose |
| `DB_HOST` / `DB_PORT` / `DB_USER` | `127.0.0.1` / `5432` / `postgres` | mode host |

Contoh mode host (misalnya PostgreSQL di VPS tanpa Compose):

```bash
DB_HOST=127.0.0.1 DB_PORT=5432 DB_USER=minepos DB_NAME=minepos \
PGPASSWORD="$(cat /run/secrets/pg_password)" \
    ./scripts/backup-postgres.sh
```

Jangan menaruh password literal di shell history. Pakai `~/.pgpass`, secret
file, atau prompt.

### Verifikasi checksum dan isi dump

```bash
cd storage/backups
sha256sum -c postgres-minepos-<ts>.dump.sha256

# TOC harus terbaca
docker compose exec -T pgsql pg_restore -l < postgres-minepos-<ts>.dump | head
```

Script sudah memeriksa header `PGDMP` dan TOC sebelum file dipublish. Pemeriksaan
manual tetap berguna untuk memastikan file hasil salinan tidak rusak.

### Restore

Restore ke database baru adalah cara teraman:

```bash
./scripts/restore-postgres.sh storage/backups/postgres-minepos-<ts>.dump minepos_restore
```

Perilaku mode:

| Mode | Syarat | Efek |
|---|---|---|
| default (`create`) | target belum ada | membuat database lalu restore, tidak menyentuh yang lain |
| `--force` | target sudah ada | `pg_restore --clean --if-exists`, objek diganti, database tetap |
| `--recreate` | target sudah ada | drop database, buat ulang, lalu restore |

`--force` dan `--recreate` selalu menulis safety dump ke `BACKUP_DIR` lebih
dulu. Restore memakai `--single-transaction`, jadi gagal di tengah berarti
tidak ada perubahan setengah jadi.

Setelah restore, jalankan migrasi:

> Di server, sebutkan overlay prod secara eksplisit: `docker-compose.override.yml`
> dimuat otomatis bila `-f` tidak diberikan.

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
```

## SQLite

### Backup

Mode container memakai `VACUUM INTO` melalui PHP, sehingga snapshot konsisten
walau WAL aktif. Mode host memakai `sqlite3 .backup`.

```bash
# Stack lite hidup
CID="$(docker compose -f docker-compose.lite.yml ps -q app)"
SQLITE_CONTAINER="$CID" \
SQLITE_CONTAINER_PATH=/var/www/html/database/database.sqlite \
    ./scripts/backup-sqlite.sh
```

Hasil:

```
storage/backups/sqlite-database-<YYYYmmddTHHMMSSZ>.sqlite
storage/backups/sqlite-database-<YYYYmmddTHHMMSSZ>.sqlite.sha256
```

Mode host, untuk file di luar container:

```bash
SQLITE_DB_PATH=/srv/minepos/database/database.sqlite \
    ./scripts/backup-sqlite.sh
```

Jangan menyalin file `database.sqlite` dengan `cp` saat aplikasi menulis.
Salinan mentah bisa menangkap state WAL yang tidak lengkap. Selalu pakai
`.backup` atau `VACUUM INTO`.

### Verifikasi checksum dan integritas

```bash
cd storage/backups
sha256sum -c sqlite-database-<ts>.sqlite.sha256
sqlite3 sqlite-database-<ts>.sqlite "PRAGMA integrity_check;"
# harus mencetak: ok
```

### Restore

Restore ke volume Docker. Stack harus berhenti dan `--force` wajib karena
target tidak bisa diperiksa dengan aman dari host.

```bash
docker compose -f docker-compose.lite.yml stop app worker datamining
SQLITE_VOLUME=minepos-lite_lite-database \
    ./scripts/restore-sqlite.sh storage/backups/sqlite-database-<ts>.sqlite --force
docker compose -f docker-compose.lite.yml up -d
docker compose -f docker-compose.lite.yml exec app php artisan migrate --force
```

Script akan:

1. Memverifikasi `.sha256` bila ada.
2. Menolak volume yang masih dipakai container.
3. Menulis salinan pre-restore ke `storage/backups/`.
4. Menghapus `-wal`/`-shm` basi.
5. Menjalankan `PRAGMA integrity_check`.
6. Mengembalikan ownership ke UID 82 (`www-data` Alpine).

Mode host, untuk restore ke file langsung:

```bash
SQLITE_DB_PATH=/srv/minepos/database/database.sqlite \
    ./scripts/restore-sqlite.sh storage/backups/sqlite-database-<ts>.sqlite --force
```

## TiDB / MySQL

Belum ada instance, jadi prosedur ini belum diuji. Saat gate T0 dibuka:

- Aktifkan backup otomatis TiDB Cloud bila tersedia di plan.
- Untuk dump manual dari workstation:

```bash
mysqldump --host <gateway>.tidbcloud.com --port 4000 \
    --user <user> --ssl-mode=VERIFY_IDENTITY \
    --single-transaction --set-gtid-purged=OFF \
    --databases minepos > storage/backups/tidb-minepos-<ts>.sql
sha256sum storage/backups/tidb-minepos-<ts>.sql \
    > storage/backups/tidb-minepos-<ts>.sql.sha256
```

Password diminta interaktif atau lewat file konfigurasi `mysql` dengan
permission ketat. Jangan tulis di command line.

Restore ke TiDB harus lewat maintenance window karena aplikasi akan menulis ke
database yang sama. Uji dulu di database staging.

## Restore drill

Drill wajib minimal sekali sebelum go-live dan setiap kuartal. Tujuannya
membuktikan backup bisa dipakai, bukan hanya ada.

### Drill PostgreSQL (30 sampai 60 menit)

1. Ambil backup baru: `PG_COMPOSE_SERVICE=pgsql ./scripts/backup-postgres.sh`.
2. Catat baseline: `SELECT count(*) FROM orders;` dan order terbaru.
3. Restore ke database baru: `./scripts/restore-postgres.sh <dump> drill_<tanggal>`.
4. Jalankan `php artisan migrate:status` dengan `DB_DATABASE=drill_<tanggal>`.
5. Bandingkan jumlah baris tabel utama: `orders`, `order_items`,
   `order_payments`, `menus`, `ingredients`, `datamining_runs`.
6. Jalankan aplikasi sementara terhadap database drill (port berbeda), login,
   buka satu order lama.
7. Catat waktu total. Ini RTO terukur.
8. Hapus database drill setelah selesai: `dropdb drill_<tanggal>`.

### Drill SQLite (20 sampai 40 menit)

1. Backup: `SQLITE_CONTAINER=... ./scripts/backup-sqlite.sh`.
2. Copy file backup ke mesin uji.
3. `sqlite3 <file> "PRAGMA integrity_check;"` harus `ok`.
4. Restore ke volume uji atau file uji dengan script yang sama.
5. Jalankan stack lite terhadap volume uji (project name berbeda), login, buka
   satu order lama.
6. Bandingkan `SELECT count(*) FROM orders;` dengan sumber.
7. Catat waktu total.

### Kriteria drill lulus

- Checksum cocok.
- `integrity_check` PostgreSQL/`pg_restore -l` terbaca.
- Jumlah baris tabel utama sama dengan sumber pada saat backup.
- Aplikasi bisa login dan membaca order lama.
- Waktu restore di bawah RTO target.
- Tidak ada error permission setelah restore.

Jika salah satu gagal, backup dianggap tidak valid. Perbaiki sebelum go-live.

## Verifikasi setelah restore

```bash
# PostgreSQL
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate:status
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec pgsql psql -U "$DB_USERNAME" -d "$DB_DATABASE" \
    -c "SELECT count(*) FROM orders;"

# SQLite
docker compose -f docker-compose.lite.yml exec app php artisan migrate:status
docker compose -f docker-compose.lite.yml exec app php artisan tinker \
    --execute="echo App\\Models\\Order::count();"
```

Lalu cek manual:

- Login admin dan kasir.
- Riwayat order terbaru muncul.
- Stok bahan baku konsisten.
- Gambar menu dan bukti QRIS masih ada (file storage ikut dipulihkan).
- Satu order baru bisa dibuat dan dibayar.

## File non-database

Database saja tidak cukup. Yang juga perlu disalin:

| Profil | Path | Isi |
|---|---|---|
| `prod-postgres` | volume `storage-data` / `storage/app/public` | gambar menu dan kafe |
| `lite-sqlite` | volume `minepos-lite_lite-uploads` | gambar menu dan kafe |
| `lite-sqlite` | volume `minepos-lite_lite-private` | bukti QRIS |
| `prod-tidb` | bucket S3/R2 | gambar dan bukti QRIS |

Backup volume dengan container helper, contoh:

```bash
docker run --rm \
    -v minepos-lite_lite-private:/data:ro \
    -v "$PWD/storage/backups:/backup" \
    alpine tar czf /backup/lite-private-<ts>.tar.gz -C /data .
```

Verifikasi arsip: `tar tzf <file> | head`. Simpan sidecar checksum yang sama.

## Jadwal yang disarankan

| Waktu | Aksi |
|---|---|
| Setiap hari 02:15 | backup database + storage |
| Setiap hari 02:45 | salin ke disk/NAS kedua |
| Setiap minggu | cek umur backup dan ukuran file |
| Setiap bulan | uji restore ke database drill |
| Sebelum migrasi/upgrade | backup manual + verifikasi checksum |
| Setiap kuartal | drill penuh + catat RTO |

## Status

| Item | Status | Catatan |
|---|---|---|
| Script lolos `bash -n` | PASS lokal | 4 script |
| Backup/restore PostgreSQL nyata | BELUM | butuh stack berjalan |
| Backup/restore SQLite nyata | BELUM | butuh stack berjalan |
| Drill restore | BELUM | dijadwalkan |
| Backup TiDB | BLOCKED | belum ada instance/kredensial |
| WAL archiving / Litestream | BELUM | RPO masih 24 jam |
