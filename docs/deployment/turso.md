# Runbook Operasi Turso (`vercel`)

Status: **RUNBOOK — UNVERIFIED AGAINST TURSO CLOUD.** Driver dan patch sudah
diukur terhadap `sqld` lokal, tetapi dokumen ini **belum pernah dijalankan
terhadap database Turso Cloud, token produksi, PITR, atau deployment Vercel
ber-Turso**. Tidak ada klaim live di sini. Semua langkah yang menyentuh
provisioning, rotasi, PITR, dan kuota wajib diverifikasi di dashboard Turso
sebelum dipakai produksi.

Runbook ini melengkapi [`vercel.md`](vercel.md) (deployment dan env container)
dan [`../security/secrets.md`](../security/secrets.md) (matriks secret).
Kontrak driver ada di
[`../adr/0013-turso-driver-php-patches.md`](../adr/0013-turso-driver-php-patches.md).

| Item | Nilai terukur |
|---|---|
| Driver | `minepos/libsql-laravel` (vendored dari fork `turso/libsql-laravel` 0.2.0) + patch lokal |
| Library native | `turso/libsql` 0.2.5, patch CharBox via `cweagans/composer-patches` |
| Runtime | PHP 8.5.12 + `ext-ffi`, `ffi.enable=true` |
| Uji driver | `sqld 0.24.32` lokal: 8 grup perilaku 12/12 PASS, 14/14 mode gagal transaksi PASS |
| Uji konkurensi | 2 worker × 50 order: 3/3 PASS, 100 order, 0 lost update |
| Bukti | `.omo/evidence/P6-02e/summary.md`, `.omo/evidence/P6-02d/summary.md` |

## 1. Provisioning

### 1.1 Prasyarat

| Komponen | Nilai |
|---|---|
| Turso CLI | 1.0.x; uji driver memakai v1.0.34 |
| Plan Turso | Dipilih sebelum produksi; lihat §5 untuk kuota dan retensi PITR |
| Region database | Singapura, kode `aws-ap-southeast-1` |
| Akses Vercel | Project Settings → Environment Variables (Production) |
| Runner migrasi | PHP 8.5.12 + `ext-ffi`, atau image yang sama dengan `Dockerfile.vercel` |

Jangan memakai token organization/group untuk aplikasi. Token aplikasi harus
scoped ke satu database.

### 1.2 Buat database di Singapura

```bash
turso auth login

# Pastikan kode region tersedia. Singapura = aws-ap-southeast-1.
turso db locations

# Buat group di Singapura, lalu database di group itu.
turso group create minepos-sin --location aws-ap-southeast-1 --wait
turso db create minepos-prod --group minepos-sin --wait

# URL libSQL (TLS) untuk aplikasi.
turso db show minepos-prod --url
```

Jika akun sudah memiliki group default di Singapura, lewati `group create` dan
pakai `--group default`. Membuat lebih dari satu group dibatasi oleh plan
(Scaler/Pro/Enterprise); bila plan hanya mengizinkan satu group dan group
default tidak berada di Singapura, pilih region saat group pertama dibuat atau
upgrade plan. Jangan menebak kode region dari nama kota; jalankan
`turso db locations`.

### 1.3 Token aplikasi

```bash
turso db tokens create minepos-prod --expiration 90d
```

Perilaku yang harus diketahui:

- Token yang dicetak hanya muncul sekali. Simpan langsung ke secret manager;
  jangan menyalinnya ke tiket, chat, shell history, atau log build.
- Token ini **database-scoped** dan memberi akses baca/tulis penuh ke
  `minepos-prod`; tidak ada token per-tabel.
- CLI saat ini tidak menyediakan revoke per token.
  `turso db tokens invalidate` mencabut **semua** token database-scoped untuk
  database itu. Konsekuensinya dibahas di §2.

### 1.4 Tempat menyimpan

| Nilai | Tempat | Catatan |
|---|---|---|
| `TURSO_DATABASE_URL` | Vercel Environment Variables (Production) | Bukan token, tetapi memuat topologi; jangan disebar |
| `TURSO_AUTH_TOKEN` | Vercel Environment Variables (Production), terenkripsi | Secret; hanya di secret store |
| Token CI/migrasi | CI secret store | Token terpisah dari produksi |
| Token operator | Password manager/secret store | Jangan dipakai aplikasi |

`.env.local` di workstation boleh berisi nilai pengembangan, tetapi file itu
tidak boleh dibaca, dicetak, atau di-commit. Image dan repo tidak boleh memuat
token.

### 1.5 Env yang dibaca aplikasi

`config/database.php` mendefinisikan koneksi `libsql`:

- `url` ← `TURSO_DATABASE_URL`
- `password` ← `TURSO_AUTH_TOKEN` (token, bukan password database generik)

Env minimum profil `vercel`:

