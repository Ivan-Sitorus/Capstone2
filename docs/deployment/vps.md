# Deployment VPS (`vps`)

Status: **RUNBOOK — UNVERIFIED LIVE.** Dokumen ini menjelaskan target dan
perintah yang tersedia di repo. Belum ada host VPS produksi, DNS, TLS, atau
restore drill yang dijalankan. Jangan membaca dokumen ini sebagai bukti deploy.

Profil `vps` adalah satu instance Laravel dengan SQLite di volume persisten.
Tidak ada replika kedua, load balancer, atau database jaringan.

Profil ini tidak membutuhkan FFI. Meski `turso/libsql` di-autoload pada setiap
request, guard patch
(`tools/turso/patches/turso-libsql-ffi-autoload-guard.patch`) membuat
`ffi.enable=preload` (default Debian/Ubuntu) atau ext-ffi yang tidak terpasang
tidak lagi mematikan proses: artisan, PHP-FPM, dan `/up` tetap berjalan.
Koneksi libSQL, bila suatu saat dipakai, tetap gagal keras dengan
`LibsqlException` yang jelas.

## 1. Prasyarat

| Komponen | Minimum | Rekomendasi |
|---|---|---|
| OS | Ubuntu 24.04 LTS | Ubuntu 24.04 LTS |
| CPU | 2 vCPU | 4 vCPU |
| RAM | 4 GB | 8 GB bila data mining/Prophet aktif |
| Disk | 40 GB SSD | 80 GB NVMe + backup terpisah |
| Docker | Engine 27+, Compose v2 | Stabil terbaru |
| Runtime app | PHP 8.5.12 + NGINX + PHP-FPM (image `Dockerfile`) | Sama |
| TLS | Caddy/NGINX/Certbot di host | Caddy host + HSTS |
| Backup | Disk/host terpisah + offsite | Uji restore bulanan |

Port `8080` hanya dipublikasikan ke loopback. TLS tidak ditangani container
`app`; reverse proxy di host yang mengakhiri TLS dan meneruskan ke
`127.0.0.1:${MINEPOS_APP_PORT:-8080}`.

## 2. Topologi Compose

`docker-compose.vps.yml` mendefinisikan:

| Service | Peran | Catatan |
|---|---|---|
| `app` | NGINX + PHP-FPM + Supervisor | `127.0.0.1:8080:80`, healthcheck `/up` |
| `worker` | `queue:work --queue=default,exports` | timeout 1800 detik, `tries=1`; queue `exports` dipertahankan untuk kompatibilitas worker, export baru sinkron |
| `mining-worker` | `queue:work --queue=datamining` | satu proses, timeout 900 detik |
| `scheduler` | `schedule:work` | satu-satunya scheduler |
| `datamining` | FastAPI stateless | opsional, profile `mining`, `expose: 8001` |
| `caddy` | TLS host-level alternatif | opsional, profile `host-proxy`, hanya Linux |

Volume dan path:

| Path | Isi |
|---|---|
| `minepos-data:/data` | `database.sqlite` (satu-satunya database) |
| `minepos-storage:/var/www/html/storage/app` | `media`, `private`, `exports` |
| `${MINEPOS_BACKUP_PATH:-/srv/minepos/backups}` | backup host, di-mount ke `app` dan `scheduler` sebagai `/backups` |

Nama volume Docker mengikuti project Compose `minepos-vps`, yaitu
`minepos-vps_minepos-data` dan `minepos-vps_minepos-storage`.

## 3. Environment

Isi `.env` di root repo. Jangan commit nilai rahasia.

