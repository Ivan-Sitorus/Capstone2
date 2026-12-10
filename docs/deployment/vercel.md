# Deployment Vercel (`vercel`)

Status: **MINING WEB SYNCHRONOUS TERBUKTI E2E (2026-12-10, P6-15) — smoke
deployment, belum production-ready.** Container FrankenPHP berjalan sebagai
Vercel Service, migrasi dan seed produksi dijalankan sekali dari workstation,
`/kasir/login` merender UI asli, login owner ke Filament `/admin` dan login
kasir berhasil dengan **`TRUSTED_PROXIES` kosong**, dan satu order dibuat lewat
UI kasir dengan `order_items.public_id` terisi. Data tersimpan di Turso Cloud
dan diverifikasi setelah cold start. Ekspor laporan tersedia di Vercel: XLSX
dihasilkan sinkron dan dialirkan langsung ke browser, tanpa worker dan tanpa
S3. Layanan mining Python berjalan sebagai container service kedua (`/mining`,
health 200). Sejak P6-13, Filament memanggil `POST {DATAMINING_URL}/run`
secara sinkron (tanpa queue) untuk profil `vps` dan `vercel`; `android` tetap
tanpa capability `datamining_run`. Deployment P6-15 membuktikan jalur
web → mining di Vercel: association selesai 6 detik pada panggilan dingin dan
0–1 detik saat hangat, Prophet 2 detik pada horizon 2 hari, payload v2
tersimpan tanpa base64/gambar, dan tabel `jobs`/`failed_jobs` tetap kosong.
Worker dan scheduler tetap belum ada, tetapi mining web tidak bergantung
padanya.