| Variable | Nilai | Rahasia |
|---|---|---|
| `APP_PROFILE` | `vercel` | tidak |
| `DB_CONNECTION` | `libsql` | tidak |
| `TURSO_DATABASE_URL` | `libsql://minepos-prod-<organization>.turso.io` | sensitif topologi |
| `TURSO_AUTH_TOKEN` | token dari §1.3 | ya |
| `DB_FOREIGN_KEYS` | `true` | tidak |
| `SESSION_DRIVER` | `cookie` | tidak |
| `CACHE_STORE` | `array` | tidak |
| `QUEUE_CONNECTION` | `database` | tidak |
| `DB_QUEUE_CONNECTION` | `libsql` | tidak |

`docker/vercel-entrypoint.sh` memilih `DB_CONNECTION=libsql` otomatis bila
`TURSO_DATABASE_URL` terisi; tanpa URL itu container jatuh ke SQLite ephemeral
(bukan pilihan produksi). Tulis `DB_CONNECTION=libsql` eksplisit sebagai
kontrak profil.

### 1.6 Bentuk URL dan FFI

- Database Turso Cloud memakai `libsql://...` dan **wajib TLS**. Jangan
  mengganti skema menjadi `http://` untuk cloud.
- `sqld` lokal tanpa TLS harus memakai `http://127.0.0.1:8080`. Pada uji
  P6-02e, `libsql://127.0.0.1:8080` gagal dengan
  `InvalidContentType` karena klien TLS menerima respons plaintext; `ws://`
  tidak didukung build klien ini.
- `libsql://` terhadap listener plaintext bukan mode "tanpa TLS"; itu error
  konfigurasi.
- FFI wajib. Image `Dockerfile.vercel` sudah memasang `ext-ffi` dan
  `ffi.enable=true`. Runner migrasi di luar image harus menjalankan PHP dengan
  `-d extension=ffi -d ffi.enable=true`.
- Setelah `composer install` atau perubahan dependency, jalankan
  `bash tools/turso/check-install.sh` sebelum artisan/tes apa pun.

## 2. Rotasi token dan kunci backup

### 2.1 Rotasi terjadwal tanpa downtime

Token lama dan token baru sama-sama valid sampai token lama kedaluwarsa, jadi
rotasi normal memakai masa tumpang tindih:

1. Buat token baru untuk database yang sama:

   ```bash
   turso db tokens create minepos-prod --expiration 90d
   ```

2. Simpan token baru di Vercel Environment Variables (Production) dan, bila
   dipakai, di CI secret store. Jangan menimpa nilai lama di tempat lain
   sebelum verifikasi.
3. Redeploy produksi agar instance baru memakai token baru:

   ```bash
   vercel --prod
   ```

   Perubahan environment tidak berlaku pada deployment lama; deployment baru
   adalah titik potongnya.
4. Verifikasi koneksi aplikasi dengan token baru (§7): `php artisan db:doctor`
   harus exit 0, lalu smoke login dan satu transaksi tulis.
5. "Cabut token lama" untuk rotasi terjadwal berarti **biarkan token lama
   kedaluwarsa** pada tanggal yang dicatat. CLI tidak punya revoke per token;
   `turso db tokens invalidate` akan ikut mencabut token baru.

Catat tanggal expiry token lama dan token baru di tiket perubahan tanpa
menyalin nilainya. Rotasi normal berikutnya dilakukan sebelum token aktif
kedaluwarsa.

### 2.2 Rotasi insiden (cabut segera)

Jika token diduga bocor, token lama tidak boleh dibiarkan hidup sampai expiry.
Karena `invalidate` mencabut semua token database, urutannya berbeda:

1. Umumkan maintenance window singkat. Selama jendela ini request yang
   menyentuh database akan gagal.
2. Cabut semua token database:

   ```bash
   turso db tokens invalidate minepos-prod --yes
   ```

3. **Setelah** invalidasi, buat token pengganti:

   ```bash
   turso db tokens create minepos-prod --expiration 90d
   ```

   Token yang dibuat sebelum invalidasi ikut mati; karena itu jangan membuat
   token baru lebih dulu untuk jalur insiden.
4. Set `TURSO_AUTH_TOKEN` baru di Vercel Production, redeploy, dan verifikasi
   (§7).
5. Perbarui token CI/operator yang terpisah. Jika paparan mencakup secret lain,
   ikuti [`../security/incident-response.md`](../security/incident-response.md).

Jendela gangguan = waktu antara invalidasi dan deployment baru menerima token
pengganti. Ini trade-off yang disengaja: pencabutan segera tidak bisa
zero-downtime dengan CLI saat ini.

### 2.3 Rotasi kunci backup terpisah

Kunci backup (`MINEPOS_BACKUP_KEY` atau `--key-file`) **bukan** token Turso dan
tidak dirotasi bersamaan. Rotasi kunci ini tidak mengubah `TURSO_AUTH_TOKEN`
dan sebaiknya dijadwalkan di jendela terpisah. Kunci ini adalah kunci 32 byte
libsodium secretstream untuk `offline:export`; container web Vercel tidak
membutuhkannya.

