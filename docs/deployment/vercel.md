# Deployment Vercel (`vercel`)

Status: **SMOKE DEPLOYED WITH TURSO/LIBSQL (2026-12-09) — belum
production-ready.** Container FrankenPHP berjalan sebagai Vercel Service,
migrasi dan seed produksi dijalankan sekali dari workstation, `/kasir/login`
merender UI asli, dan satu order dibuat lewat UI kasir. Data tersimpan di Turso
Cloud dan diverifikasi setelah cold start. P6-07b memaksa URL https untuk
profil `vercel` tanpa wildcard proxy. Worker, scheduler, dan layanan mining
belum ada; gate di §7 masih terbuka.

| Item | Nilai terukur |
|---|---|
| Deployment final | `dpl_VzA4nXTaqTNiSdnJh7guWsq2PVTu` (READY, production) |
| URL publik | https://capstone2-p604-smoke.vercel.app |
| Project Vercel | `capstone2-p604-smoke` (team `niohasts-projects`) |
| Runtime | Container, 2048 MB, timeout 300 s |
| Build final | 73,8 s (inspect duration; deploy CLI 60 s) |
| Percobaan deploy | 125 s (autoload gagal), 105 s (fix autoload), 60 s (final) |
| Region container | `sin1`, terbukti `X-Vercel-Id: sin1::sin1::...` |
| `/kasir/login` | 200, HTML 31.071 B, TTFB hangat ~2,2 s |
| Cold start (scale-to-zero) | TTFB **5,10 s** / total 5,11 s; instance lama stop 11:05:47Z, boot baru 11:06:22Z |
| Login kasir | berhasil dengan user cashier (sesi cookie) |
| Mutasi uji | order `ORD-091226-0001` / `01M9D7D4JGH3BQBP0GVYZWDMN7` |
| Data | Turso/libSQL remote; bertahan setelah cold start |
| Upload repo | ~11,9 MB setelah `.vercelignore` (batas 100 MB) |

Bukti mentah ada di `.omo/evidence/P6-07/`. Pengukuran P6-04/P6-05 tetap
disimpan di `.omo/evidence/P6-04/` dan `.omo/evidence/P6-05/`.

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

Status gate: URL https tidak lagi bergantung pada proxy (**LULUS P6-07b**);
per-client IP untuk rate limit **BELUM** tersedia tanpa CIDR ingress terukur.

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
| `TRUSTED_PROXIES` | kosong (URL https dipaksa profil; jangan wildcard) | tidak |
| `LOG_CHANNEL` | `stderr` (log container ke Vercel) | tidak |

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
| Container + login render | **LULUS (P6-07)** | 200, UI asli, 11 aset https, tanpa error CSP; owner admin login ke `/admin` juga berhasil |
| Turso/libSQL live | **LULUS (smoke)** | order dibuat lewat UI; data bertahan cold start |
| Migrasi Turso sekali per rilis | **LULUS** | 29 migrasi, 34 s, `migrations` = 29 |
| Seed produksi minimal | **LULUS** | `ProductionSeeder` + `SettingSeeder`; demo seeder tidak jalan |
| Region `sin1` | **LULUS** | `X-Vercel-Id: sin1::sin1::...` |
| URL https tanpa trusted proxy | **LULUS (P6-07b)** | Profil `vercel` memaksa https; `TRUSTED_PROXIES` kosong |
| IP klien untuk rate limit per klien | **BELUM** | Tanpa CIDR ingress, `$request->ip()` adalah peer langsung |
| Worker/scheduler | **BELUM** | `vercel.json` hanya service `web` |
| Storage S3/R2 | **BELUM** | Filesystem container ephemeral; upload hilang saat restart |
| Single-writer vs multi-instance | **BELUM** | Belum diuji dengan beban tulis nyata |
| Upload < 100 MB | **LULUS** | Deploy berhasil; `.vercelignore` ~11,9 MB |
| Komersial (Hobby) | **BELUM** | Plan Hobby Vercel non-komersial |