| Variable | Nilai target | Rahasia |
|---|---|---|
| `APP_NAME` | `MinePOS` | tidak |
| `APP_ENV` | `production` | tidak |
| `APP_DEBUG` | `false` | tidak |
| `APP_PROFILE` | `vps` | tidak |
| `APP_KEY` | hasil `php artisan key:generate --show` | ya |
| `APP_URL` | `https://pos.example.com` | tidak |
| `DB_CONNECTION` | `sqlite` | tidak |
| `DB_DATABASE` | `/data/database.sqlite` | tidak |
| `DB_FOREIGN_KEYS` | `true` | tidak |
| `DB_SQLITE_JOURNAL_MODE` | `WAL` | tidak |
| `DB_SQLITE_BUSY_TIMEOUT` | `5000` | tidak |
| `DB_SQLITE_SYNCHRONOUS` | `NORMAL` | tidak |
| `DB_SQLITE_TRANSACTION_MODE` | `IMMEDIATE` | tidak |
| `SESSION_DRIVER` | `database` | tidak |
| `SESSION_SECURE_COOKIE` | `true` | tidak |
| `SESSION_ENCRYPT` | `true` | tidak |
| `CACHE_STORE` | `database` | tidak |
| `QUEUE_CONNECTION` | `database` | tidak |
| `DB_QUEUE_RETRY_AFTER` | `1900` | tidak |
| `LIMIT_CUSTOMER_MENU_PER_PAGE` | `50` (opsional; default 50, nilai non-positif dijepit ke 1) | tidak |
| `LIMIT_CUSTOMER_HISTORY_PER_PAGE` | `10` (opsional; ukuran halaman riwayat pelanggan) | tidak |
| `LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES` | `15` (opsional; TTL penerimaan pesanan submitted) | tidak |
| `FILESYSTEM_DISK` | `local` | tidak |
| `EXPORT_DISK` | `exports` | tidak |
| `DATAMINING_URL` | `http://datamining:8001` | tidak |
| `DATAMINING_API_KEY` | secret acak | ya |
| `TRUSTED_PROXIES` | proxy host, mis. `127.0.0.1,::1,172.28.0.1` | tidak |
| `MINEPOS_APP_PORT` | `8080` | tidak |
| `MINEPOS_DOMAIN` | `pos.example.com` | tidak |
| `MINEPOS_BACKUP_PATH` | `/srv/minepos/backups` | tidak |
| `BACKUP_DIR` | `/backups` (path di container scheduler; dipakai `backup:verify`) | tidak |
| `MINE_OWNER_EMAIL` / `MINE_OWNER_PASSWORD` | akun owner pertama | ya |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` / `warning` | tidak |

`APP_PROFILE` wajib di produksi. Nilai kosong hanya boleh jatuh ke `vps` di
`local`/`testing`; `ProfileServiceProvider` menolak boot produksi tanpa profil.

## 4. Instalasi pertama

```bash
# 1. Prasyarat host (sesuaikan firewall/SSH dengan kebijakan kafe)
sudo apt update && sudo apt upgrade -y
sudo apt install -y ca-certificates curl git ufw

# 2. Docker Engine + Compose v2 (ikuti dokumentasi resmi Docker untuk Ubuntu)
docker --version
docker compose version

# 3. Aplikasi
git clone <repo> /opt/minepos
cd /opt/minepos
cp .env.example .env
php artisan key:generate --show          # salin ke APP_KEY di .env

# 4. Backup dan data
sudo mkdir -p /srv/minepos/backups
sudo chown "$USER":"$USER" /srv/minepos/backups

# 5. Build dan start
docker compose -f docker-compose.vps.yml up -d --build
docker compose -f docker-compose.vps.yml ps
```

`php artisan key:generate --show` dijalankan di host yang punya PHP 8.4/8.5.
Alternatif: `docker compose -f docker-compose.vps.yml run --rm app php artisan key:generate --show`.

Migrasi dan seed produksi:

```bash
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate --force

docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate:status

# Owner/admin pertama. Password dibaca dari environment, bukan default.
read -r -s MINE_OWNER_PASSWORD
docker compose -f docker-compose.vps.yml exec \
    -e MINE_OWNER_PASSWORD="$MINE_OWNER_PASSWORD" \
    -u www-data app php artisan db:seed --class=ProductionSeeder --force
unset MINE_OWNER_PASSWORD