1. Generate kunci baru di host tepercaya:

   ```bash
   php -r 'echo base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen()), PHP_EOL;' \
     > /secure/offline/minepos-backup-<tanggal>.key
   chmod 600 /secure/offline/minepos-backup-<tanggal>.key
   ```

2. Simpan di secret manager dan satu salinan offline; catat key ID, tanggal,
   pemilik, dan backup mana yang memakainya.
3. Enkripsi ulang backup yang masih dipertahankan: restore backup lama ke
   database sementara dengan kunci lama, jalankan `offline:export` dengan
   `--key-file=<kunci-baru>`, lalu verifikasi manifest, checksum, dan restore
   round-trip.
4. Alternatif yang lebih murah: pertahankan kunci lama **hanya** untuk backup
   lama sampai retensi habis, dan pakai kunci baru untuk semua export baru.
5. Jangan hapus kunci lama sebelum semua backup yang memakainya kedaluwarsa.
   Kunci hilang berarti backup tidak dapat direstore.

Rotasi `APP_KEY` adalah prosedur terpisah dan tidak diulang di sini; lihat
[`../security/secrets.md`](../security/secrets.md).

## 3. Migrasi

### 3.1 Mengapa migrasi saat rilis, bukan saat container boot

Migrasi `libsql` dijalankan **sekali per rilis** dari CI/workstation yang dapat
menjangkau Turso, bukan dari entrypoint container. Alasannya:

- Turso adalah satu database remote yang dipakai semua instance.
- Vercel dapat menyalakan beberapa container bersamaan saat trafik naik atau
  setelah scale-to-zero.
- Migrator Laravel tidak memiliki lock lintas-proses. Dua instance yang
  menjalankan `migrate --force` bersamaan dapat menabrak migrasi yang sama dan
  membuat container gagal boot.
- Entrypoint sengaja menulis log `skipping startup migrations` untuk `libsql`
  dan langsung menjalankan FrankenPHP.

Konsekuensi: migrasi yang belum dijalankan adalah kegagalan rilis, bukan
kegagalan boot. Deploy kode yang membutuhkan kolom baru tanpa menjalankan
migrasi akan menghasilkan 500 pada request pertama yang menyentuh kolom itu.

### 3.2 Prosedur rilis

Jalankan dari runner yang menerima env dari secret store. Jangan menulis token
di command line atau log.

```bash
# 0. Gerbang install/patch dan FFI.
bash tools/turso/check-install.sh
php -d extension=ffi -d ffi.enable=true -r \
  'echo extension_loaded("ffi") ? "ffi=on\n" : "ffi=OFF\n";'

# 1. Pastikan koneksi dan schema saat ini sehat.
php artisan db:doctor --connection=libsql

# 2. Catat timestamp PITR sebelum perubahan apa pun.
date -u +%Y-%m-%dT%H:%M:%SZ

# Opsional: snapshot database penuh (memakai kuota database/plan).
PRE=$(date -u +%Y%m%dT%H%M%SZ)
turso db create "minepos-pre-$PRE" --from-db minepos-prod --wait

# 3. Jalankan migrasi sekali.
php artisan migrate --force --no-interaction

# 4. Buktikan state dan kesehatan setelah migrasi.
php artisan migrate:status
php artisan db:doctor --connection=libsql
```

Baru setelah langkah 4 sukses, deploy kode baru ke Vercel dan lakukan smoke
login, satu order, halaman pesanan `/pesanan/{public_id}`, dan satu
pembayaran. Migrasi harus **expand-only**: kode lama harus tetap dapat membaca
schema baru selama jendela deploy. Jangan menjalankan `migrate:rollback` di
produksi; rollback data adalah restore PITR/backup.

> **Batch single-UUID (2026-12-17).** `create_orders_table` tidak lagi membuat
> `receipt_token`, `public_id` memakai UUID v4 `string(36)`, dan `receipt_footer`
> dihapus. Database Turso existing yang masih memiliki `receipt_token`/ULID
> tidak memiliki jalur migrasi data atau legacy; reset penuh dengan
> `migrate:fresh --seed` diperlukan (tanpa data migration/legacy).

`php artisan migrate --pretend` boleh dipakai di CI untuk memeriksa DDL, tetapi
bukan pengganti migrasi nyata.

### 3.3 Pemulihan migrasi setengah jadi

Grammar schema SQLite/libSQL tidak membungkus seluruh migrasi dalam satu
transaksi schema (`supportsSchemaTransactions()` bernilai false). Satu
statement DDL atomik, tetapi migrasi multi-statement dapat berhenti di tengah:
sebagian tabel/kolom/index sudah ada, sementara baris di `migrations` belum
tercatat.

Gejala:

- `php artisan migrate:status` menunjukkan migrasi masih `Pending`.
- Menjalankan ulang `migrate --force` gagal dengan "table already exists" atau
  "duplicate column".
- Request yang memakai kolom/index baru menghasilkan 500.

Prosedur pemulihan:

1. **Hentikan writer.** Set `LIMIT_MODE=MAINTENANCE` dan redeploy agar request
   tulis ditolak 503 + `Retry-After`; hentikan daemon worker/scheduler bila
   ada. Jangan membiarkan trafik menulis di schema yang belum pasti.
2. **Ambil bukti.** Jalankan `php artisan migrate:status`,
   `php artisan db:doctor`, dan periksa schema aktual:

   ```bash
   turso db shell minepos-prod \
     "SELECT type, name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name;"
   ```

3. **Pilih jalur:**
   - Jika migrasi hanya DDL additive dan bagian yang kurang jelas, tulis
     **migrasi forward-fix baru** (timestamp baru) yang memakai
     `Schema::hasTable()`/`hasColumn()`/`hasIndex()` sebelum setiap langkah.
     Jalankan prosedur §3.2 lagi. Jangan mengedit migrasi yang sudah dicatat.
   - Jika ada DML, data tidak pasti, atau schema tidak dapat diprediksi,
     restore PITR ke timestamp sebelum migrasi (§4.2) ke database baru,
     arahkan `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN` ke database itu, lalu
     deploy ulang rilis sebelumnya.
4. **Jangan** menghapus baris `migrations` atau menyisipkan baris "sudah
   jalan" secara manual kecuali schema sudah diverifikasi persis sama dengan
   definisi migrasi. Jangan memakai `migrate:rollback` sebagai pemulihan
   produksi.
5. Setelah pulih, verifikasi row count, `PRAGMA integrity_check`,
   `PRAGMA foreign_key_check`, lalu smoke sebelum mengembalikan `LIMIT_MODE`
   ke `NORMAL`.

## 4. Backup dan PITR

### 4.1 Apa yang disediakan Turso

Turso membuat backup otomatis pada setiap `COMMIT` dan menyediakan
point-in-time restore (PITR) sesuai retensi plan:

| Plan | Retensi PITR |
|---|---:|
| Free | 1 hari |
| Developer | 10 hari |
| Scaler | 30 hari |
| Pro | 90 hari |

Angka ini adalah referensi plan per 2026-12-09; verifikasi plan dan retensi
aktual di dashboard Turso. `[PERLU VERIFIKASI: DevOps, G6]`

PITR **membuat database baru** dari database sumber pada timestamp tertentu;
ia tidak memulihkan di tempat. Database yang sudah dihapus tidak dapat
dihidupkan kembali lewat PITR (plan berbayar memiliki fitur restore deleted
database dengan batas hari sendiri). Karena database baru membutuhkan URL dan
token baru, recovery selalu mencakup perubahan environment dan redeploy.

### 4.2 Prosedur dan verifikasi PITR

Jangan menguji PITR dengan menimpa database produksi. Buat database uji dari
timestamp, verifikasi, lalu hapus.

```bash
TS='2026-12-09T10:00:00Z'   # RFC3339; ganti dengan waktu sebelum insiden

turso db create minepos-pitr-verify --from-db minepos-prod --timestamp "$TS" --wait
turso db show minepos-pitr-verify --url

# Verifikasi isi database hasil restore.
turso db shell minepos-pitr-verify "PRAGMA integrity_check;"
turso db shell minepos-pitr-verify "PRAGMA foreign_key_check;"
turso db shell minepos-pitr-verify \
  "SELECT COUNT(*) AS orders FROM orders; SELECT COUNT(*) AS items FROM order_items;"

# Setelah yakin, hapus database uji.
turso db destroy minepos-pitr-verify --yes
```

Recovery produksi:

1. Hentikan writer (`LIMIT_MODE=MAINTENANCE`, redeploy; hentikan daemon).
2. Buat database recovery dari timestamp sebelum insiden.
3. Buat token baru untuk database recovery; token database lama tidak berlaku
   untuk database baru.
4. Set `TURSO_DATABASE_URL` dan `TURSO_AUTH_TOKEN` baru, redeploy.
5. Jalankan §7, smoke login/order, lalu buka trafik.
6. Jangan hapus database lama sampai recovery diverifikasi dan retensi backup
   baru aman; simpan sebagai forensik.

RPO efektif = timestamp PITR terakhir yang tersedia. Target repo adalah
"mengikuti PITR/plan"; RTO target 30–60 menit.

### 4.3 Export terenkripsi tingkat aplikasi

`php artisan offline:export` menambahkan salinan logis yang tidak bergantung
pada akun/region Turso:

- Default aktif: enkripsi libsodium secretstream
  (`xchacha20poly1305`), kunci dari `MINEPOS_BACKUP_KEY` atau `--key-file`.
- Menghasilkan manifest + checksum + `data/*.jsonl`; tidak menyertakan file
  gambar/chart.
- Bisa direstore lewat `offline:import` di VPS/CLI; bukan pengganti PITR dan
  bukan backup byte-identik.
- RPO mengikuti jadwal export, bukan waktu commit.

Yang ditambahkan export di atas PITR:

