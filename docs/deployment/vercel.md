# Deployment Vercel (`vercel`)

Status: **DRAFT / BLOCKED — belum ada deployment, dan blocker sekarang
terukur.** Vercel tidak diblokir karena belum dicoba, tetapi karena tidak ada
runtime PHP resmi, tidak ada driver Turso/libSQL yang lolos integritas
data/transaksi, dan aplikasi single-writer tidak cocok dengan serverless
multi-instance. Jangan mengaktifkan profil ini di produksi sampai seluruh gate
di §9 ditutup.

Profil ini memakai database Turso/libSQL remote, object storage S3-compatible,
dan container web FrankenPHP. Filesystem container bersifat ephemeral: tidak
ada SQLite file, `storage:link`, atau file bisnis di container.

## 1. Blocker saat ini

**Runtime.** Tidak ada runtime PHP resmi di Vercel (runtime resmi: Node, Bun,
Python, Rust, Go, Ruby, Wasm, Edge, Container). Runtime komunitas `vercel-php`
sudah **archived** dan tidak didukung Vercel; opsi resmi satu-satunya adalah
Container runtime yang masih **Beta**.

**Driver Turso/libSQL.** Semua kandidat gagal pada pengujian yang dapat
diulang. Angka dan reproduksi ada di `.omo/evidence/P6-02b/` dan
`.omo/evidence/P6-02c/`.

**Model writer.** Aplikasi dirancang satu writer (SQLite `BEGIN IMMEDIATE`,
lock stok/order, retry `SQLITE_BUSY`); Vercel menjalankan banyak instance
serverless tanpa koordinasi writer.

| Blocker | Bukti terukur | Pemilik |
|---|---|---|
| Tidak ada runtime PHP resmi | Runtime resmi Vercel tanpa PHP; `vercel-php` **archived**; Container runtime **Beta** | DevOps/P6 |
| Driver native libSQL merusak data | Spike P6-02b: TEXT berbentuk base64 (`dGVzdDEyMw==`) menjadi 5 byte biner; `BEGIN IMMEDIATE` diabaikan; `DB::statement()` mengembalikan `false` padahal statement sukses | DB Engineer/G1 |
| Paket resmi tidak mendukung repo ini | `turso/libsql-laravel` membatasi `illuminate/database` ke major 11 atau 12; repo ini Laravel 13, jadi paket tidak dapat dipasang | DB Engineer/G1 |
| Fork komunitas L13 rusak | `Ben52/libsql-laravel`: crash `0xC0000005` pada string `"0"` dan `""`; teks non-ASCII (`café`, `日本語`, `🚀`) disimpan sebagai BLOB; JSON-shaped TEXT di-auto-decode. Patch CharBox hanya memperbaiki `"0"`/`""`, bukan non-ASCII/JSON | DB Engineer/G1 |
| HTTP driver belum aman | `mis3085/turso-laravel` v2.0.1 memakai predikat `ctype_print` yang sama: non-ASCII menjadi BLOB; transaksi tersebar di beberapa request HTTP dan semantik `BEGIN IMMEDIATE`-nya belum terbukti | DB Engineer/G1 |
| Single-writer vs serverless | Desain aplikasi satu writer; Vercel multi-instance tanpa lock koordinasi | Tech Lead/DB |
| Contract suite Turso belum pernah PASS | `phpunit.turso.xml` tidak dijalankan karena tidak ada driver yang layak diuji | P1-14/P9-05 |
| Adapter S3/R2 belum terpasang | `config/filesystems.php` sudah memetakan disk logis, tetapi `league/flysystem-aws-s3-v3` belum menjadi dependency | P4-08/P6 |
| Image Vercel belum SQLite/libSQL-only | `Dockerfile.vercel` masih memasang driver SQL legacy dan default `SESSION_DRIVER=database`/`CACHE_STORE=database` | P6 |
| `vercel.json` belum punya daemon | Hanya service `web` dan `mining`; tidak ada worker/scheduler | P6 |
| Template env Vercel masih lama | `.env.vercel.example` masih memuat konfigurasi pra-modernisasi dan tidak boleh dipakai | P6-09 |
| Tidak ada project/token Vercel | Tidak ada kredensial di repo | DevOps |

Tidak ada workaround yang diizinkan memakai driver di atas. Driver yang gagal
pada TEXT non-ASCII, JSON, `"0"`/`""`, atau `BEGIN IMMEDIATE` akan merusak data
POS; itu bukan kompromi yang boleh diambil. Container runtime (Beta) juga belum
diuji dengan driver mana pun.

`.env.vercel.example` **bukan** dokumen dan tidak diubah oleh P9-01. Koreksi
template itu adalah pekerjaan P6-09. Sampai selesai, jangan menyalin file
tersebut ke Vercel.

## 2. Topologi target

