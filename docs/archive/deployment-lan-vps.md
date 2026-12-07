<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/deployment/vps.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Produksi (LAN cafe atau VPS)

Stack produksi utama: PostgreSQL 18 di Compose, Laravel di belakang
FrankenPHP, worker queue, FastAPI untuk data mining (opsional lewat profile
`mining`), dan Caddy untuk TLS. Cocok untuk server LAN kafe atau VPS kecil.

## Stack Compose

`docker-compose.yml` berisi:

| Service | Peran | Profile |
|---|---|---|
| `pgsql` | PostgreSQL 18 + healthcheck | selalu |
| `app` | image FrankenPHP/NGINX di port 80 | selalu |
| `datamining-worker` | `queue:work --queue=datamining` (concurrency 1) | selalu |
| `worker` | `queue:work --queue=default,exports` (ekspor laporan) | selalu |
| `datamining` | FastAPI di 8001, limit memori 1 GB | `mining` (opsional) |

Mulai semuanya:

```bash
cp .env.example .env
# isi nilai produksi (lihat di bawah)
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
```

> `docker-compose.override.yml` (development) dimuat otomatis oleh
> `docker compose up`. Di server, wajib pakai `-f docker-compose.yml
> -f docker-compose.prod.yml` eksplisit. Aktifkan data mining dengan
> `--profile mining` bila fitur FastAPI dibutuhkan.

Minimum `.env` produksi:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...            # php artisan key:generate --show
APP_URL=https://pos.example.com
LOG_CHANNEL=stderr
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=pgsql
DB_PORT=5432
DB_DATABASE=minepos
DB_USERNAME=minepos
DB_PASSWORD=<password-acak-kuat>

# Shared secret POST /run antara Laravel dan service datamining.
DATAMINING_API_KEY=<secret-acak-kuat>

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

# Alamat app dilihat dari Caddy. Caddy di host Linux biasanya memakai
# gateway bridge Docker (172.x); Caddy container memakai IP container.
# Verifikasi di log Laravel sebelum memercayai nilai ini.
TRUSTED_PROXIES=172.18.0.1

# Bind port yang dipublikasikan ke loopback saja (lihat Firewall).
PROD_APP_PORT=127.0.0.1:8081
FORWARD_DB_PORT=127.0.0.1:5432
```

Jalankan migrasi setelah database sehat:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan db:seed --class=SettingSeeder --force
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan make:filament-user
```

Jangan jalankan `DatabaseSeeder`, `DemoCafeSeeder`, atau `UserSeeder` di
instalasi kafe sungguhan.

Catatan Compose: overlay prod menjalankan kode dari image immutable dan hanya
memakai named volume `storage-data`. Bind mount seluruh repo
(`.:/var/www/html`) hanya ada di `docker-compose.override.yml` (development).

## Caddy TLS

Container hanya mempublikasikan HTTP di `127.0.0.1:8081`. Terminasi TLS di
Caddy. Untuk satu VPS, Caddy di host adalah pilihan paling sederhana:

```caddyfile
# /etc/caddy/Caddyfile
pos.example.com {
    encode zstd gzip
    reverse_proxy 127.0.0.1:8081
}
```

```bash
sudo systemctl reload caddy
```

Caddy mengambil dan memperbarui sertifikat Let's Encrypt otomatis. Port 80 dan
443 harus bisa dijangkau dari internet.

Jika Caddy dijalankan sebagai container, hubungkan ke network Compose dan
proxy ke service `app`:

```yaml
services:
  caddy:
    image: caddy:2-alpine
    ports: ["80:80", "443:443"]
    volumes:
      - ./Caddyfile.host:/etc/caddy/Caddyfile:ro
      - caddy-data:/data
      - caddy-config:/config
    networks: [pos]
```

```caddyfile
pos.example.com {
    encode zstd gzip
    reverse_proxy app:80
}
```

Untuk hostname LAN tanpa sertifikat publik, pakai internal CA Caddy:

```caddyfile
pos.lan {
    tls internal
    reverse_proxy 127.0.0.1:8081
}
```

`caddy trust` memasang root CA di server. Setiap HP/tablet yang memasang PWA
harus memercayai root certificate yang sama secara manual. Domain publik
dengan sertifikat nyata lebih sederhana untuk perangkat staf.

## PWA wajib HTTPS

Service worker, prompt install, dan akses kamera (`getUserMedia`, dipakai
untuk scan QR) hanya berjalan di **secure context**: HTTPS atau `localhost`.
Di `http://192.168.x.x` aplikasi tetap terbuka, tetapi tidak bisa dipasang
sebagai PWA dan fitur offline/kamera gagal. Karena itu TLS wajib untuk profil
LAN.

Checklist:

- `APP_URL` memakai `https://`.
- `SESSION_SECURE_COOKIE=true`.
- Caddy mengirim `X-Forwarded-*`; `TRUSTED_PROXIES` cocok dengan Caddy
  (`127.0.0.1` untuk Caddy di host).
- Sertifikat valid menurut jam/timezone perangkat.
- Pasang ulang PWA setelah pindah dari HTTP ke HTTPS.

## Firewall

Default-deny inbound. Buka hanya 80/443 dan SSH dari LAN admin:

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow from 192.168.1.0/24 to any port 22 proto tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

Jangan ekspos PostgreSQL (5432) atau port app (8081) ke LAN/internet.
FastAPI (8001) tidak dipublikasikan sama sekali; hanya network Compose yang
bisa menjangkaunya. Pastikan port yang dipublikasikan terikat ke `127.0.0.1`
seperti contoh `.env` di atas. Kalau mesin lain perlu mengakses app, lewat
Caddy, bukan 8081.