| Aspek | PITR Turso | Export terenkripsi |
|---|---|---|
| Kontinu | ya, per commit | tidak, mengikuti jadwal |
| Portabilitas | terikat akun/region Turso | file mandiri, bisa disimpan offsite |
| Enkripsi | dikelola platform | kunci di luar platform |
| Media/gambar | ikut database | tidak ikut |
| Restore | database baru + URL/token baru | import ke database target |

Jalankan export sebelum migrasi berisiko dan simpan salinan terenkripsi di
lokasi terpisah. Kunci backup tidak boleh berada di direktori export, image,
atau repo. Detail restore ada di
[`../backup-restore.md`](../backup-restore.md).

## 5. Kuota dan batas

### 5.1 Kuota plan

Referensi plan Turso per 2026-12-09:

| Plan | Storage | Rows read/bulan | Rows written/bulan | PITR |
|---|---:|---:|---:|---:|
| Free | 5 GB | 500 juta | 10 juta | 1 hari |
| Developer | 9 GB | 2,5 miliar | 25 juta | 10 hari |
| Scaler | 24 GB | 100 miliar | 100 juta | 30 hari |
| Pro | 50 GB | 250 miliar | 250 juta | 90 hari |

Target awal repo (5 GB, 500 juta reads, 10 juta writes, 3 GB sync) sama dengan
plan Free. Angka ini **bukan** jaminan plan produksi; pilih plan berdasarkan
pemakaian terukur dan verifikasi dashboard. `[PERLU VERIFIKASI: DevOps, G6]`

### 5.2 Cara Turso menghitung

- **Rows read** menghitung baris yang **dipindai**, bukan baris yang
  dikembalikan. Query tanpa index memindai seluruh tabel; pagination, index,
  dan query terarah menurunkan angka ini.
- **Rows written** menghitung baris yang di-insert/di-update, ditambah
  pembaruan index. Menambah index menaikkan biaya tulis.
- Transaksi yang dibatalkan tetap dihitung writes untuk baris yang sempat
  ditulis. Jangan memakai transaksi panjang sebagai "percobaan gratis".
- `SELECT 1` tetap dihitung satu row read.
- Export, laporan agregat, dan data mining membaca banyak baris; jadwalkan di
  luar jam sibuk dan batasi rentangnya.

### 5.3 Saat kuota habis

Perilaku default (overage dimatikan):

- Jika **satu** metrik terlampaui (storage, rows read, rows written, atau
  sync), Turso memblokir database, walaupun metrik lain masih di bawah kuota.
- Query gagal dengan kode error `BLOCKED`; ini bukan timeout dan bukan
  `SQLITE_BUSY`.
- Di aplikasi, `LibsqlException` yang memuat `BLOCKED` naik menjadi HTTP 500
  dengan halaman "Terjadi Kesalahan". `/up` tetap 200 karena health check
  Laravel tidak membuka database. Login dan kasir ikut gagal.
- Overage yang diaktifkan mengubah blokir menjadi tagihan per pemakaian; plan
  Free tidak memiliki overage.

Mitigasi:

1. Sebelum produksi, putuskan overage: aktifkan (dan pantau tagihan) atau
   pilih plan yang cukup. Jangan mengandalkan blokir sebagai kontrol biaya.
2. Jika sudah `BLOCKED`: aktifkan overage atau upgrade plan, lalu verifikasi
   koneksi. Blokir tidak hilang hanya dengan menunggu kecuali kuota bulanan
   di-reset pada awal bulan kalender.
3. Kurangi pemakaian: index untuk filter/sort, hindari `COUNT(*)` besar,
   matikan export/data mining sementara (`FEATURE_EXPORTS`,
   `FEATURE_DATAMINING`), dan set `LIMIT_MODE=READ_ONLY` atau `MAINTENANCE`
   lebih awal agar tulisan ditolak 503 dengan pesan yang jelas, bukan 500.
4. Catat waktu, metrik yang terlampaui, dan tindakan di tiket insiden. Jangan
   menghapus data untuk "mengejar" kuota tanpa backup/PITR.

## 6. Incident playbook

Semua kegagalan database di produksi memakai `APP_DEBUG=false`, sehingga
pengguna tidak melihat stack trace. Halaman 500 standar berbunyi "Terjadi
Kesalahan" / "Terjadi kesalahan pada server. Silakan coba beberapa saat lagi."
Untuk penolakan tulis oleh `LimitGuard`, halaman 503 berbunyi "Layanan Tidak
Tersedia" dengan `Retry-After: 60`.

Langkah diagnosis awal yang sama untuk semua kasus:

```bash
# Status platform dan database dari workstation operator.
turso db show minepos-prod
turso db shell minepos-prod "SELECT 1;"

# Status aplikasi (env dari secret store; output tidak memuat token).
php artisan db:doctor --connection=libsql
php artisan migrate:status
```

Jika `turso db shell` berhasil tetapi `db:doctor` gagal, masalah ada di
env/token/egress aplikasi. Jika keduanya gagal, masalah ada di platform,
region, atau database.