# Symlink storage publik (gambar menu/kafe) dan aset Filament.
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan storage:link
docker compose -f docker-compose.vps.yml exec app php artisan filament:assets --force
```

Jangan menjalankan `DatabaseSeeder`, `DemoCafeSeeder`, atau `UserSeeder` di
instalasi kafe. `ProductionSeeder` membutuhkan `MINE_OWNER_PASSWORD` dan
menolak membuat password default.

Migrasi saat ini adalah **29 file = 23 create-only baseline + 6 additive**
setelah `2026_12_07_*`; 0 data-writing migration dan 0 legacy names. Tiga data
migration lama ada di `database/migrations-archive/` dan diganti command/
seeder. Batch single-UUID menghapus `receipt_token` dari
`create_orders_table`, memakai `public_id` UUID v4 36 karakter, dan menghapus
`receipt_footer`; database existing dari sebelum batch itu tidak memiliki jalur
migrasi data/legacy dan wajib reset penuh dengan `php artisan migrate:fresh --seed`
sebelum seed produksi (hanya untuk instalasi pre-live/local/testing/demo; jangan
pada database produksi berisi data tanpa backup dan keputusan owner). Detail:
[`docs/migrations-baseline.md`](../migrations-baseline.md).

## 5. Health check dan smoke

```bash
# Health HTTP (loopback; reverse proxy meneruskan /up)
curl -fsS http://127.0.0.1:8080/up

# Konsistensi profil, storage, session/cache/queue, route cut
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan profile:check

# Integritas SQLite: FK, journal, busy timeout, synchronous, WAL
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan db:doctor

# Status migrasi dan service
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate:status
docker compose -f docker-compose.vps.yml ps
```

`/up` hanya membuktikan PHP melayani request. `db:doctor` dan
`migrate:status` membuktikan file SQLite dapat dibaca dan PRAGMA sesuai.
Runbook operator untuk health, log, alert, backup age, WAL/disk, queue, dan
insiden ada di [`docs/operations/runbook.md`](../operations/runbook.md).

Smoke manual minimum:

1. Login admin Filament dan kasir.
2. Buat order kasir, bayar tunai, buka halaman pesanan `/pesanan/{public_id}`
   dan riwayat.
3. Buka menu pelanggan lewat QR meja, buat satu order pelanggan; pilih tunai
   menuju `/pesanan/{public_id}`, pilih QRIS menuju halaman unggah
   `/pelanggan/pesanan/{order}/pembayaran/qris` lalu `/pesanan/{public_id}`.
4. Dua order simultan dari dua perangkat; pastikan stok tidak minus.
5. Upload satu gambar menu; pastikan tampil setelah refresh.
6. Jika QRIS aktif, unggah satu bukti dan cek file di disk `private`.
7. Jalankan satu data mining; tunggu status selesai.
8. Restart stack; pastikan data dan sesi masih ada.

## 6. TLS host

Gunakan `docker/host/Caddyfile`, **bukan** `Caddyfile` root repo. File root
adalah konfigurasi aplikasi FrankenPHP untuk Vercel.

```bash
sudo install -d -m 0755 /etc/caddy
sudo install -m 0644 docker/host/Caddyfile /etc/caddy/Caddyfile
sudo systemctl edit caddy
# [Service]
# Environment=MINEPOS_DOMAIN=pos.example.com
# Environment=MINEPOS_APP_PORT=8080
sudo caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
sudo systemctl reload caddy
```

Alternatif container:

```bash
MINEPOS_DOMAIN=pos.example.com \
docker compose -f docker-compose.vps.yml --profile host-proxy up -d caddy
```

Jangan menjalankan Caddy host dan profil `host-proxy` bersamaan di port 80/443.
Verifikasi lengkap ada di [`docker/host/README.md`](../../docker/host/README.md).
Dokumen itu juga menegaskan bahwa belum ada klaim TLS live.

## 7. Backup dan restore

RPO target: **24 jam**; RTO target: **30–60 menit**. Angka ini target, bukan
jaminan. Backup harian 02:00 dan sebelum setiap deploy.

```bash
# Backup online dari container app; VACUUM INTO + checksum + manifest.
SQLITE_CONTAINER="$(docker compose -f docker-compose.vps.yml ps -q app)" \
SQLITE_CONTAINER_PATH=/data/database.sqlite \
BACKUP_DIR=/srv/minepos/backups \
    ./scripts/backup-sqlite.sh