Periksa hasil binding (8001 tidak boleh muncul):

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
ss -lntp | grep -E ':(80|443|8081|5432)\b'
```

## UPS

POS harus tahan listrik mati singkat tanpa merusak database atau kehilangan
order yang sedang berjalan.

- Pakai UPS USB/serial dengan NUT (`nut-client`/`upsmon`) atau apcupsd.
- Konfigurasi `MONITOR ups@localhost 1 admin <password> primary` dan perintah
  shutdown saat baterai lemah yang menghentikan stack dengan rapi:
  `cd /opt/minepos && docker compose -f docker-compose.yml -f docker-compose.prod.yml stop`.
- Biarkan PostgreSQL shutdown sebelum OS. Jangan cabut daya paksa.
- Uji di lab: simulasi `upsmon -c fsd`, pastikan
  `docker compose -f docker-compose.yml -f docker-compose.prod.yml ps`
  menunjukkan stack berhenti dan mesin mati dengan bersih.
- Setelah daya kembali, start stack dan cek `/up`, `/health`, serta
  `migrate:status`.

Instalasi SQLite lite juga butuh UPS. WAL tahan crash, tetapi power cut tanpa
shutdown rapi tetap menambah waktu recovery.

## Backup dan restore

Backup sebelum setiap migrasi atau perubahan skema. Prosedur lengkap dan
RPO/RTO ada di `docs/backup-restore.md`.

```bash
# Stack Compose hidup, tanpa password di command line:
PG_COMPOSE_SERVICE=pgsql ./scripts/backup-postgres.sh

# Verifikasi arsip
sha256sum -c storage/backups/postgres-minepos-<ts>.dump.sha256
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T pgsql pg_restore -l < storage/backups/postgres-minepos-<ts>.dump | head
```

Cron harian (host):

```cron
15 2 * * * cd /opt/minepos && PG_COMPOSE_SERVICE=pgsql ./scripts/backup-postgres.sh >> storage/logs/backup.log 2>&1
```

Salin dump ke luar mesin (disk kedua/NAS/object storage). Backup di disk yang
sama dengan PostgreSQL bukan backup.

Restore ke database baru dulu, lalu switch:

```bash
./scripts/restore-postgres.sh storage/backups/postgres-minepos-<ts>.dump minepos_restore
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
# verifikasi, lalu arahkan DB_DATABASE ke database hasil restore
```

`restore-postgres.sh --force` mengganti objek yang sudah ada di dump;
`--recreate` menghapus lalu membuat ulang database. Keduanya menulis safety
dump lebih dulu.

## Smoke test setelah deploy

Jalankan berurutan di server dan di satu perangkat staf:

```bash
curl -fsS https://pos.example.com/up
docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile mining exec datamining python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8001/health')"
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec pgsql pg_isready -U "$DB_USERNAME" -d "$DB_DATABASE"
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
```

Checklist manual:

1. Login admin Filament dan login kasir.
2. Buka menu pelanggan lewat QR meja, buat satu order.
3. Buat order dari kasir, bayar tunai, cek struk/riwayat.
4. Dua order simultan dari dua perangkat, pastikan stok tidak minus.
5. Jalankan satu data mining, tunggu status selesai.
6. Upload satu gambar menu, pastikan tampil setelah refresh.
7. Jika QRIS aktif, upload satu bukti dan cek file tersimpan.
8. Install PWA di HP, buka sekali dalam mode offline.
9. Restart stack, pastikan data dan sesi masih ada.

## Monitoring

```bash
curl -fsS https://pos.example.com/up
docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile mining exec datamining python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8001/health')"
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec pgsql pg_isready -U "$DB_USERNAME" -d "$DB_DATABASE"
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
```

Tambahkan uptime check eksternal untuk `https://pos.example.com/up` dan alert
untuk:

- HTTP 5xx atau `/up` gagal.
- PostgreSQL mati atau disk > 80%.
- Sertifikat kedaluwarsa < 14 hari (Caddy memperbarui, tetapi tetap pantau).
- Kedalaman queue (`php artisan queue:monitor datamining`) dan failed jobs.
- Umur file backup > 26 jam.

Catatan: service `datamining` hanya aktif dengan `--profile mining`. Healthcheck
`/health` didefinisikan di base, dan overlay prod memberinya
`restart: unless-stopped`.

## Upgrade dan rollback

```bash
# 1. Backup (lihat di atas)
tag=$(date +%Y%m%d)
docker tag minepos-pos:latest minepos-pos:before-$tag
git pull
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
# smoke test: login, satu order, satu data mining
```

Rollback: restore dump pra-upgrade, checkout revisi sebelumnya, rebuild, lalu
start. Migrasi bersifat forward-only. Jangan jalankan kode lama terhadap skema
yang lebih baru.

## Status gate

| Item | Status | Bukti |
|---|---|---|
| `docker compose -f docker-compose.yml -f docker-compose.prod.yml config` | PASS lokal | exit 0 |
| `bash -n` script backup/restore | PASS lokal | 4 script |
| Smoke test LAN nyata | BELUM | butuh server + perangkat |
| Caddy TLS nyata | BELUM | butuh domain/DNS |
| Uji UPS/shutdown | BELUM | butuh hardware |
| Uji restore penuh | BELUM | drill terjadwal |