### 6.1 Database tidak dapat dijangkau

| Aspek | Nilai |
|---|---|
| Gejala log | `LibsqlException` dengan pesan transport/Hrana/timeout; bukan `BLOCKED` |
| Yang dilihat pengguna | HTTP 500 "Terjadi Kesalahan"; `/up` bisa tetap 200 |
| Cek pertama | Status Turso, `turso db show`, `turso db shell "SELECT 1;"` |
| Tindakan | Tunggu/retry terkendali; jika platform down, ikuti status page; jika hanya aplikasi, periksa token, URL, dan egress Vercel |

Aplikasi tidak memiliki retry otomatis lintas request untuk kegagalan koneksi.
Kasir harus mengulang transaksi setelah koneksi pulih; pastikan tidak ada
order yang setengah tersimpan (transaksi yang gagal di-rollback).

### 6.2 `TRANSACTION_TIMEOUT`

`sqld` mengantrekan writer, bukan menolak cepat. Jika satu transaksi memegang
write slot sementara writer lain menunggu, server memaksa rollback pemegang
slot setelah sekitar 5 detik. Error mentah yang terukur:

```text
Libsql\LibsqlException
Hrana: `stream error: `Error { message: "Transaction timed out", code: "TRANSACTION_TIMEOUT" }``
```

| Aspek | Nilai |
|---|---|
| Penyebab | Transaksi tulis berjalan > ~5 detik **saat ada writer lain menunggu** |
| Efek | Transaksi pemegang slot di-rollback; writer yang menunggu lanjut |
| Yang dilihat pengguna | HTTP 500; order yang sedang diproses tidak commit dan harus diulang |
| Tuning | `PRAGMA busy_timeout` **ditolak** over Hrana (`unsupported statement`); tidak ada knob SQL client untuk timeout ini |
| Tindakan | Pendekkan transaksi tulis; jangan panggil HTTP/printing/mining/LLM di dalam transaksi; hindari bulk update saat jam sibuk; tambah index untuk mempercepat update |

Transaksi idle tanpa writer lain tidak dibunuh (uji 0–8 detik lolos). Timeout
hanya muncul saat ada kontensi. Bila sering terjadi, cari request dengan
transaksi terpanjang di log dan pindahkan pekerjaan berat ke queue di luar
transaksi.

### 6.3 Token dicabut atau kedaluwarsa

| Aspek | Nilai |
|---|---|
| Gejala log | Error autentikasi Hrana/HTTP (401/403); bukan `BLOCKED` atau timeout |
| Yang dilihat pengguna | HTTP 500; login dan kasir gagal |
| Tindakan | Buat token baru, set `TURSO_AUTH_TOKEN`, redeploy (§2.2), verifikasi §7 |

Jika token dicabut karena insiden, anggap semua secret yang pernah berada di
lingkungan yang sama berisiko dan ikuti
[`../security/incident-response.md`](../security/incident-response.md).
Ingat: `turso db tokens invalidate` mencabut semua token database, termasuk
token yang baru dibuat sebelum invalidasi.

### 6.4 Region outage

Vercel compute `sin1` (target) dan database Turso `aws-ap-southeast-1` adalah
dua region terpisah; keduanya harus hidup. Konfigurasi satu region primer ini
tidak memiliki failover otomatis ke region lain.

| Aspek | Nilai |
|---|---|
| Gejala | Semua query timeout/error; `turso db shell` juga gagal; status page Turso menunjukkan gangguan region |
| Yang dilihat pengguna | HTTP 500 atau timeout; `/up` tetap 200 |
| Tindakan | Restore PITR ke group di region alternatif, set URL/token baru, redeploy |
| Batas | Group kedua hanya tersedia pada plan Scaler/Pro/Enterprise; di plan lebih rendah eskalasi ke Turso dan gunakan RTO yang disepakati |

Data loss mengikuti timestamp PITR yang tersedia. Jangan mengarahkan aplikasi
ke region lain tanpa restore; database tidak otomatis muncul di region baru.
Buat group alternatif lebih dulu, lalu arahkan restore ke group itu:

```bash
turso group create minepos-alt --location <kode-region-alt> --wait
turso db create minepos-recovery --from-db minepos-prod \
  --timestamp "$TS" --group minepos-alt --wait
```

### 6.5 Kuota `BLOCKED`

Lihat §5.3. Ringkasnya: semua query gagal dengan `BLOCKED`, pengguna melihat
500, dan `/up` tidak mendeteksi masalah. Aktifkan overage/upgrade atau kurangi
pemakaian; blokir berlaku untuk seluruh database, bukan hanya metrik yang
terlampaui.

### 6.6 Migrasi setengah jadi

Gejala dan prosedur ada di §3.3. Jangan menjalankan ulang migrasi yang sama
tanpa memeriksa schema; jangan memakai `migrate:rollback` di produksi.

## 7. Perintah verifikasi