```text
Client → Vercel router/WAF
   ├── service `web` (container FrankenPHP, Dockerfile.vercel)
   │     ├── Turso/libSQL remote
   │     ├── S3/R2: media, private, exports
   │     ├── cookie session
   │     ├── array cache per request
   │     └── tabel jobs + rate_limits di Turso
   ├── Daemon `worker`    → queue:work default,exports,datamining
   ├── Daemon `scheduler` → schedule:work
   ├── Vercel Cron harian (fallback/komplementer)
   └── service `mining` (FastAPI stateless, binding DATAMINING_URL)
```

Vercel Daemons adalah **public beta**: production only, tanpa autoscale,
instance fixed, storage ephemeral, dan tunduk pada kuota plan. Preview dan
`vercel dev` tidak menjalankan daemon.

## 3. Database dan storage

| Komponen | Target |
|---|---|
| Database | Turso/libSQL remote, `DB_CONNECTION=libsql` |
| `TURSO_DATABASE_URL` | `libsql://<database>-<org>.turso.io` |
| `TURSO_AUTH_TOKEN` | secret, rotasi berkala |
| Session | `cookie`, terenkripsi, `Secure`, `HttpOnly`, `SameSite=Lax` |
| Cache | `array` per request |
| Queue | `database` (tabel `jobs` di Turso) |
| Rate limit | `rate_limits` di Turso (`RATE_LIMIT_STORE=database`) |
| Media publik | bucket S3-compatible (AWS S3/Cloudflare R2), CDN opsional |
| Private (QRIS) | bucket privat + signed URL 5–15 menit |
| Export | bucket privat + signed URL; worker menulis ke S3 |
| Disk lokal | **tidak dipakai** untuk data bisnis |

Vercel Blob tidak dipakai.
Object storage harus S3-compatible (AWS S3 atau Cloudflare R2); adapter
`league/flysystem-aws-s3-v3` wajib ditambahkan sebelum upload/export aktif.

Chart data mining adalah **spec JSON data-only** di `datamining_runs.payload`
(`payload_schema_version` 2), bukan file gambar. Tidak ada disk `datamining`.

## 4. Environment target

| Variable | Nilai target | Rahasia |
|---|---|---|
| `APP_ENV` | `production` | tidak |
| `APP_DEBUG` | `false` | tidak |
| `APP_PROFILE` | `vercel` | tidak |
| `APP_KEY` | hasil `php artisan key:generate --show` | ya |
| `APP_URL` | `https://<project>.vercel.app` | tidak |
| `DB_CONNECTION` | `libsql` | tidak |
| `TURSO_DATABASE_URL` | `libsql://...` | ya |
| `TURSO_AUTH_TOKEN` | token | ya |
| `SESSION_DRIVER` | `cookie` | tidak |
| `SESSION_ENCRYPT` | `true` | tidak |
| `SESSION_SECURE_COOKIE` | `true` | tidak |
| `CACHE_STORE` | `array` | tidak |
| `QUEUE_CONNECTION` | `database` | tidak |
| `DB_QUEUE_RETRY_AFTER` | `1900` | tidak |
| `RATE_LIMIT_STORE` | `database` | tidak |
| `FILESYSTEM_DISK` | `s3` | tidak |
| `EXPORT_DISK` | `s3` | tidak |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` | kredensial bucket | ya |
| `R2_ENDPOINT` | `https://<account-id>.r2.cloudflarestorage.com` | tidak |
| `R2_MEDIA_BUCKET` / `R2_PRIVATE_BUCKET` / `R2_EXPORTS_BUCKET` | nama bucket | tidak |
| `R2_USE_PATH_STYLE_ENDPOINT` | `true` untuk R2 | tidak |
| `DATAMINING_URL` | diinjeksi service binding `web` | tidak |
| `DATAMINING_API_KEY` | secret shared | ya |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` / `warning` | tidak |

Jangan set `DATAMINING_URL` manual bila binding service `mining` aktif. Daemon
worker tidak mewarisi binding milik service `web`; daemon harus diberi binding
sendiri ke service `mining`.

## 5. Capability dan flag

`config/profiles.php` saat ini menetapkan:

| Capability | Vercel | Catatan |
|---|---|---|
| `customer_web`, `customer_api`, `receipt` | true | permukaan pelanggan aktif |
| `qris_proof`, `image_upload` | true | tetapi storage harus S3/R2 |
| `exports` | **false** | tunggu daemon + storage adapter |
| `datamining_run` | **false** | tunggu gate G6 |
| `datamining_snapshot` | true | read-only |
| `filament`, `queue`, `scheduler`, `auth` | true | panel penuh |
| `admin_lite` | false | tidak dipakai di server |

Enam kill switch di `config/features.php`: `customer_web`, `customer_api`,
`qris_proof`, `receipt_whatsapp`, `datamining`, `exports`. Flag hanya dapat
mematikan fitur yang diizinkan capability; flag tidak boleh menyalakan
`exports`/`datamining_run` bila capability-nya false.

Jangan mengaktifkan export atau run mining di Vercel sebelum:
- daemon worker/scheduler tersedia dan diuji di production;
- adapter S3/R2 terpasang dan upload/download diuji;
- queue `exports` dan `datamining` benar-benar dikonsumsi.

## 6. Migrasi dan deploy

Migrasi dijalankan dari CI/workstation yang dapat menjangkau Turso, bukan dari
request Vercel:

```bash
export DB_CONNECTION=libsql
export TURSO_DATABASE_URL='libsql://...'
export TURSO_AUTH_TOKEN='...'

