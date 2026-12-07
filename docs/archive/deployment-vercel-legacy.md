<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/deployment/vercel.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Profil `prod-tidb`: TiDB Cloud Starter + Vercel

Status: **konfigurasi dan runbook saja.** Belum ada instance TiDB yang dibuat
dan belum ada deployment Vercel dari repo ini. Gate **T0 / P6-02 masih
BLOCKED** sampai kredensial TiDB Cloud, project/token Vercel, dan plan Vercel
yang mendukung service binding/daemon tersedia.

Kode aplikasi dan image sudah mendukung MySQL/TiDB: `pdo_mysql` terpasang di
`Dockerfile` dan `Dockerfile.vercel`, `config/database.php` memetakan
`MYSQL_ATTR_SSL_CA` dan `DB_MYSQL_TIMEZONE`, dan `minepos_mining.db` punya
adapter MySQL (`DB_DRIVER=mysql`).

## Kenapa TiDB untuk Vercel

Vercel Functions dan container service memakai filesystem ephemeral. SQLite
tidak didukung di profil ini: file database hilang saat redeploy/cold start
dan tidak bisa dibagi antar instance. Profil `lite-sqlite` hanya berlaku untuk
satu server persisten, bukan Vercel. TiDB Cloud Starter kompatibel dengan
MySQL, jadi Laravel dan layanan Python memakai driver `mysql` yang sama.

## Topologi

`vercel.json` mendefinisikan dua service:

| Service | Source | Runtime | Catatan |
|---|---|---|---|
| `web` | root repo | container, `Dockerfile.vercel` (FrankenPHP) | semua trafik HTTP lewat rewrite `/(.*) → web` |
| `mining` | `datamining/` | FastAPI (`api:app`) | internal saja; `DATAMINING_URL` diinjeksi sebagai service binding |

Base image yang di-pin tidak diubah. Default ENV `Dockerfile.vercel` memakai
`CACHE_STORE=database`, `SESSION_DRIVER=database`, dan
`QUEUE_CONNECTION=database` supaya web service dan daemon queue berbagi state
lewat TiDB. Variable project Vercel menimpa default tersebut.

Gap yang harus diverifikasi saat gate: `vercel.json` hanya mendefinisikan dua
service, `web` dan `mining`. Tidak ada service queue worker. `mining` adalah
FastAPI (`api:app`), bukan worker Laravel, jadi ia tidak memproses tabel `jobs`.
Konsumen queue harus berupa Vercel daemon/background service (tergantung plan)
atau worker host eksternal yang memakai `QUEUE_CONNECTION=database` yang sama.
Tanpa itu, baris `RunDataMiningJob` tertahan di tabel `jobs` dan UI menampilkan
run berstatus pending. Ini blocker P6-02, bukan sekadar catatan.

## Environment

Sumber kebenaran: `.env.tidb.example`. Kunci minimum:

```dotenv
DB_CONNECTION=mysql
DB_HOST=<gateway>.tidbcloud.com
DB_PORT=4000
DB_DATABASE=minepos
DB_USERNAME=<user>
DB_PASSWORD=<secret>
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
DB_MYSQL_TIMEZONE=+07:00

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=auto
AWS_BUCKET=
AWS_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
AWS_USE_PATH_STYLE_ENDPOINT=true
```

Pemetaan dari setelan lokal ke Vercel:

| Lokal (`docker-compose.yml`) | Vercel/TiDB | Catatan |
|---|---|---|
| `DB_HOST=pgsql` | gateway TiDB | hostname beda, driver beda |
| `DB_PORT=5432` | `4000` | port publik TiDB, wajib TLS |
| `FILESYSTEM_DISK=local` | `s3` | filesystem Vercel ephemeral |
| `CACHE_STORE=database` | `database` atau Upstash Redis | Redis lebih cepat, tapi menambah dependensi |
| `QUEUE_CONNECTION=database` | `database` | worker harus proses terpisah |
| `APP_URL=https://pos.example.com` | `https://<project>.vercel.app` | HTTPS wajib untuk cookie aman |
| `TRUSTED_PROXIES` | tidak perlu diisi manual | Vercel menangani proxy |

`DATAMINING_URL` diinjeksi oleh service binding `web`. Jangan set manual.
Jangan pernah commit kredensial asli; `.env*` sudah masuk `.dockerignore`.