| Item | Nilai terukur |
|---|---|
| Deployment final | `dpl_BF9Jdt3b6LLDDYSNSybXPtLF77o1` (READY, production; P6-15) |
| URL publik | https://capstone2-p604-smoke.vercel.app |
| Layanan mining | https://capstone2-p604-smoke.vercel.app/mining — `/mining/health` 200, JSON data-only |
| Jalur mining web | Filament → `DataMiningRunner` → `POST {DATAMINING_URL}/run` sinkron; `vercel.datamining_run=true`; **E2E PASS (P6-15)** |
| Project Vercel | `capstone2-p604-smoke` (team `niohasts-projects`) |
| Runtime | Container, 2048 MB, timeout 300 s; region `sin1` |
| Build final | **90,78 s** `timeToReady` (build 1m31s + post-build 28s; web image **39,3 s**, mining image **2,4 s**) |
| Build P6-12 | 57,25 s (inspect `timeToReady`; warm cache) |
| Build P6-10 | 92,5 s (inspect duration) |
| Percobaan deploy | 125 s (autoload gagal), 105 s (fix autoload), 60 s (P6-07), 116,8 s (P6-08), 206,0 s (P6-10, signature absolut -> 403), 103 s wall (P6-10 final) |
| Percobaan deploy P6-12 | 130,97 s (mining cold), 90,85 s (perbaikan path `/mining`), 57,25 s (environment final) |
| Percobaan deploy P6-15 | 90,78 s `timeToReady` (web 39,3 s, mining 2,4 s, post-build 28 s) |
| Region container | `sin1`, terbukti `X-Vercel-Id: sin1::sin1::...` |
| `/kasir/login` | 200, HTML 31.072 B, TTFB hangat ~1,0 s (P6-08); dingin 6,21 s (P6-15) |
| Cold start (scale-to-zero) | P6-07: TTFB **5,10 s**; P6-08: TTFB **5,38 s** / total 5,38 s; instance stop 12:01:34Z, boot baru 12:02:38Z; P6-15: TTFB 6,21 s |
| Login owner | `admin@minepos.com` -> Filament `/admin` dashboard (P6-08, P6-10) |
| Login kasir | berhasil dengan user cashier (sesi cookie) |
| Mutasi uji | order `ORD-091226-0002` / `01M9DAK7FJEWX8AYST5R24EH06` (P6-08) |
| `order_items.public_id` | terisi (`01M9DAK7GNTCWQ1TCE62RX1QWE`), 0 NULL (P6-08) |
| Ekspor streaming | `penjualan_2026-12-01_2026-12-09.xlsx`, 7.952 B, HTTP 200 `attachment`, **2,64 s**, audit `rows=4`, `path=null` (P6-10) |
| Mining association (E2E) | **6 s** dingin (run #1), 0–1 s hangat (run #2–#3); payload v2 1.602 B, `wire:loading` terlihat |
| Mining Prophet (E2E) | **2 s** (horizon 2 hari); Livewire `POST .../update` **2.032 ms**; payload v2 2.104 B |
| Queue saat mining | `jobs` = 0, `failed_jobs` = 0, `job_batches` = 0 setelah semua run |
| Data | Turso/libSQL remote; bertahan setelah cold start |
| Upload repo | ~11,9 MB setelah `.vercelignore` (batas 100 MB) |

Bukti mentah ada di `.omo/evidence/P6-15/` (terbaru), `.omo/evidence/P6-13/`,
`.omo/evidence/P6-12/`, `.omo/evidence/P6-10/`, `.omo/evidence/P6-08/`, dan
`.omo/evidence/P6-07/`. Pengukuran P6-04/P6-05 tetap disimpan di
`.omo/evidence/P6-04/` dan `.omo/evidence/P6-05/`.

## 1. Batas unggah 100 MB

Vercel mengunggah worktree sebelum membangun image, dan `.gitignore` tidak
menentukan isi unggahan. Deploy P6-04 yang berhasil memakai snapshot sementara
~18 MB karena `nativephp/` tidak tercakup `.vercelignore`.

`.vercelignore` sekarang mengecualikan artefak lokal yang besar. Ukuran yang
diukur pada worktree ini (bukan proyeksi):

| Path | Ukuran lokal | Status |
|---|---:|---|
| `nativephp/` | 1.409 MB | diabaikan |
| `.omo/` | 518 MB | diabaikan |
| `vendor/` | 346 MB | diabaikan (dipasang di image) |
| `node_modules/` | 277 MB | diabaikan (dipasang di image) |
| `tugas-erp-iot*` | ~78 MB | diabaikan |
| `graphify-out/` | 43,5 MB | diabaikan |
| `tests/` | 9,6 MB | diabaikan |
| `storage/logs/` | 4,5 MB | diabaikan |
| `public/build/` | 1,5 MB | diabaikan (dibangun di stage frontend) |
| `docs/` | 1,0 MB | diabaikan (tidak dibaca runtime) |

**Estimasi unggahan setelah `.vercelignore`: 11,88 MB (11,33 MiB), 821 file.**
Itu jauh di bawah batas 100 MB dan tetap menyertakan semua input yang dibaca
`Dockerfile.vercel`: `app/`, `bootstrap/`, `config/`, `database/`, `lang/`,
`packages/`, `patches/`, `public/`, `resources/`, `routes/`, `tools/`,
`composer.json`, `composer.lock`, `package.json`, `package-lock.json`,
`vite.config.js`, `Caddyfile`, dan `docker/vercel-entrypoint.sh`.

`docs/` tetap diabaikan karena tidak ada route atau kode runtime yang
membacanya; dokumentasi hidup di repo, bukan di image.

## 2. Turso/libSQL

Driver `libsql` sudah ada di `config/database.php`; aplikasi tidak diubah.
Entrypoint `docker/vercel-entrypoint.sh` menentukan koneksi dari environment:

- `TURSO_DATABASE_URL` terisi -> `DB_CONNECTION=libsql` (remote Turso);
- `TURSO_DATABASE_URL` kosong -> `DB_CONNECTION=sqlite` (fallback ephemeral).

`TURSO_AUTH_TOKEN` dibaca oleh koneksi `libsql` sebagai password. Jangan
menaruh token di image atau repo; isi sebagai secret project Vercel.
Runbook operasi Turso (provisioning, rotasi token, migrasi rilis, PITR, kuota,
dan insiden) ada di [`turso.md`](turso.md).

### Migrasi: satu langkah rilis, bukan container start

**Pilihan: migrasi dijalankan sekali per rilis dari CI/workstation, bukan dari
entrypoint container.** Alasannya:

- Turso adalah satu database remote yang dipakai bersama semua instance.
- Vercel dapat menyalakan beberapa instance container secara bersamaan saat
  trafik naik atau setelah scale-to-zero.
- Migrator Laravel tidak memiliki lock lintas-proses. Dua instance yang
  menjalankan `migrate --force` bersamaan dapat menabrak migrasi yang sama dan
  membuat container gagal boot.
- Panduan resmi Vercel untuk Laravel + Docker juga menyarankan migrasi sebagai
  langkah rilis terpisah dan melarang migrasi saat container start karena
  alasan yang sama.

Perintah rilis (jalankan dari CI/workstation yang bisa menjangkau Turso, dengan
PHP 8.5 dan FFI aktif seperti image):

```bash
export DB_CONNECTION=libsql
export TURSO_DATABASE_URL='libsql://<database>-<organization>.turso.io'
export TURSO_AUTH_TOKEN='<token>'

php artisan migrate --force --no-interaction
php artisan migrate:status
```

**Status P6-07 (2026-12-09):** database Turso masih baru dan kosong
(`migrate:status` melaporkan "Migration table not found"), sehingga
`migrate:fresh` dipakai **sekali** dari workstation. Hasil: 29 migrasi terpasang
dalam 34 s (WAN), `migrations` = 29 baris. `DatabaseSeeder` tidak dijalankan
karena seeder itu demo-only dan menolak environment non-local; seed minimal yang
dijalankan adalah `ProductionSeeder` (memanggil `SettingSeeder`): satu owner
`admin@minepos.com` dan 7 baris `app_settings`. `public_ids:verify` melaporkan
**0 NULL di 14 tabel**. Satu run pertama sempat `Segmentation fault` saat
teardown FFI setelah mencetak hasil OK; run ulang keluar 0 (lihat batasan FFI di
`turso.md`). Jangan ulangi `migrate:fresh` setelah database berisi data.

Entrypoint hanya menjalankan `php artisan migrate --force` untuk fallback
SQLite, karena setiap instance memiliki file SQLite sendiri sehingga tidak ada
penulis bersama yang balapan. Untuk `libsql`, entrypoint menulis log
`skipping startup migrations` dan langsung menjalankan FrankenPHP. Dengan
begitu tidak ada migrasi yang berjalan dua kali pada satu rilis.

Seed produksi tetap langkah rilis terpisah:

```bash
read -r -s MINE_OWNER_PASSWORD
MINE_OWNER_PASSWORD="$MINE_OWNER_PASSWORD" \
    php artisan db:seed --class=ProductionSeeder --force
unset MINE_OWNER_PASSWORD
```

## 3. Region dan latensi

Schema `vercel.json` **tidak mendukung `regions` di dalam objek service**
(objek service hanya menerima `root`, `runtime`, `entrypoint`, `bindings`,
`functions`, dan kunci routing/build; `additionalProperties` ditolak). Region
diatur di level proyek melalui `regions`:

```json
"regions": ["sin1"]
```

Itu sudah ditambahkan di `vercel.json`. Pada P6-04 container berjalan di
`iad1` karena tidak ada `regions`. **P6-07 memverifikasi `sin1`:** setiap
respons (login GET, login POST, order POST) membawa
`X-Vercel-Id: sin1::sin1::...`, jadi edge dan container sama-sama di Singapura.
Latensi hangat `/kasir/login` tetap ~2,2 s karena query aplikasi menyeberang WAN
ke Turso (region database terpisah); pin region Vercel tidak menghilangkan
latensi database.

Bila `regions` di `vercel.json` tidak dihormati untuk container service,
setel manual di dashboard: **Project Settings -> Functions -> Function
Regions -> Singapore (`sin1`)** lalu redeploy. Verifikasi dengan
`vercel inspect <deployment> --json` atau header `X-Vercel-Id`
(`sin1::sin1::...`).

## 4. Proxy dan URL HTTPS

Profil `vercel` **memaksa skema https** untuk semua URL yang dibuat aplikasi.
Di `AppServiceProvider::boot()`, ketika profil aktif `vercel`:

```php
URL::forceScheme('https');
URL::forceRootUrl(config('app.url'));
```

Akibatnya `route()`, `asset()`, signed URL, dan endpoint Livewire selalu
`https://...`, terlepas dari skema request yang diterima container. `APP_URL`
profil ini wajib URL produksi https tanpa trailing slash; `forceRootUrl`
membuat host URL tidak bergantung pada header `Host` yang diteruskan proxy.
Profil `vps`, `android`, `local`, dan `testing` tidak menjalankan blok ini,
sehingga perilaku lama (skema mengikuti request, atau `APP_URL` untuk console)
tetap sama.

Karena itu **`TRUSTED_PROXIES` harus kosong** di Vercel. P6-07 mengukur bahwa
nilai kosong saja, tanpa pemaksaan skema, membuat `route()`/Livewire menghasilkan
`http://` dan diblokir CSP. Workaround P6-07 adalah `0.0.0.0/0,::/0`; itu
**tidak boleh** dipakai karena mempercayai semua peer membuat klien dapat
memalsukan `X-Forwarded-For` dan melewati rate limit berbasis IP. P6-07b
menggantinya dengan pemaksaan skema, bukan dengan mempercayai proxy.

P6-08 menghapus `TRUSTED_PROXIES` dari project Vercel (bukan diisi kosong:
key-nya tidak ada), mendeploy ulang, lalu memverifikasi di Chromium headless:
`/kasir/login` memuat 11 aset, semuanya `https://` dan HTTP 200; tidak ada
pelanggaran CSP, tidak ada peringatan mixed content, dan Livewire memanggil
`https://.../livewire-.../update`. Login owner ke `/admin` dan login kasir juga
berhasil. Jadi URL https **tidak** lagi bergantung pada proxy.

Konsekuensi untuk URL bertanda tangan: karena container melihat request sebagai
`http` (TLS berakhir di edge Vercel), signature absolut yang dibuat dari URL
`https` akan ditolak middleware `signed` sebelum controller berjalan. Route
unduhan ekspor karena itu memakai **`signed:relative`**, dan
`ReportExportService` membuat URL relatif (`absolute: false`); yang
ditandatangani adalah path, query, dan expiry, bukan skema/host. P6-10
memverifikasi unduhan XLSX HTTP 200 di deployment ini. Jangan mengganti kembali
ke signature absolut tanpa memasang trusted proxy/CIDR ingress yang terukur.

Trade-off yang eksplisit: dengan `TRUSTED_PROXIES` kosong, `$request->ip()`
adalah peer langsung (ingress Vercel), bukan IP klien asli dari
`X-Forwarded-For`. Request tanpa login yang di-throttle per IP (mis. login
5/menit) memakai bucket IP ingress bersama, sehingga limit dapat berlaku lebih
ketat/global dan satu klien abusive dapat menghabiskan jatah klien lain. Ini
diterima karena kebenaran URL tidak lagi bergantung pada header proxy. Bila
per-client IP benar-benar dibutuhkan, ukurlah CIDR ingress container lalu pin
satu `/32` atau range kecil; **jangan** membuka wildcard untuk mendapatkannya.

Yang perlu diketahui tentang Vercel:

- Vercel **tidak mempublikasikan CIDR ingress/proxy container** dan tidak
  menyediakan fixed inbound IP. Static IP Vercel hanya untuk egress.
- Container hanya dapat dicapai lewat ingress privat Vercel; tidak ada port
  publik langsung ke container.
- Vercel menimpa `X-Forwarded-For`/`X-Forwarded-Proto` di edge, tetapi itu
  tidak membuat wildcard aman: wildcard mempercayai semua peer yang dapat
  menjangkau container.
- `APP_URL` harus persis URL produksi (https, tanpa trailing slash).
- `bootstrap/app.php` hanya membaca daftar eksplisit dari `TRUSTED_PROXIES`;
  nilai kosong berarti tidak ada proxy yang dipercaya.

Status gate: URL https tanpa proxy (**LULUS P6-08**, `TRUSTED_PROXIES` tidak
diset); per-client IP untuk rate limit **BELUM** tersedia tanpa CIDR ingress
terukur.

## 5. Environment container

`.env.vercel.example` adalah template profil `vercel` (kontrak P6-09). Untuk
container ini, nilai yang wajib ada:

| Variable | Nilai | Rahasia |
|---|---|---|
| `APP_ENV` | `production` | tidak |
| `APP_KEY` | hasil `php artisan key:generate --show`, stabil antar-deploy | ya |
| `APP_URL` | `https://<project>.vercel.app` atau domain produksi | tidak |
| `ASSET_URL` | sama dengan `APP_URL` (aset Vite https) | tidak |
| `APP_PROFILE` | `vercel` | tidak |
| `DB_CONNECTION` | `libsql` | tidak |
| `TURSO_DATABASE_URL` | `libsql://...` | ya |
| `TURSO_AUTH_TOKEN` | token Turso | ya |
| `SESSION_DRIVER` | `cookie` | tidak |
| `CACHE_STORE` | `array` | tidak |
| `QUEUE_CONNECTION` | `database` | tidak |
| `TRUSTED_PROXIES` | tidak diset/kosong (URL https dipaksa profil; jangan wildcard) | tidak |
| `LOG_CHANNEL` | `stderr` (log container ke Vercel) | tidak |
| `DATAMINING_URL` | **jangan diset manual**; binding service `mining` menginjeksinya ke service `web` | tidak |
| `DATAMINING_API_KEY` | shared secret `X-API-Key` untuk `POST /mining/run`; wajib ada di project env | ya |

`MINEPOS_BACKUP_KEY` tidak diperlukan oleh container web Vercel: kunci itu
dipakai oleh ekspor backup offline di profil Android, bukan oleh request web.
R2/S3 dan variabel data mining tetap ada di template untuk target profil penuh,
tetapi belum diuji dan belum menjadi syarat boot container ini.

## 6. Urutan deploy (setelah kredensial tersedia)

1. Buat/link project Vercel dan pasang environment dari
   `.env.vercel.example` sebagai secret project (jangan commit nilainya).
2. Jalankan migrasi Turso sekali dari CI/workstation (§2).
3. `npx vercel deploy --prod` dari worktree. `.vercelignore` sekarang menjaga
   unggahan tetap ~11,9 MB.
4. Pastikan `TRUSTED_PROXIES` kosong. URL https sudah dipaksa profil `vercel`;
   jangan mengisi wildcard untuk mengejar skema URL.
5. Verifikasi `/kasir/login` merender (bukan hanya 200), login admin/kasir,
   satu order, satu mutasi, dan cek `X-Vercel-Id` menunjukkan `sin1`.
6. Catat hasil di `.omo/evidence/`; jangan menulis PASS tanpa artefak.

Rollback: promote deployment sebelumnya di Vercel, lalu restore branch/PITR
Turso bila perlu. Migrasi harus expand-only; jangan `migrate:rollback` di
produksi.

## 7. Gate dan batasan

| Gate | Status | Catatan |
|---|---|---|
| Container + login render | **LULUS (P6-08)** | 200, UI asli, 11 aset https, tanpa pelanggaran CSP/mixed content; owner login ke `/admin` dan kasir login berhasil |
| Turso/libSQL live | **LULUS (smoke, P6-08)** | order `ORD-091226-0002` dibuat lewat UI; data bertahan cold start |
| `order_items.public_id` dari order UI | **LULUS (P6-08)** | item `01M9DAK7GNTCWQ1TCE62RX1QWE`, 0 NULL (fix `a31c002`) |
| Autoload `--classmap-authoritative` | **LULUS (P6-08)** | build READY dan runtime 200 setelah flag diaktifkan kembali |
| Migrasi Turso sekali per rilis | **LULUS** | 29 migrasi, 34 s, `migrations` = 29 |
| Seed produksi minimal | **LULUS** | `ProductionSeeder` + `SettingSeeder`; demo seeder tidak jalan |
| Region `sin1` | **LULUS** | `X-Vercel-Id: sin1::sin1::...` |
| URL https tanpa trusted proxy | **LULUS (P6-08)** | `TRUSTED_PROXIES` dihapus dari project; aset/Livewire https, tanpa CSP |
| IP klien untuk rate limit per klien | **BELUM** | Tanpa CIDR ingress, `$request->ip()` adalah peer langsung |
| Ekspor streaming (Vercel) | **LULUS (P6-10)** | sales XLSX HTTP 200 `attachment`, 7.952 B, 2,64 s; audit `completed` `rows=4` `path=null`; tanpa worker/S3 |
| Layanan mining (container) | **LULUS (P6-12)** | `/mining/health` 200; association 1,16–1,74 s; Prophet 3,89 s; image 155.586.941 B; region `sin1` |
| Batas body + rate limit mining | **LULUS (test)** | body >20 MiB → 413; burst >10/menit/klien → 429 + `Retry-After`; per instance, bukan global (butuh Vercel edge/WAF) |
| Web → mining via `DATAMINING_URL` | **LULUS (E2E, P6-15)** | Filament → `DataMiningRunner` → `POST {DATAMINING_URL}/run`; association `completed` 6 s dingin / 0–1 s hangat, Prophet `completed` 2 s; payload v2 data-only; `jobs`/`failed_jobs` 0; tanpa 500 |
| Worker/scheduler | **BELUM** | `vercel.json` hanya service `web` dan `mining`; ekspor dan mining web sama-sama tidak bergantung pada worker (keduanya sinkron) |
| Storage S3/R2 | **BELUM** | Filesystem container ephemeral; upload hilang saat restart |
| Single-writer vs multi-instance | **BELUM** | Belum diuji dengan beban tulis nyata |
| Upload < 100 MB | **LULUS** | Deploy P6-08 berhasil; `.vercelignore` ~11,9 MB |
| Komersial (Hobby) | **BELUM** | Plan Hobby Vercel non-komersial |

### 7.1 Batasan yang diketahui (P6-08, diperbarui P6-15)

- **Tidak ada queue worker daemon.** `QUEUE_CONNECTION=database` tetapi tidak
  ada worker; job menumpuk di tabel `jobs` dan tidak pernah diproses.
  Notifikasi dan job yang mengandalkan queue tidak akan jalan; mining web
  **tidak** memakai queue sejak P6-13 (lihat butir berikut). Ekspor
  laporan **tidak memakai queue**: route unduhan menghasilkan XLSX secara
  sinkron dengan query berchunk (`config/exports.php`, batas **100.000 baris**
  per ekspor dan **3 ekspor/menit/pengguna**), mengalirkannya langsung ke
  respons, dan hanya menyimpan baris audit `report_exports` tanpa berkas
  (`disk=sync`, `path=null`). Capability `exports` profil `vercel` sekarang
  `true`; `android` tetap `false` dan route unduhannya tetap dipotong (P6-10).
- **Scheduler tidak berjalan.** Tidak ada cron di `vercel.json` dan tidak ada
  `schedule:run`. Vercel Cron pada plan Hobby hanya boleh sekali per hari, jadi
  jadwal menit/jam Laravel tidak bisa diandalkan.
- **Layanan mining live dan web memanggilnya secara sinkron.** Container
  `mining` (`Dockerfile.mining`, Python 3.15) hidup di `sin1` dan
  health/pipeline-nya terverifikasi. Sejak P6-13 capability
  `vercel.datamining_run` bernilai `true`; Filament memanggil
  `POST {DATAMINING_URL}/run` langsung dari request pengguna dengan timeout
  connect 5 s / total 60 s. Tidak ada worker queue yang dibutuhkan; P6-15
  membuktikan association dan Prophet selesai di request yang sama tanpa job.
  Caveat: run yang lebih lama dari 60 s akan `failed`, bukan masuk queue, dan
  prefix `/mining` dapat dijangkau publik dengan proteksi `X-API-Key` saja.
- **`TRANSACTION_TIMEOUT` pada transaksi panjang.** Turso/sqld memaksa rollback
  transaksi tulis yang berjalan lebih dari ~5 detik saat ada writer lain
  menunggu (`TRANSACTION_TIMEOUT`, HTTP 500). Aplikasi tidak punya retry
  otomatis; jangan panggil HTTP/printing/mining/LLM di dalam transaksi dan
  pendekkan transaksi tulis.
- **Latensi WAN p99.** Compute di `sin1` tetapi database Turso di region lain;
  setiap request menyeberang WAN. TTFB hangat `/kasir/login` ~1,0 s pada P6-08
  (2,2 s pada P6-07) dan migrasi 29 tabel butuh 34 s. p99 di bawah beban belum
  diukur dan akan lebih buruk.
- **Hobby non-komersial.** Proyek ini memakai plan Vercel Hobby yang menurut
  ketentuan Vercel hanya untuk penggunaan non-komersial; deployment komersial
  memerlukan plan berbayar.
- **IP klien tidak direkonstruksi.** `TRUSTED_PROXIES` kosong: `$request->ip()`
  adalah peer langsung (ingress Vercel), sehingga audit IP tidak menunjukkan
  klien sebenarnya dan throttle berbasis IP memakai bucket bersama. URL https
  tidak bergantung pada nilai ini karena dipaksa profil. Jangan membuka
  wildcard proxy demi IP klien; itu membuat `X-Forwarded-For` dapat dipalsukan.
  Rate limit aplikasi **tidak** memakai IP untuk aksi beridentitas; lihat
  §7.1.1.
- **Filesystem ephemeral.** `FILESYSTEM_DISK=local`; gambar/foto yang diunggah
  ke container hilang saat scale-to-zero atau redeploy. Belum ada S3/R2.
- **Satu region database, tanpa failover.** Turso dipakai sebagai satu database
  primer; PITR/restore belum diuji pada deployment ini.
- **FFI/teardown.** Satu run `public_ids:verify` mencetak hasil OK lalu
  `Segmentation fault` saat shutdown FFI (run ulang exit 0). `turso/libsql`
  juga mengeluarkan deprecation PHP 8.5. Ini risiko driver yang belum selesai.

### 7.1.1 Rate limit berbasis identitas (H7)

Selama `TRUSTED_PROXIES` kosong, `$request->ip()` di Vercel adalah alamat
ingress proxy. Karena itu route tidak lagi memakai `throttle:5,1` /
`throttle:60,1`; named limiter di `AppServiceProvider` memakai identitas yang
memiliki aksi:

| Route | Limiter | Key | Batas |
|---|---|---|---|
| `POST /kasir/login` | `login` | email ternormalisasi (SHA-256) + guard `web` | 5/menit |
| `POST /kasir/pemulihan` | `login` | email ternormalisasi + guard `web` | 5/menit |
| `POST /kasir/lupa-sandi`, `POST /kasir/reset-sandi` | `password-recovery` | email ternormalisasi | 5/menit |
| `POST /ubah-sandi` | `password-change` | user id guard `web`/`admin` | 10/menit |
| `POST /api/pesanan`, `POST /api/pesanan/{order}/pay/*`, `POST /api/pesanan/{order}/qris-proof` | `customer-api` | id meja dari sesi, fallback id sesi browser | 60/menit |
| Login dan reset kata sandi Filament `/admin` | override key Livewire | email ternormalisasi + guard `admin` | 5/menit login, 2/menit reset |

Email dinormalisasi (trim + lowercase) lalu di-hash, sehingga variasi huruf
besar/kecil berbagi satu bucket tanpa menyimpan email mentah sebagai key. Bila
identitas yang diharapkan tidak ada (mis. payload tanpa email atau sesi tanpa
meja), limiter memakai key konstanta `...|missing`; limiter tidak pernah
nonaktif, tetapi request cacat tersebut berbagi satu bucket. Request tanpa
identitas sama sekali tetap harus berakhir sebagai error validasi, bukan
sebagai jalur normal.

Rate limit dan audit IP berbasis IP hanya dapat dipulihkan dengan mematok CIDR
ingress Vercel di `TRUSTED_PROXIES` (atau menaruh WAF di depan). Sampai itu
dilakukan, key identitas adalah mekanisme yang didukung; kolom `ip` pada
`audit_events` tetap berisi alamat ingress, bukan IP klien.

### 7.2 Yang sudah diperbaiki (P6-08)

- **`order_items.public_id` NULL dari bulk insert.** `a31c002` menambahkan
  pembuatan `public_id` pada bulk insert order dan receivable. P6-08 membuat
  order baru lewat UI kasir lalu membaca Turso: order `ORD-091226-0002`
  memiliki satu item dengan `public_id` `01M9DAK7GNTCWQ1TCE62RX1QWE` dan
  `count(public_id IS NULL) = 0`. Backfill pasca-order tidak diperlukan lagi.
- **Autoload case-sensitive.** `a31c002` mengganti nama file/kelas paket menjadi
  `LibSQLQueryGrammar`/`LibSQLSchemaState`, sama dengan nama yang diminta
  `LibsqlConnection`. `Dockerfile.vercel` kembali memakai
  `composer dump-autoload --no-dev --classmap-authoritative`; build P6-08 READY
  dan runtime 200, jadi classmap authoritative tidak lagi memecahkan container.
- **Wildcard `TRUSTED_PROXIES`.** Nilai `0.0.0.0/0,::/0` dihapus dari project
  Vercel pada P6-08. URL https tetap benar karena profil `vercel` memaksa skema;
  Playwright membuktikan semua aset dan endpoint Livewire https tanpa CSP.

## 8. Verifikasi P6-08 (deploy tanpa wildcard proxy)

Deployment `dpl_doti2D9mML9uiKHFK1mzhPzDnKUX`, build 116,8 s, region `sin1`
(`X-Vercel-Id: sin1::sin1::...` pada setiap request yang diukur).

### 8.1 `/kasir/login` di Chromium headless

- HTTP **200**, title `MinePOS`, UI asli (input email/password, tombol `Masuk`).
- **11 aset** (`/build/assets/*`, font, CSS) semuanya `https://` dan HTTP 200.
- **0** request `http://`, **0** URL aset `http://`, **0** pelanggaran CSP
  (listener `securitypolicyviolation` dan console), **0** peringatan mixed
  content, **0** console error. Hanya ada satu warning preload font yang tidak
  dipakai dalam beberapa detik; itu bukan CSP/mixed content.
- Artefak: `render-check-login.json`, `kasir-login.png`.

### 8.2 Login owner dan Livewire

- `GET /admin/login` 200; submit `admin@minepos.com` (password dibaca dari file
  sementara P6-07, tidak dicetak) -> `/admin`, title
  `Dashboard - MinePOS - Admin`, dashboard termuat.
- Livewire mengirim `POST https://capstone2-p604-smoke.vercel.app/livewire-e7d0eef9/update`;
  tidak ada CSP violation, mixed content, console error, page error, atau failed
  request. Ada dua warning `Livewire: The published Livewire assets are out of
  date`; aset tetap termuat dan login berhasil (bukan CSP).
- Login kasir `kasir.p607@minepos.com` -> `/kasir/pesanan-baru` juga berhasil
  tanpa error CSP.
- Artefak: `admin-login.json`, `cashier-login.json`, screenshot terkait.

### 8.3 Mutasi order dan `order_items.public_id`

- Order dibuat lewat UI kasir (menu -> BAYAR -> Cash -> nama pelanggan ->
  Konfirmasi Pembayaran). `POST /kasir/pesanan-baru` -> **302**,
  `X-Vercel-Id: sin1::sin1::...`; toast `Pesanan berhasil dibuat dan siap
  diproses`.
- Record: `order_code` **`ORD-091226-0002`**, `public_id`
  **`01M9DAK7FJEWX8AYST5R24EH06`**, total Rp15.000, status `pending`.
- Query Turso lewat driver `libsql` (bukan mock/sqlite lokal):
  `order_items.public_id` = **`01M9DAK7GNTCWQ1TCE62RX1QWE`** dan
  `count(public_id IS NULL) = 0` untuk order tersebut. Backfill tidak dipakai.
- Artefak: `order-created.json`, `order-record.json`, screenshot.

### 8.4 Cold start dan persistensi

| Event | Timestamp / nilai |
|---|---|
| Request terakhir sebelum idle (order POST) | `2026-12-09T11:56:35Z` |
| `FrankenPHP stopped` (scale-to-zero) | `12:01:21Z` - `12:01:41Z` |
| Request pertama setelah idle (`GET /kasir/login`) | `12:02:33.425Z` |
| `FrankenPHP started` (instance baru) | `12:02:38.605Z` |
| Hasil request dingin | HTTP **200**, 31.072 B, **TTFB 5,3766 s**, total **5,3845 s**, `X-Vercel-Id: sin1::sin1::8qmbm-...` |
| Order baru setelah cold start | `/kasir/pesanan/01M9DAK7FJEWX8AYST5R24EH06` -> **200**, berisi `ORD-091226-0002` dan `P6-08 Cold Start Recheck` |
| Query Turso setelah cold start | order ditemukan, item `public_id` tetap terisi, `orders_total = 2` |

**Verdict persistensi: PASS.** Order P6-08 dibuat sebelum instance berhenti dan
tetap terbaca dari instance baru setelah cold start. Artefak:
`cold-start-timing.txt`, `cold-verify.json`, `runtime-boot-events.txt`,
`order-record-after-cold.json`.

Dokumen ini **tidak** mengklaim production readiness. Yang terbukti: container
FrankenPHP + Turso, login owner/kasir, satu order lewat UI dengan `public_id`
item terisi, persistensi setelah cold start, dan ekspor XLSX streaming di
Vercel pada proyek smoke.

## 9. Verifikasi P6-10 (ekspor streaming di Vercel)

Deployment `dpl_5vHebiGVQCjZhTiqpcZS6dEFxxjR` (READY, production), build
**92,5 s** (inspect `timeToReady`), region `sin1`
(`X-Vercel-Id: sin1::sin1::...`).

### 9.1 Capability dan route

- `config/profiles.php`: `vps.exports = true`, **`vercel.exports = true`**,
  `android.exports = false`; 13 key tetap eksplisit untuk ketiga profil.
- `profile:check --profile=vercel` konsisten setelah matriks harapan command
  disinkronkan (218 test, 5.856 assertion hijau).
- `APP_PROFILE=vercel php artisan route:list --json`: **102 route**, termasuk
  `filament.admin.exports.download` (`/admin/exports/{reportExport}/download`,
  middleware `signed:relative` + `profile.capability:exports`).
- `APP_PROFILE=android php artisan route:list --json`: **59 route**, **0**
  route/URI ekspor. Cut Android tidak berubah.

### 9.2 Unduhan nyata di browser

Chromium headless login sebagai owner, membuka `/admin/ekspor-laporan`, lalu
menekan `Download Excel` pada laporan penjualan dengan rentang default
`2026-12-01` s/d `2026-12-09`:

| Bukti | Nilai |
|---|---|
| HTTP | **200** |
| `Content-Disposition` | `attachment; filename=penjualan_2026-12-01_2026-12-09.xlsx` |
| `Content-Type` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` |
| `Cache-Control` | `must-revalidate, no-cache, no-store, private` |
| `X-Accel-Buffering` | `no` |
| Ukuran berkas | **7.952 B** |
| Signature XLSX | byte awal `50 4b 03 04` (`PK`) |
| Waktu klik -> event download | **2.629 ms** |
| Waktu klik -> berkas selesai | **2.639 ms** |
| Error console/page | 0 |

Batas platform 300 s tidak pernah mendekat: ekspor selesai ~2,6 s (≈0,9% dari
timeout). Pada uji lokal 50.000 baris, ekspor sinkron 9,4 s dan peak delta
memori mendekati 0 MB di run final (run lain 16,0 s / 2,0 MB); tetap jauh dari
300 s.

### 9.3 Audit Turso dan ketiadaan berkas

Baris `report_exports` untuk unduhan di atas (dibaca lewat driver `libsql`):

- `public_id`: `01M9DFWBVPT03WNQH13V5V42M1`
- `status`: **completed**
- `rows`: **4**
- `disk`: `sync`
- `path`: **null**
- `finished_at`: `2026-12-09T13:28:57Z`

Tidak ada berkas ekspor di container: respons dialirkan (`X-Accel-Buffering:
no`, tanpa `Content-Length`), audit menyimpan `path=null`/`disk=sync`, dan test
`test_export_does_not_create_any_file_under_storage_app` membandingkan snapshot
`storage/app` sebelum/sesudah unduhan (harus identik).

### 9.4 Perbaikan signature `https` -> `http`

Percobaan pertama pada deployment `dpl_FJ5NVivzs3EtVBrUYRQryDUXjXyU` menghasilkan
**403** sebelum controller: URL dibuat `https` oleh profil, tetapi container
tanpa trusted proxy melihat request sebagai `http`, sehingga signature absolut
(skema+host) tidak cocok. Perbaikannya: route memakai `signed:relative` dan
`ReportExportService` membuat URL relatif (`absolute: false`). Signature tetap
menutup path, query, dan expiry; controller tetap memeriksa kepemilikan baris.
Setelah redeploy, unduhan 200 seperti tabel di atas.

Artefak: `export-sales.json`, `export-sales.xlsx`, `report-exports.json`,
`routes-vercel.json`, `routes-android.json`, `deploy-2.log`, `inspect-2.json`.

## 10. Layanan mining Python (P6-12, E2E P6-15)

Status: **LIVE sebagai container service `mining` dan jalur web → mining sudah
terbukti E2E di Vercel (P6-15).** Image mining pertama kali dibangun di
`dpl_8v5bhpoMACrQxcjMqKPUtZazsZjG` (health masih 404 karena transform path),
jalur `/mining` bekerja di `dpl_8mjj4ZdTgLdsoqorivNX2SvDbZWN`, environment
lengkap P6-12 di `dpl_C8FTqHyU5cUVcUuLD8qfAcMMWkJF`, dan deployment E2E P6-15
adalah `dpl_BF9Jdt3b6LLDDYSNSybXPtLF77o1` (READY, production, `sin1`). Tidak
ada worker/scheduler; `vercel.datamining_run` bernilai `true` dan request
Filament menunggu hasil HTTP langsung (association 6 s dingin / 0–1 s hangat,
Prophet 2 s), sehingga tidak ada job yang menunggu worker.

### 10.1 Image

`Dockerfile.mining` adalah image runtime-only:

- base `python:3.15.1-slim` (pyproject menuntut Python >= 3.15; lock memakai
  wheel cp315);
- `pip install --no-deps -r datamining/requirements.txt` — **wajib** memakai
  `--no-deps`: `prophet==1.5.0` dan `mlxtend==0.25.0` masih mendeklarasikan
  `matplotlib` di metadata wheel, sedangkan matplotlib sengaja dihapus dari
  lock. Tanpa `--no-deps`, pip gagal di mode hash-checking karena
  `matplotlib>=3.10.8` tidak dipin. Seluruh dependency transitif runtime sudah
  ada di requirements.txt;
- semua distribusi punya wheel cp315 manylinux; tidak ada compiler, build
  toolchain, atau unduhan CmdStan. CmdStan 2.37.0 dan model Prophet sudah
  pre-baked di dalam wheel prophet;
- hanya `datamining/requirements.txt` dan `datamining/src` yang masuk image;
- user non-root `appuser` (UID 10001), `HOME=/tmp`, tanpa secret di image;
- `uvicorn minepos_mining.api:app --host 0.0.0.0 --port ${PORT:-80}`, satu
  proses (tanpa worker) agar RSS tetap rendah.

Ukuran output container mining menurut `vercel inspect`: **155.586.941 byte**
(±148 MiB). Runtime memory 2048 MB, timeout 300 s, region `sin1`.

### 10.2 Routing dan binding

`vercel.json` sekarang mendefinisikan dua service:

- `web` — `Dockerfile.vercel`, tetap menerima seluruh situs lewat rewrite
  catch-all `/(.*)`;
- `mining` — `Dockerfile.mining`, menerima prefix `/mining/*`; service-scoped
  rewrite `{"source":"/mining/:path(.*)?","destination":"/:path"}` membuang
  prefix sehingga FastAPI melihat `/health` dan `/run` seperti biasa.

`web` mendeklarasikan binding:

```json
{
  "type": "service",
  "service": "mining",
  "format": "url",
  "env": "DATAMINING_URL"
}
```

Binding ini tercatat di metadata deployment Vercel
(`services[web].bindings`). `DataMiningRunner` mengirim `POST
{DATAMINING_URL}/run` dari request Filament dan tidak lagi men-dispatch job ke
queue. P6-15 membuktikan binding tersebut bekerja saat runtime: halaman
`/admin/asosiatif-menu` dan `/admin/prediksi-menu` menyelesaikan run tanpa
worker, dan tidak ada baris baru di `jobs`/`failed_jobs`. Jangan mengisi
`DATAMINING_URL` manual; binding yang menginjeksinya.

Endpoint mining:

| Endpoint | Auth | Hasil |
|---|---|---|
| `GET /mining/health` | publik | 200 `{"status":"ok","service":"MinePOS Data Mining API"}` |
| `POST /mining/run` | `X-API-Key` atau `Authorization: Bearer`, dari `DATAMINING_API_KEY` | payload v2 data-only |

`POST /run` fail-closed tanpa `DATAMINING_API_KEY`; secret itu sekarang ada di
project env Vercel dan dipakai bersama oleh `web` (Laravel) dan `mining`.
**Caveat keamanan:** prefix `/mining` sepenuhnya dapat dijangkau publik
(`https://…/mining/...`), bukan hanya dari dalam binding service. `/health`
memang publik; `/run` terlindungi shared secret `X-API-Key`, batas body 20 MiB,
dan rate limit 10 permintaan/menit per klien **per container instance** (lihat
§10.5), tanpa IP allowlist atau mTLS. Batas per instance bukan pengganti WAF
global. Jangan melemahkan secret dan rotasi bila bocor.

### 10.3 Verifikasi P6-12

| Uji | Hasil |
|---|---|
| `GET /mining/health` dingin | 200, **5,59 s** (container boot) |
| `GET /mining/health` hangat | 200, **0,80 s** |
| `POST /mining/run` association (6 baris, 3 order) | 200, **1,16 s**; 1,74 s pada deployment final |
| `POST /mining/run` prediction Prophet (20 baris, 10 hari, horizon 7) | 200, **3,89 s**; model `Prophet` |
| Payload | schema v2; `summary`/`tables`/`charts`; **tanpa** base64, data URI, PNG/JPG, atau matplotlib |
| `/kasir/login` | 200, 0,92–1,30 s |
| Region | `X-Vercel-Id: sin1::sin1::...` |

Build time (`vercel inspect`):

| Deploy | Web | Mining | Total `timeToReady` |
|---|---:|---:|---:|
| Pertama, cold build (`dpl_8v5bhpoMACrQxcjMqKPUtZazsZjG`) | ±48 s | **47,3 s** (pip install 32,4 s) | **130,97 s** |
| Final P6-12, warm cache (`dpl_C8FTqHyU5cUVcUuLD8qfAcMMWkJF`) | 27,8 s | **2,5 s** (layer cache) | **57,25 s** |
| P6-15 E2E (`dpl_BF9Jdt3b6LLDDYSNSybXPtLF77o1`) | **39,3 s** | **2,4 s** | **90,78 s** (build 1m31s + post-build 28s) |

Catatan kegagalan yang ditemui: percobaan pertama memakai service-level
`routes` + `request.path` transform; transform tidak diterapkan pada container
sehingga `/mining/health` sampai ke Uvicorn sebagai `/mining/health` dan
FastAPI membalas 404. Perbaikannya adalah service-scoped `rewrites` di atas,
yang terbukti bekerja pada deploy berikutnya.

### 10.4 Alur sinkron P6-13 dan bukti E2E Vercel (P6-15)

`DataMiningRunner` membuat baris `datamining_runs` berstatus `running`,
membaca dataset bounded dari database Laravel, lalu langsung mengirim
`POST {DATAMINING_URL}/run` dengan header `X-API-Key`. Respons `status=ok`
diparse sebagai payload v2 dan disimpan bersama status `completed`; kegagalan
HTTP/koneksi/timeout disimpan sebagai status `failed` dengan pesan yang bisa
ditampilkan ke pengguna. Durasi dirender dari selisih
`created_at`/`updated_at`, sesuai skema `datamining_runs` yang ada (tidak ada
kolom durasi terpisah). Jalur ini sudah berjalan di deployment P6-15, bukan
hanya di test.

Kebijakan waktu dan retry:

| Parameter | Nilai | Alasan |
|---|---:|---|
| Connect timeout | 5 s | Binding `web` → `mining` berada di `sin1`; health hangat 0,80 s, cold start 5,59 s. Lima detik cukup untuk DNS/TLS tanpa menggantung saat host mati. |
| Total timeout | 60 s | Pipeline terukur 1,74 s (association) dan 3,89 s (Prophet), jadi 60 s ≈ 15x pipeline tercepat dan tetap memberi ruang cold start/dataset lebih besar. |
| Retry | maksimal 1 | Hanya untuk `ConnectionException` non-timeout (mis. connection refused/DNS). Timeout dan respons 4xx/5xx tidak di-retry agar request tidak menunggu 2 × 60 s. |

Bukti E2E Vercel P6-15 (deployment `dpl_BF9Jdt3b6LLDDYSNSybXPtLF77o1`, smoke
admin sementara, tiga order uji selesai pada 7–9 Des 2026; email smoke admin
dicatat, password tidak):

| Uji | Hasil |
|---|---|
| Login smoke admin -> `/admin` | HTTP 200, dashboard `Dashboard - MinePOS - Admin` |
| Asosiasi lewat UI `/admin/asosiatif-menu` | `wire:loading` "Data mining sedang berjalan…" terlihat; run row `completed`; **6 s** pada panggilan dingin (run #1), **0–1 s** saat hangat (run #2–#3) |
| Payload asosiasi | schema v2; `summary`/`tables`/`charts`; 1.602 B; `freq_1_itemsets` 1 baris; 2 chart; **tanpa** `base64`/`data:image`/SVG/PNG |
| Prophet lewat UI `/admin/prediksi-menu` | horizon 2 hari; run row `completed`; **2 s** (`POST .../update` 2.032 ms); payload v2 2.104 B, 3 chart |
| Queue | `jobs` = 0, `failed_jobs` = 0, `job_batches` = 0 setelah semua run; tidak ada job yang di-dispatch |
| Halaman setelah run | `/admin/asosiatif-menu` dan `/admin/prediksi-menu` tetap 200; tidak ada 500, page error, atau request HTTP >= 400 |

**Caveat operasional P6-15:**

- **Tidak ada queue worker.** Semua run berjalan di request pengguna. Bila
  pipeline melebihi **60 s** total timeout, `MiningClient` menandai run
  `failed` dan pengguna menerima notifikasi gagal; run tidak dipindahkan ke
  queue dan tidak dicoba ulang otomatis. `DataMiningRunner` menaikkan
  `max_execution_time` PHP ke 90 s selama run, tetapi Vercel container tetap
  dibatasi 300 s. Dataset yang jauh lebih besar dari smoke ini bisa melewati
  60 s dan gagal, bukan menunggu di belakang worker.
- **Mining dapat dijangkau publik.** `/mining/health` publik; `/mining/run`
  dijaga `X-API-Key` bersama (`DATAMINING_API_KEY`), batas body 20 MiB, dan
  rate limit 10 permintaan/menit per klien per instance (lihat §10.5), tanpa
  allowlist IP atau WAF. Batas itu nyata untuk satu klien pada satu instance,
  tetapi bukan batas global; boundary production tetap memerlukan Vercel
  edge/WAF.
- **Retry bukan untuk kegagalan pipeline.** Hanya kegagalan koneksi
  non-timeout yang di-retry sekali (jeda 250 ms). Timeout dan 4xx/5xx langsung
  menjadi run `failed`.

Kegagalan service tidak melempar exception ke halaman: aksi Filament
menampilkan notifikasi `Data mining gagal` berisi pesan dari
`datamining_runs.error`. Selama request berjalan, modal menampilkan
`wire:loading` "Data mining sedang berjalan…" dan tombol submit dinonaktifkan;
tidak ada delay buatan.

Artefak mentah P6-12: `.omo/evidence/P6-12/` (`summary.md`, `deploy-*.log`,
`inspect*.json`, `health.txt`, `pipeline-*.json`, `final-*.json`,
`build-logs*.txt`). Bukti P6-13: `.omo/evidence/P6-13/`. Bukti E2E P6-15:
`.omo/evidence/P6-15/` (`summary.md`, `deploy.log`, `inspect.json`,
`build-logs.txt`, `association.json`, `prophet.json`, `runs-*.json`,
`health.json`, screenshot loading/completed, dan bukti cleanup smoke admin).

### 10.5 Batas body dan rate limit `POST /run` (M12)

`POST /run` dijaga sebelum FastAPI membaca body. Guard dipasang sebagai
middleware ASGI, bukan dependency FastAPI, karena FastAPI 0.162 membaca body
lebih dulu sebelum dependency berjalan; dependency saja tidak mencegah body
besar di-buffer.

| Guard | Nilai | Respons | Catatan |
|---|---:|---|---|
| API key | wajib, `hmac.compare_digest` | 401/403; 503 bila secret server kosong | Dicek **pertama**; permintaan tanpa key tidak membaca body dan tidak memakai jatah rate limit |
| Ukuran body | **20 MiB** (`Content-Length`) | 413 bila melebihi; 411 bila `Content-Length` tidak ada atau body chunked | 16 MiB adalah cap dataset (`MAX_DATASET_BYTES`); 4 MiB sisanya untuk envelope dan escaping JSON. Laravel/Guzzle selalu mengirim `Content-Length` untuk endpoint JSON ini |
| Rate limit | **10 permintaan / 60 detik per klien** | 429 + `Retry-After` (detik) | Fixed-window in-process; key = hop pertama `X-Forwarded-For` (Vercel menimpanya di edge), fallback peer langsung |

Batas ini **per container instance, bukan global**. Vercel dapat menjalankan N
instance dan setiap instance punya penghitung sendiri; cold start atau restart
mengosongkan window. Batas efektif armada karenanya N x nilai di atas, dan
penyerang yang menyebar ke banyak instance masih dapat menembusnya. Nilai ini
tetap nyata untuk satu klien abusive pada satu instance, tetapi batas global
harus dipasang di Vercel edge/WAF (mis. firewall rule per IP untuk
`/mining/run`), bukan di aplikasi Python. Container tidak membuka port publik
langsung; seluruh trafik masuk lewat ingress Vercel.

Payload nyata jauh di bawah cap: dataset dibatasi 20.000 baris dan 16 MiB
setelah normalisasi, sedangkan smoke run hanya mengirim 6–20 baris dengan body
beberapa KB. Karena itu 20 MiB tidak memotong payload yang diterima pipeline,
tetapi menolak body tak terbatas sebelum di-buffer. Permintaan tanpa
`Content-Length`/chunked ditolak 411 agar tidak ada jalur body tanpa batas.

Tes (`datamining/test_api_security.py`) menambahkan enam kasus: body >20 MiB →
413, body besar tanpa key tetap 401 (auth lebih dulu), body chunked → 411,
burst di atas limit → 429 + `Retry-After`, bucket terpisah per klien
`X-Forwarded-For`, dan traffic tanpa key tidak memakai jatah. Modul tersebut
lulus **20 tes**; suite `datamining` penuh lulus **76 tes + 36 subtes**
(`pytest datamining -q`).