### 7.1 Batasan yang diketahui (P6-07)

- **Tidak ada queue worker daemon.** `QUEUE_CONNECTION=database` tetapi tidak
  ada worker; job menumpuk di tabel `jobs` dan tidak pernah diproses. Export,
  notifikasi, dan job mining yang mengandalkan queue tidak akan jalan.
- **Scheduler tidak berjalan.** Tidak ada cron di `vercel.json` dan tidak ada
  `schedule:run`. Vercel Cron pada plan Hobby hanya boleh sekali per hari, jadi
  jadwal menit/jam Laravel tidak bisa diandalkan.
- **Layanan mining tidak dideploy.** Service Python di `datamining/` tidak ada
  di image container; fitur mining hanya tersedia sebagai UI/flag, bukan proses
  yang berjalan.
- **`TRANSACTION_TIMEOUT` pada transaksi panjang.** Turso/sqld memaksa rollback
  transaksi tulis yang berjalan lebih dari ~5 detik saat ada writer lain
  menunggu (`TRANSACTION_TIMEOUT`, HTTP 500). Aplikasi tidak punya retry
  otomatis; jangan panggil HTTP/printing/mining/LLM di dalam transaksi dan
  pendekkan transaksi tulis.
- **Latensi WAN p99.** Compute di `sin1` tetapi database Turso di region lain;
  setiap request menyeberang WAN. TTFB hangat `/kasir/login` ~2,2 s dan migrasi
  29 tabel butuh 34 s. p99 di bawah beban belum diukur dan akan lebih buruk.
- **Hobby non-komersial.** Proyek ini memakai plan Vercel Hobby yang menurut
  ketentuan Vercel hanya untuk penggunaan non-komersial; deployment komersial
  memerlukan plan berbayar.
- **IP klien tidak direkonstruksi.** `TRUSTED_PROXIES` kosong: `$request->ip()`
  adalah peer langsung (ingress Vercel), sehingga throttle per IP untuk request
  anonim memakai bucket bersama dan satu klien dapat menghabiskan jatah klien
  lain. URL https tidak bergantung pada nilai ini karena dipaksa profil.
  Membuka wildcard demi IP klien akan mengorbankan keamanan rate limit; jangan
  lakukan tanpa CIDR ingress terukur.
- **Filesystem ephemeral.** `FILESYSTEM_DISK=local`; gambar/foto yang diunggah
  ke container hilang saat scale-to-zero atau redeploy. Belum ada S3/R2.
- **Satu region database, tanpa failover.** Turso dipakai sebagai satu database
  primer; PITR/restore belum diuji pada deployment ini.
- **FFI/teardown.** Satu run `public_ids:verify` mencetak hasil OK lalu
  `Segmentation fault` saat shutdown FFI (run ulang exit 0). `turso/libsql`
  juga mengeluarkan deprecation PHP 8.5. Ini risiko driver yang belum selesai.
- **`order_items.public_id` NULL dari bulk insert.** Order kasir memakai
  `OrderItem::insert()` yang melewati event model, sehingga baris item baru
  mendapat `public_id` NULL. Terukur di P6-07: 1 baris NULL; diperbaiki dengan
  `php artisan public_ids:backfill` lalu `public_ids:verify` kembali 0 NULL.
  Aplikasi tidak diubah; ini bug app-code yang perlu diperbaiki di sumbernya.
- **Autoload case-sensitive.** `minepos/libsql-laravel` meminta
  `LibsqlQueryGrammar`/`LibsqlSchemaState` dengan kapitalisasi berbeda dari
  deklarasi kelas; `--classmap-authoritative` membuat container Linux 500.
  Deploy sekarang memakai autoloader optimized tanpa authoritative (lihat
  komentar di `Dockerfile.vercel`). Ini bug paket yang belum diperbaiki di
  sumbernya.

Dokumen ini **tidak** mengklaim production readiness. Yang terbukti: container
FrankenPHP + Turso, login kasir, satu order lewat UI, dan persistensi setelah
cold start pada proyek smoke.