## Feature flag

Flag per profil dibaca dari `config/features.php` lewat `App\Support\Feature`.
Jangan memanggil `env('FEATURE_*')` langsung di controller atau service, karena
nilainya harus tetap sama saat config di-cache.

| Kunci config | Env | Default | Dipakai untuk |
|---|---|---|---|
| `features.customer_web` | `FEATURE_CUSTOMER_WEB` | `true` | permukaan pelanggan |
| `features.datamining` | `FEATURE_DATAMINING` | `true` | modul data mining |
| `features.prophet` | `FEATURE_PYTHON_PROPHET` | `true` | pipeline Prophet di layanan `mining` |
| `features.qris_proof` | `FEATURE_QRIS_PROOF` | `true` | unggah bukti QRIS |
| `features.receipt_whatsapp` | `FEATURE_RECEIPT_WHATSAPP` | `true` | struk dan tautan WhatsApp |

Status pemakaian: flag dan helper sudah ada (`app/Support/Feature.php`), tetapi
belum dipakai untuk memotong route atau controller. Sampai pemotongan itu masuk
ke kode, **jangan** mengandalkan flag saja untuk profil ini. Matikan fitur yang
belum lulus gate secara manual, dan catat di bukti gate.

`.env.tidb.example` belum memuat kunci `FEATURE_*`, sehingga tanpa set eksplisit
semua flag memakai default `true`. Set nilainya di project Vercel, jangan
mengandalkan default untuk fitur yang belum lulus gate.

Untuk `prod-tidb`, urutan yang disarankan sebelum gate lulus:
`FEATURE_QRIS_PROOF=false` (bukti masih di disk `local`, lihat bagian Object
storage) dan `FEATURE_PYTHON_PROPHET=false` bila layanan `mining` belum siap.
`FEATURE_DATAMINING` tetap boleh `true` selama run hanya dipicu manual dan
worker queue sudah berjalan.

## TLS

- TiDB Cloud mewajibkan TLS. Gateway publik mendengarkan di **port 4000**.
- CA yang dipakai adalah Let's Encrypt **ISRG Root X1**. Image Debian bookworm
  dan Alpine sudah memercayainya lewat `/etc/ssl/certs/ca-certificates.crt`.
  PHP mengekspos bundle itu melalui `MYSQL_ATTR_SSL_CA`.
- Jika memakai image minimal tanpa `ca-certificates`, pasang paketnya atau
  mount bundle dan arahkan `MYSQL_ATTR_SSL_CA` ke file itu.
- Verifikasi sebelum gate:

```bash
openssl s_client -connect <gateway>.tidbcloud.com:4000 \
    -servername <gateway>.tidbcloud.com </dev/null 2>/dev/null \
  | openssl x509 -noout -issuer -subject -dates
```

Rantai issuer harus berakhir di ISRG Root X1. Jangan matikan verifikasi
sertifikat.

## Batasan TiDB Cloud Starter

| Batas | Nilai | Konsekuensi |
|---|---|---|
| Request Units (RU) | **50 juta RU/bulan** per instance | koneksi baru ditolak/di-throttle saat habis |
| Koneksi bersamaan | **400** (tier berbayar sampai **5000**) | `Connection limit exceeded`; batasi concurrency function |
| Memori per query | **256 MiB** | scan/agregasi besar gagal |
| Umur koneksi | bisa diputus setelah **30 menit** | worker berumur panjang harus reconnect |
| Idle timeout (public AWS) | sekitar **340 detik** | jangan simpan koneksi PDO idle |
| Storage | 5 GiB row + 5 GiB columnar | cukup untuk dataset ini, bukan arsip event mentah |
| Foreign key | didukung sejak v6.6, **GA v8.5** | `CASCADE`, `SET NULL`, `RESTRICT` tersedia |

### Catatan umur koneksi

- Biarkan `PDO::ATTR_PERSISTENT` mati (default Laravel). Setiap invocation
  HTTP membuka koneksi pendek; itu pola yang diinginkan di Vercel.
- Daur ulang queue worker dengan `--max-time=1500` (25 menit) supaya tidak ada
  proses memegang koneksi melewati batas 30 menit:

```bash
php artisan queue:work --queue=datamining --tries=1 --timeout=900 --max-time=1500
```