php artisan migrate --force --no-interaction
php artisan migrate:status
php artisan db:doctor
```

Seed produksi:

```bash
read -r -s MINE_OWNER_PASSWORD
MINE_OWNER_PASSWORD="$MINE_OWNER_PASSWORD" \
    php artisan db:seed --class=ProductionSeeder --force
unset MINE_OWNER_PASSWORD
```

Deploy target (setelah gate):

1. `vercel deploy --prod` (atau pipeline setara).
2. Pastikan config/route/view cache dibangun saat container start.
3. Smoke: login admin/kasir, order, struk, piutang, upload gambar, QRIS proof,
   satu export, satu mining (bila diaktifkan).
4. Catat hasil di evidence; jangan menulis PASS tanpa artefak.

Rollback:

- Promote deployment sebelumnya di Vercel.
- Restore branch/PITR Turso. Rollback kode tidak mengembalikan data.
- Migrasi expand-only; jangan `migrate:rollback` di produksi.

## 7. Daemon dan cron

Target `vercel.json` (belum diterapkan; bentuk field diverifikasi P0-06 dan
tetap `[PERLU VERIFIKASI: DevOps, G6]`):

```json
"daemons": {
  "worker": {
    "root": ".",
    "entrypoint": "Dockerfile.vercel",
    "instances": {"sin1": 1},
    "command": ["php", "artisan", "queue:work", "--queue=default,exports,datamining", "--sleep=3", "--tries=1", "--timeout=1800"],
    "bindings": [
      {"type": "service", "service": "mining", "env": "DATAMINING_URL"}
    ],
    "terminationGracePeriodSeconds": 60
  },
  "scheduler": {
    "root": ".",
    "entrypoint": "Dockerfile.vercel",
    "instances": {"sin1": 1},
    "command": ["php", "artisan", "schedule:work"],
    "terminationGracePeriodSeconds": 30
  }
}
```

Rencana:

| Plan | Daemon |
|---|---|
| Pro (default) | Dua daemon selalu-on (worker + scheduler) |
| Hobby (pilot) | Satu daemon 1 GiB dengan Supervisor menjalankan `queue:work` + `schedule:work`, konservatif ≤9 hari |

Hobby juga dibatasi 420 GB-hours + 5 Active CPU-hours/bulan; daemon berhenti
saat kuota habis. Jangan mengandalkan Vercel Cron per menit di Hobby (hanya
sekali/hari); per-minute membutuhkan Pro. Angka plan wajib diverifikasi di
dashboard Vercel.

## 8. Batasan yang harus diuji sebelum go-live

- Ukuran cookie session: Filament/Livewire dengan cookie session harus diuji
  untuk login admin, pagination, dan update Livewire.
- Cold start dan durasi request; pekerjaan > 5 detik masuk queue.
- Body upload dan batas request Vercel.
- Koneksi Turso: latensi, reconnect, dan batas koneksi/kuota.
- WAF/rate limit platform sebagai lapisan tambahan, bukan pengganti
  `rate_limits` aplikasi.
- Daemon hanya production; preview tidak membuktikan worker/scheduler.
- Rollback Turso branch/PITR dan migrasi expand-only.
- `APP_KEY` rotasi akan menginvalidasi cookie/session.

## 9. Status gate

| Gate | Status | Blocker |
|---|---|---|
| Runtime PHP Vercel | **BLOCKED** | tidak ada runtime PHP resmi; `vercel-php` arsip; Container runtime Beta |
| G1 spike driver libSQL/Turso | **BLOCKED (terukur)** | native ext: base64 TEXT rusak, `BEGIN IMMEDIATE` diabaikan, `DB::statement()` false; paket resmi: butuh `illuminate/database` 11–12; fork L13: crash `"0"`/`""`, non-ASCII BLOB, JSON auto-decode; HTTP: non-ASCII BLOB, transaksi belum terbukti |
| Turso contract suite | **BLOCKED** | tidak ada driver kandidat yang lolos; `phpunit.turso.xml` belum dijalankan |
| Model writer | **BLOCKED** | single-writer vs multi-instance serverless |
| Storage S3/R2 adapter | **BLOCKED** | `league/flysystem-aws-s3-v3` belum ada |
| `vercel.json` daemon | **BELUM** | schema/kuota belum diverifikasi |
| P6-02 deploy preview/production | **BLOCKED** | project/token Vercel |
| `.env.vercel.example` | **STALE** | P6-09 |
| Deploy live | **TIDAK ADA** | belum ada kredensial |

Dokumen ini tidak mengklaim ada deployment Vercel, instance Turso, bucket
S3/R2, daemon, atau smoke live.