# Verifikasi artefak terbaru (jalankan di container yang punya mount /backups)
docker compose -f docker-compose.vps.yml exec -u www-data scheduler \
    php artisan backup:verify --dir=/backups --max-age=26
```

Simpan minimal satu salinan terenkripsi di luar host (NAS/S3/B2 dengan akun
terpisah). Backup di disk yang sama dengan database bukan backup.

`backup:verify` hanya memeriksa backup plaintext. Backup `.age/.gpg` harus
didekripsi ke salinan sementara atau diverifikasi lewat drill restore ke target
uji; jangan mengarahkan `--dir` ke direktori yang hanya berisi ciphertext.
Jadwal Laravel `backup:verify` 03:00 memakai env `BACKUP_DIR`, jadi isi
`BACKUP_DIR=/backups` di `.env`; jika tidak, command mencari `storage/backups`
di container. Detail: [`docs/backup-restore.md`](../backup-restore.md).

Restore penuh (maintenance window; semua writer berhenti):

```bash
docker compose -f docker-compose.vps.yml stop app worker mining-worker scheduler
# Jika profile mining aktif, hentikan juga: datamining
# docker compose -f docker-compose.vps.yml --profile mining stop datamining

LITE_IMAGE="${POS_IMAGE:-minepos-vps}:${IMAGE_TAG:-latest}" \
SQLITE_VOLUME=minepos-vps_minepos-data \
SQLITE_OWNER_UID=82 \
    ./scripts/restore-sqlite.sh /srv/minepos/backups/<file>.sqlite --force

docker compose -f docker-compose.vps.yml up -d
# Jika profile mining tadi dihentikan, aktifkan lagi:
# docker compose -f docker-compose.vps.yml --profile mining up -d
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate --force
curl -fsS http://127.0.0.1:8080/up
```

`scripts/restore-sqlite.sh` memverifikasi checksum, `PRAGMA integrity_check`,
`PRAGMA foreign_key_check`, dan row count terhadap manifest sebelum menimpa
volume. Ia juga menulis snapshot pre-restore. Detail lengkap:
[`docs/backup-restore.md`](../backup-restore.md).

## 8. Deploy dan rollback

Deploy immutable (P5-08):

```bash
# Build image bertag, backup pre-migrate, migrate, restart worker/scheduler,
# health check, profile:check, db:doctor, dan smoke /up.
IMAGE_TAG=v2026.12.07 scripts/deploy-vps.sh

# Opsional: verifikasi digest image sebelum deploy
IMAGE_TAG=v2026.12.07 IMAGE_DIGEST=sha256:<64-hex> scripts/deploy-vps.sh

# Pull image dari registry, bukan build lokal
IMAGE_TAG=v2026.12.07 DEPLOY_PULL=1 scripts/deploy-vps.sh
```

Script menolak `latest`, menolak migrasi tanpa backup terverifikasi, dan
menulis state release ke `storage/deploy/vps-release.env`. Deploy ini
**bukan zero-downtime**: SQLite satu writer dan container dihentikan saat
migrasi. Catat maintenance window.

Rollback:

```bash
# Restore image sebelumnya + snapshot pre-deploy. Ini menghapus tulisan
# setelah snapshot; konfirmasi eksplisit diperlukan.
scripts/rollback-vps.sh --yes --reason "smoke gagal setelah deploy"

