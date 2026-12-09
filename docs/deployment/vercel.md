# Deployment Vercel (`vercel`)

Status: **SMOKE DEPLOYED + TURSO WIRING PREPARED (2026-12-09) — belum
production-ready.** Container FrankenPHP sudah terbukti dibangun dan dijalankan
sebagai Vercel Service, dan `/kasir/login` merespons **200** serta merender UI
Inertia di Chromium headless. Deploy P6-04 itu memakai **SQLite di disk
ephemeral**, sehingga data hilang saat scale-to-zero. P6-05 menyiapkan jalur
Turso/libSQL dan batas unggah yang benar, tetapi **belum ada deploy yang memakai
Turso**, belum ada worker/scheduler, dan gate produksi di §7 masih terbuka.

| Item | Nilai terukur |
|---|---|
| Deployment smoke | `dpl_92SwHZywRUSexiUDYw2By7C6G3yy` (READY, production) |
| URL publik | https://capstone2-p604-smoke.vercel.app |
| Runtime | Container, 2048 MB, timeout 300 s |
| Build | 4 m 02 s (pertama sukses), 6 m 44 s (forced rebuild) |
| Ukuran image | 275.391.275 byte (~275,4 MB) |
| Region container | `iad1` (default, belum di-pin saat P6-04) |
| Titik masuk request | `sin1` (`X-Vercel-Id: sin1::iad1::...`) |
| `/kasir/login` | 200, HTML 31.072 B, median 0,776 s dari Indonesia (n=5) |
| Cold start idle | 3,518 s total (TTFB 3,406 s), termasuk boot + migrasi SQLite |
| Data | SQLite per instance, hilang saat scale-to-zero |
| Upload repo langsung | gagal: `nativephp/` ~1,4 GB melewati batas 100 MB Vercel |

Bukti mentah ada di `.omo/evidence/P6-04/`; pengukuran P6-05 ada di
`.omo/evidence/P6-05/`.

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
`iad1` karena tidak ada `regions`. Pengukuran dari Indonesia menunjukkan
request masuk lewat edge `sin1` tetapi dieksekusi di `iad1`, sehingga ada
lompatan WAN Indonesia -> Singapura -> US East. Setelah `sin1` dipakai untuk
compute, jalur itu hilang; efeknya **belum diverifikasi** karena P6-05 tidak
melakukan deploy.

Bila `regions` di `vercel.json` tidak dihormati untuk container service,
setel manual di dashboard: **Project Settings -> Functions -> Function
Regions -> Singapore (`sin1`)** lalu redeploy. Verifikasi dengan
`vercel inspect <deployment> --json` atau header `X-Vercel-Id`
(`sin1::sin1::...`).

## 4. Proxy dan URL HTTPS

P6-04 membuktikan halaman hanya merender saat Laravel memercayai
`X-Forwarded-Proto` dari Vercel: tanpa itu HTML tetap 200 tetapi aset
dihasilkan sebagai `http://` dan CSP memblokirnya. Smoke itu memakai
`TRUSTED_PROXIES=0.0.0.0/0,::/0`; nilai itu **hanya boleh untuk proyek smoke
yang dapat dibuang**, bukan produksi.

Yang perlu diketahui tentang Vercel:

- Vercel menimpa `X-Forwarded-For` dan `X-Forwarded-Proto` di edge, sehingga
  klien tidak bisa menyelipkan header palsu lewat ingress normal.
- Vercel **tidak mempublikasikan CIDR ingress/proxy container** dan tidak
  menyediakan fixed inbound IP. Static IP Vercel hanya untuk egress.
- Container hanya dapat dicapai lewat ingress privat Vercel; tidak ada port
  publik langsung ke container.

Karena itu `TRUSTED_PROXIES` harus diisi dengan **CIDR ingress yang terukur dan
sempit** (satu `/32` atau range kecil), bukan `0.0.0.0/0`, `::/0`, atau `*`.
Nilai ini harus diukur pada deploy pertama lalu dipin di project environment;
jangan menebak dari daftar IP CDN publik. `APP_URL` harus persis URL produksi
(termasuk skema `https://`, tanpa trailing slash). `bootstrap/app.php` hanya
membaca daftar eksplisit dari `TRUSTED_PROXIES`; nilai kosong berarti tidak ada
proxy yang dipercaya.

Sampai CIDR itu diisi, deploy akan berperilaku seperti P6-04 sebelum
perbaikan: halaman 200 tetapi blank karena aset `http://` diblokir CSP.

## 5. Environment container

`.env.vercel.example` adalah template profil `vercel` (kontrak P6-09). Untuk
container ini, nilai yang wajib ada:

| Variable | Nilai | Rahasia |
|---|---|---|
| `APP_ENV` | `production` | tidak |
| `APP_KEY` | hasil `php artisan key:generate --show`, stabil antar-deploy | ya |
| `APP_URL` | `https://<project>.vercel.app` atau domain produksi | tidak |
| `APP_PROFILE` | `vercel` | tidak |
| `DB_CONNECTION` | `libsql` | tidak |
| `TURSO_DATABASE_URL` | `libsql://...` | ya |
| `TURSO_AUTH_TOKEN` | token Turso | ya |
| `SESSION_DRIVER` | `cookie` | tidak |
| `CACHE_STORE` | `array` | tidak |
| `QUEUE_CONNECTION` | `database` | tidak |
| `TRUSTED_PROXIES` | CIDR ingress Vercel yang terukur | tidak |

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
4. Ukur dan pin `TRUSTED_PROXIES` dari ingress container, lalu redeploy bila
   nilainya berubah.
5. Verifikasi `/kasir/login` merender (bukan hanya 200), login admin/kasir,
   satu order, satu mutasi, dan cek `X-Vercel-Id` menunjukkan `sin1`.
6. Catat hasil di `.omo/evidence/`; jangan menulis PASS tanpa artefak.

Rollback: promote deployment sebelumnya di Vercel, lalu restore branch/PITR
Turso bila perlu. Migrasi harus expand-only; jangan `migrate:rollback` di
produksi.

## 7. Gate yang masih terbuka

| Gate | Status | Catatan |
|---|---|---|
| Container + login render | **LULUS (smoke P6-04)** | SQLite ephemeral, `iad1`, blanket proxy smoke |
| Turso/libSQL live | **BELUM** | Wiring repo siap; belum ada deploy/credential |
| Migrasi Turso sekali per rilis | **SIAP (belum dijalankan)** | Langkah rilis §2; entrypoint tidak migrasi `libsql` |
| Region `sin1` | **SIAP (belum diverifikasi)** | Top-level `regions`; fallback dashboard |
| `TRUSTED_PROXIES` sempit | **BELUM** | Harus diukur dan dipin; jangan wildcard |
| Worker/scheduler | **BELUM** | `vercel.json` hanya service `web` |
| Storage S3/R2 | **BELUM** | `league/flysystem-aws-s3-v3` belum terpasang |
| Single-writer vs multi-instance | **BELUM** | Belum diuji dengan beban tulis nyata |
| Upload < 100 MB | **SIAP** | Estimasi 11,88 MB setelah `.vercelignore` |

Dokumen ini tidak mengklaim deployment produksi, instance Turso, bucket
S3/R2, worker, atau scheduler. Yang terbukti baru container FrankenPHP dan
halaman login dengan SQLite ephemeral; Turso dan region `sin1` masih menunggu
deploy ber-kredensial.