Jalankan di runner yang sudah menerima env dari secret store. Jangan memakai
`set -x`, `env`, atau `cat` pada file env; output di bawah hanya berisi status,
nama migrasi, dan angka.

```bash
# 1. Patch/install gate (wajib setelah composer install/update).
bash tools/turso/check-install.sh

# 2. FFI terlihat oleh PHP yang dipakai.
php -d extension=ffi -d ffi.enable=true -r \
  'echo extension_loaded("ffi") ? "ffi=on\n" : "ffi=OFF\n";'

# 3. Konektivitas + PRAGMA dari jalur aplikasi.
#    Exit 0 = sehat; exit non-zero = jangan deploy.
php artisan db:doctor --connection=libsql

# 4. State migrasi: semua baris harus Ran, tidak ada Pending.
php artisan migrate:status

# 5. Ringkasan tabel + row count (opsional; bisa lambat di remote).
php artisan db:show --counts

# 6. Verifikasi langsung ke database dari workstation operator.
#    Perintah ini memakai login CLI Turso, bukan token aplikasi.
turso db shell minepos-prod ".tables"
turso db shell minepos-prod \
  "SELECT COUNT(*) AS applied, COALESCE(MAX(batch), 0) AS last_batch FROM migrations;"
turso db shell minepos-prod \
  "SELECT migration FROM migrations ORDER BY id DESC LIMIT 1;"
turso db shell minepos-prod \
  "SELECT COALESCE(MAX(schema_version), 1) AS schema_version FROM app_settings;"
turso db shell minepos-prod \
  "SELECT 'orders' AS tabel, COUNT(*) AS baris FROM orders
   UNION ALL SELECT 'order_items', COUNT(*) FROM order_items
   UNION ALL SELECT 'payments', COUNT(*) FROM payments;"
turso db shell minepos-prod "PRAGMA integrity_check;"
turso db shell minepos-prod "PRAGMA foreign_key_check;"
```

Cara membaca:

- `db:doctor` wajib `Hasil: SEHAT`. Pemeriksaan journal/WAL/busy timeout
  dilewati untuk `libsql` karena dikelola remote; integrity dan FK tetap
  diperiksa.
- `migrate:status` harus menunjukkan seluruh migrasi `Ran`. Jumlah total
  mengikuti repo (23 create-only baseline + migrasi additive), jadi jangan
  menulis angka total ke alert.
- `migrations.last_batch` adalah batch migrasi terakhir; `migration` terakhir
  adalah migrasi terbaru yang tercatat. Ini pengganti "schema version" yang
  dapat diandalkan.
- `app_settings.schema_version` adalah versi untuk manifest export, bukan
  nomor migrasi. Nilainya boleh `NULL`; `Manifest` memakai fallback 1. Jangan
  memakai angka ini untuk menyimpulkan jumlah migrasi.
- `PRAGMA integrity_check` harus `ok`; `PRAGMA foreign_key_check` harus kosong.
- Row count `COUNT(*)` memindai seluruh tabel dan menambah rows read. Jalankan
  secukupnya, bukan setiap menit. `db:show` tidak menampilkan password, tetapi
  menampilkan konfigurasi koneksi; jangan tempel output-nya ke kanal publik.

Untuk uji kontrak aplikasi terhadap Turso (nightly/manual, bila secret
tersedia):

```bash
vendor/bin/phpunit -c phpunit.turso.xml
```

Driver libSQL vendor + patch sudah terpasang. Tanpa
`TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN`, suite itu tidak dijalankan dan bukan
PASS.

## 8. Known failure modes driver dan patch

Empat kelas input berikut adalah defect terukur pada driver FFI sebelum patch.
Semuanya ditutup oleh patch lokal, bukan oleh perubahan aplikasi:

| Input | Sebelum patch | Setelah patch |
|---|---|---|
| Teks non-ASCII (`café`, `日本語`, 🚀) | Disimpan sebagai BLOB karena `ctype_print()` hanya ASCII; `WHERE` gagal | Valid UTF-8 tanpa NUL disimpan sebagai TEXT; `WHERE` menemukan baris |
| String `"0"` | Proses abort `0xC0000005` (jalur `CharBox` memakai `if ($str)`) | TEXT `"0"`, 1 byte, tanpa crash |
| String kosong `""` | Proses abort `0xC0000005` (TEXT) atau Rust `capacity overflow` (BLOB kosong) | TEXT kosong; `Blob('')` tetap BLOB kosong, tanpa crash |
| Teks berbentuk JSON (`{"a":1}`, `[1,2]`, `true`, `"x"`) | Otomatis di-`json_decode` menjadi array/bool/scalar | Dikembalikan sebagai string apa adanya |
| NUL di dalam teks (`a\0b`) | Jalur text mentah terpotong menjadi `a` | Diklasifikasikan BLOB; 3 byte `61 00 62` round-trip utuh. NUL tidak diklaim sebagai TEXT; kontraknya BLOB agar byte tidak hilang |

Patch yang terpasang:

| Patch | Lokasi | Fungsi |
|---|---|---|
| CharBox empty/zero | `patches/turso-libsql-charbox-empty.patch` | `if ($str)` → `if ($str !== null)`; memperbaiki `"0"`/`""` |
| UTF-8 text predicate | `packages/libsql-laravel` (`LibsqlStatement`) | Valid UTF-8 tanpa NUL → TEXT; selain itu BLOB |
| Hapus JSON decode implisit | `packages/libsql-laravel` (`helpers.php`) | String tidak lagi di-`json_decode` otomatis |
| Raw SQL transaction | `packages/libsql-laravel` (`LibsqlDatabase`/`LibsqlConnection`) | `BEGIN IMMEDIATE`/`COMMIT`/`ROLLBACK` dikirim sebagai SQL di koneksi yang sama |
| FFI autoload guard | `tools/turso/patches/turso-libsql-ffi-autoload-guard.patch` | `die()` saat autoload diganti `return;` agar kegagalan FFI tidak terlihat sukses |

Fakta transaksi yang menyertai patch:

- `BEGIN IMMEDIATE` **mengambil write slot di server** sebelum baris pertama
  ditulis. Pada uji `sqld`, writer kedua tertahan sekitar 2,7 detik saat
  pemegang slot bertahan 3 detik, lalu berhasil; tidak ada `SQLITE_BUSY` atau
  HTTP 409.
- Writer berikutnya **diantrekan**, bukan gagal cepat. Pemegang slot yang
  melewati ~5 detik saat ada penantang di-force-rollback dengan
  `TRANSACTION_TIMEOUT` (§6.2).
- `PRAGMA busy_timeout` ditolak over Hrana. Jangan mengandalkan busy timeout
  lokal untuk mengatur kontensi remote.
- Savepoint/nested transaction dan 14 mode gagal transaksi lulus terhadap
  `sqld` (P6-02e).

**Setelah setiap perubahan dependency** (`composer update`, bump
`minepos/libsql-laravel`, bump `turso/libsql`, atau upgrade PHP/image):

1. `composer install` harus gagal bila patch tidak dapat diterapkan
   (`composer-exit-on-patch-failure: true`).
2. Jalankan `bash tools/turso/check-install.sh`; script ini menolak autoload
   `die()` yang tersisa dan memastikan `php artisan --version` benar-benar
   mencetak versi Laravel.
3. Jalankan ulang kontrak driver terhadap `sqld` (8 grup perilaku, 14 mode
   gagal transaksi, dan gate 2 worker × 100 order). Jangan menganggap
   `composer install` hijau sebagai bukti perilaku patch; `check-install.sh`
   hanya menjaga guard autoload, bukan semantik TEXT/transaksi.
4. Baru setelah ketiganya lulus, deploy. Jika salah satu gagal, pin ulang
   dependency atau perbaiki patch; jangan mematikan `composer-exit-on-patch-failure`.

## 9. Batasan dan status

- **Belum ada database Turso Cloud** yang dipakai untuk menulis dokumen ini.
  Perintah provisioning, rotasi, PITR, dan kuota belum dieksekusi.
- Uji driver dilakukan terhadap `sqld` lokal tanpa TLS, tanpa auth token, dan
  tanpa WAN. Perilaku Turso Cloud, TLS, dan latensi Vercel belum terukur.
- PITR dan kuota mengikuti plan; angka di §4/§5 adalah referensi plan dan wajib
  dicek di dashboard. `[PERLU VERIFIKASI: DevOps, G6]`
- Satu database, satu region primer. Tidak ada failover otomatis; recovery
  region membutuhkan restore ke group region lain dan plan yang mengizinkan.
- Kontensi tulis diserialkan server. Transaksi tulis > ~5 detik saat ada
  penantang akan di-rollback; aplikasi tidak memiliki retry otomatis untuk
  `TRANSACTION_TIMEOUT`.
- FFI tetap berisiko: satu abort saat shutdown pernah teramati di uji remote
  dan tidak reproducible; mitigasi sementara adalah melepas statement sebelum
  koneksi. Ini alasan tambahan untuk tidak menganggap driver "selesai" hanya
  karena test lulus.
- Dokumentasi ini diverifikasi untuk link/struktur dengan
  `bash tools/check-docs.sh`; itu bukan bukti operasi Turso.

| Gate | Status | Catatan |
|---|---|---|
| Runbook provisioning/rotasi/migrasi/PITR/kuota | **Tersedia (dokumen)** | Belum dijalankan terhadap Turso Cloud |
| Driver + patch vs `sqld` | **PASS lokal** | P6-02e: 12/12 kontrak, 14/14 transaksi, gate 3/3 |
| Turso Cloud live | **BELUM** | Butuh database, token, dan deploy ber-kredensial |
| PITR drill | **BELUM** | Butuh database dan timestamp nyata |
| Rotasi token tanpa downtime | **BELUM diuji** | Revoke per token tidak tersedia di CLI |
| Kuota/overage | **BELUM diuji** | Angka plan harus diverifikasi di dashboard |