- Jika muncul error koneksi, retry dengan backoff dan kurangi concurrency
  function. Jangan langsung menaikkan pool. Starter adalah multi-tenant
  bersama.
- Jangan menambah env `DB_CONNECTION_LIFETIME`: Laravel standar tidak membaca
  variabel itu. Umur koneksi dikendalikan oleh daur ulang proses dan PDO
  non-persistent.

## Migrasi dan seeding

Jalankan migrasi dari workstation yang bisa menjangkau TiDB. Function Vercel
tidak punya shell interaktif.

```bash
# Nilai produksi diekspor di shell ini; menimpa .env.
export DB_CONNECTION=mysql
export DB_HOST=<gateway>.tidbcloud.com
export DB_PORT=4000
export DB_DATABASE=minepos
export DB_USERNAME=<user>
export DB_PASSWORD='<secret>'
export MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
export DB_MYSQL_TIMEZONE=+07:00

php artisan migrate --force --no-interaction
php artisan migrate:status
```

Di macOS, bundle CA biasanya ada di `/etc/ssl/cert.pem` atau
`$(brew --prefix)/etc/ca-certificates/cert.pem`. Pakai yang ada.

Hasil yang diharapkan: semua migrasi berstatus `Ran`. Repo saat ini punya 25
file migrasi; angka itu bisa berubah. Catat jumlah sebenarnya di bukti gate.
Plan menyebut "19/19" sebagai angka historis. Setelah migrasi, jalankan cek FK
dan dua order simultan dari checklist gate.

Seeding produksi:

```bash
php artisan db:seed --class=SettingSeeder --force
php artisan make:filament-user        # admin pertama, interaktif
```

Jangan jalankan `DatabaseSeeder`, `DemoCafeSeeder`, atau `UserSeeder` terhadap
TiDB. Semuanya demo-only dan `DatabaseSeeder` menolak berjalan di luar
local/testing.

## Guard RU, memori, dan timeout

- Jaga setiap query dashboard/laporan pada rentang tanggal terbatas. Nilai
  batas ada di `config/limits.php` (`LIMIT_*`, default dari plan bagian 19.2)
  dan ditegakkan lewat `App\Support\QueryGuard`. Prosedur degradasi lengkap ada
  di [limit-runbook.md](../limit-runbook.md).
- Jangan `SELECT *` pada tabel besar. Paginate daftar, queue export dan data
  mining.
- Pakai rentang half-open (`>= from`, `< to + 1 hari`) agar index terpakai.
- Jalankan `EXPLAIN` untuk query laporan baru. Full scan bisa membakar RU dan
  memori.
- Batasi 4 query data mining: training 180 hari (maksimum 365), forecast 30
  hari (maksimum 90). Batas 256 MiB berlaku per query, bukan per request.

### Alert RU

Konfigurasi alert/budget di TiDB Cloud:

| Threshold | Perkiraan RU |
|---|---:|
| 70% | 35.000.000 |
| 85% | 42.500.000 |
| 95% | 47.500.000 |

Routing alert: email + chat on-call. Pantau juga error memori query dan error
connection limit. Ambang alert di atas hanya untuk pemantauan, bukan ambang
mode aplikasi. Mode degradasi dihitung `App\Support\LimitGuard` dari
`config/limits.php`:

| Mode | Ambang (`*_ru_percent`) | Perilaku |
|---|---|---|
| `NORMAL` | di bawah 70% | semua fitur aktif |
| `CONSERVE` | 70% | dashboard dari cache, data mining berat dan export ditahan |
| `READ_ONLY` | 90% | tulis ditolak dengan pesan jelas, baca memakai cache |
| `MAINTENANCE` | 100% | 503 + `Retry-After`, job ditahan |

`LIMIT_MODE` eksplisit selalu menang atas persentase. Operasional: saat
`CONSERVE`, hentikan data mining berat dan export besar. Saat `READ_ONLY`, jangan
lakukan transaksi baru sampai RU turun, lalu upgrade kuota atau fallback ke
PostgreSQL (Neon/Supabase/VPS). Langkah per ambang dan perintah pemulihannya ada
di [limit-runbook.md](../limit-runbook.md); tabel di atas hanya ringkasan agar
tidak ada dua sumber yang berbeda.

## Vercel Functions dan daemon