# Hanya image, tanpa menyentuh data. Hanya aman bila skema saat ini masih
# dapat dibaca image sebelumnya.
scripts/rollback-vps.sh --yes --image-only --reason "regresi kode"
```

Migrasi bersifat forward-only. Rollback data utama adalah restore backup,
bukan `migrate:rollback`. Jangan menjalankan kode lama terhadap skema yang
lebih baru tanpa `--image-only` yang sudah diverifikasi.

Upgrade manual (bila script tidak dipakai):

```bash
# 1. Backup + verifikasi (lihat §7)
# 2. Build image baru dengan tag immutable
# 3. Hentikan writer, migrate, cache, start
docker compose -f docker-compose.vps.yml stop worker mining-worker scheduler app
docker compose -f docker-compose.vps.yml up -d --build app
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan migrate --force
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan optimize:clear
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan config:cache
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan route:cache
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan view:cache
docker compose -f docker-compose.vps.yml exec app php artisan filament:assets --force
docker compose -f docker-compose.vps.yml up -d
```

## 9. Firewall, UPS, dan monitoring

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow from 192.168.1.0/24 to any port 22 proto tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

Jangan ekspos `8080` atau `8001` ke publik. `datamining` hanya `expose` di
network Compose dan tidak punya port host.

UPS wajib untuk mencegah korupsi saat listrik putus. Konfigurasikan NUT/apcupsd
untuk menjalankan shutdown stack dengan rapi, lalu uji di lab. WAL tahan crash,
tetapi power cut tanpa shutdown tetap memperpanjang recovery.

Baseline monitoring P5-07 ada di [`docker/monitoring/README.md`](../../docker/monitoring/README.md)
(Prometheus, blackbox `/up`, node_exporter, collector read-only) dan
[`docker/monitoring/alerts.yml`](../../docker/monitoring/alerts.yml). Baseline
ini **statis dan belum dijalankan** di VPS live. Peta alert + aksi pertama,
on-call, dan insiden ada di [`docs/operations/runbook.md`](../operations/runbook.md).

Pantau:

- `GET /up` (eksternal) dan status/healthcheck container.
- `php artisan db:doctor` (SQLite).
- Alert `MineposSqliteWalLarge/Critical`, `MineposSqliteErrors`, dan
  `MineposDiskSpaceLow/Critical`.
- Kedalaman queue per queue:
  `php artisan queue:monitor default --max=100`,
  `php artisan queue:monitor exports --max=10`,
  `php artisan queue:monitor datamining --max=10`; plus `failed_jobs`.
- Umur backup (`backup:verify --dir=/backups --max-age=26`) dan disk.
- Sertifikat TLS < 14 hari.

Alert delivery (Alertmanager/chat/email) belum dikonfigurasi di repo; tanpa
receiver, alert hanya terlihat di UI Prometheus. Itu gap go-live, bukan PASS.

## 10. Batasan dan status

- **Satu writer.** Jangan menambah replika `app` atau menaruh SQLite di
  NFS/SMB. Skala horizontal hanya lewat profil Vercel.
- **Tanpa PITR.** RPO mengikuti interval backup terakhir; Litestream/WAL
  archiving belum dipasang.
- **SQLite tidak terenkripsi.** Enkripsi volume/host dan backup; jangan
  mengklaim database terenkripsi.
- **Belum live.** Tidak ada klaim TLS, UPS, restore, monitoring live, atau
  suite penuh yang dijalankan dari P9-01/P9-05.

| Gate | Status | Bukti/blocker |
|---|---|---|
| Compose `docker-compose.vps.yml` | Tersedia, belum divalidasi P9-01 | butuh Docker/Compose |
| `scripts/deploy-vps.sh` / `scripts/rollback-vps.sh` | Tersedia (P5-08) | uji di host nyata belum |
| `scripts/backup-sqlite.sh` + `backup:verify` | Tersedia (P5-06/P5-09) | drill live belum |
| Monitoring P5-07 | Tersedia config statis | Prometheus/collector belum dijalankan |
| Alert delivery | **BELUM** | Tidak ada Alertmanager/receiver |
| TLS host | **UNVERIFIED LIVE** | butuh domain/DNS |
| Restore drill | **UNVERIFIED LIVE** | butuh host + backup nyata |
| Deploy produksi | **UNVERIFIED LIVE** | belum ada host |