| Limit platform | Hobby | Pro |
|---|---|---|
| Durasi function | 300 s | 800 s (1800 s beta) |
| Memori | 2 GB | 4 GB |
| Bundle | 250 MB (500 MB untuk Python) | kisaran sama |
| Filesystem | ephemeral | ephemeral |

Konsekuensinya:

- Data mining dikirim ke queue. Jangan menjalankan pipeline 900 detik di dalam
  request HTTP.
- Export dipecah per chunk dan di-queue (100 ribu baris per chunk).
- File upload harus masuk object storage, bukan `/tmp` atau `storage/`.
- Daemon queue butuh permukaan proses terpisah. Jika plan Vercel tidak
  menyediakan daemon, jalankan worker eksternal dan arahkan ke TiDB serta
  object storage yang sama (misalnya VPS kecil, Fly, atau Railway). Pakai
  `QUEUE_CONNECTION=database` di kedua sisi.

## Object storage

`FILESYSTEM_DISK=s3` dengan endpoint S3-compatible (Cloudflare R2 atau S3).
Vercel Blob **tidak** dipakai. Layanan itu bukan object storage yang
kompatibel dengan API S3. Isi placeholder `AWS_*` di template env lama.

Gap yang harus diverifikasi saat gate: `UploadQrisProofAction` menulis bukti ke
disk privat `local` (`app/Actions/UploadQrisProofAction.php`, `DISK = 'local'`,
direktori `qris-proofs`). Disk `local` menunjuk ke `storage/app/private` pada
filesystem container, dan itu ephemeral di Vercel. Mengubah `FILESYSTEM_DISK=s3`
tidak menolong karena action tersebut memilih disk secara eksplisit. Bukti bisa
hilang saat redeploy atau pindah instance.

Konsekuensi: anggap "bukti QRIS di object storage" sebagai item gate sebelum
mengaktifkan QRIS di `prod-tidb`. Jika belum diperbaiki, set
`FEATURE_QRIS_PROOF=false` untuk profil ini. Perbaikan kode (membaca disk dari
config privat terpisah, misalnya `QRIS_PROOF_DISK=s3`) belum dikerjakan dan
bukan bagian dari dokumen ini.

## Prosedur deploy (saat akses tersedia)

1. Buat instance TiDB Cloud Starter, lalu generate password database.
2. Tambahkan variable project Vercel dari `.env.tidb.example`.
3. Deploy preview, lalu jalankan migrasi dari workstation (lihat di atas).
4. Verifikasi: login, buat order, dua order simultan, FK cascade/restrict,
   satu run data mining, satu upload gambar, satu bukti QRIS (jika aktif).
5. Catat pemakaian RU untuk 4 query data mining dan dashboard. Sesuaikan batas
   tanggal jika ada query mendekati 256 MiB.
6. Promote ke production hanya setelah Gate T0 lulus.

Rollback: instant rollback Vercel mengembalikan kode, bukan data. Migrasi
bersifat forward-only. Backup TiDB dulu (TiDB Cloud backup atau `mysqldump`
dari workstation), baru rollback kode.

## Status gate

| Gate | Status | Blocker |
|---|---|---|
| T0: instance TiDB, migrasi, FK, order simultan, benchmark RU/memori | **BLOCKED** | akun + kredensial TiDB Cloud |
| P6-02: deploy preview/production Vercel + TiDB + storage + daemon | **BLOCKED** | project/token Vercel, plan yang mendukung service/daemon |
| Cek statis lokal (compose/config/script) | PASS | tidak ada |
| Verifikasi TLS ke gateway nyata | BELUM | belum ada instance |
| Deploy nyata | BELUM | belum ada akses |

Dokumen ini tidak mengklaim ada verifikasi live TiDB maupun Vercel.

## Catatan operasional tambahan

Rincian lengkap ada di bagian "Topologi" dan "Object storage" di atas. Ringkas:

- **Bukti QRIS.** Action menulis ke disk `local` secara hardcoded, jadi
  mengubah `FILESYSTEM_DISK` tidak cukup. Sampai disk privat dipindah ke
  S3-compatible, set `FEATURE_QRIS_PROOF=false` untuk profil ini.
- **Queue.** `vercel.json` belum punya daemon. Pakai Vercel
  daemon/background service atau worker host eksternal dengan
  `QUEUE_CONNECTION=database`. Pantau backlog dengan
  `php artisan queue:monitor` dan langkah di `docs/limit-runbook.md`.
