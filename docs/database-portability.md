# Database: SQLite dan Turso/libSQL

MinePOS memakai satu keluarga database: **SQLite**. VPS, local, testing, dan
Android memakai file SQLite; profil Vercel memakai Turso/libSQL remote. Tidak
ada driver database lain yang didukung runtime.

## Matriks profil

| Profil | `DB_CONNECTION` | Lokasi | Session/cache/queue |
|---|---|---|---|
| `vps` | `sqlite` | `/data/database.sqlite` di volume `minepos-data` | database |
| `vercel` | `libsql` | `TURSO_DATABASE_URL` remote | cookie / array / database |
| `android` | `sqlite` | app storage perangkat | database / database / sync |
| local | `sqlite` | `database/database.sqlite` | database |
| testing | `sqlite` | `database/testing.sqlite` atau `:memory:` | array / array / sync |

`config/database.php` hanya mendefinisikan koneksi `sqlite` dan `libsql`.
`DbDialect` menolak driver di luar `sqlite`, `libsql`, dan `turso`, sehingga
tidak ada fallback SQL dari engine lain yang diam-diam dipakai.

## SQLite PRAGMA

Nilai berikut dipakai di VPS dan Android:

| Env | Nilai | Arti |
|---|---|---|
| `DB_FOREIGN_KEYS` | `true` | foreign key aktif |
| `DB_SQLITE_JOURNAL_MODE` | `WAL` | pembaca tidak memblokir penulis |
| `DB_SQLITE_BUSY_TIMEOUT` | `5000` | tunggu 5 detik sebelum `SQLITE_BUSY` |
| `DB_SQLITE_SYNCHRONOUS` | `NORMAL` | kompromi aman untuk WAL |
| `DB_SQLITE_TRANSACTION_MODE` | `IMMEDIATE` | ambil reserved lock di awal transaksi |

Jangan memakai `journal_mode=DELETE` untuk aplikasi normal; WAL dibutuhkan
agar satu writer dan beberapa pembaca dapat hidup bersama. Jangan menaruh file
SQLite di NFS/SMB: WAL membutuhkan file locking POSIX yang benar.

`php artisan db:doctor` memeriksa FK, journal, busy timeout, synchronous,
integrity, dan WAL tanpa menulis atau melakukan migrasi.

## Konkurensi

SQLite hanya punya **satu writer**. Aturan:

- Satu instance `app` untuk satu file SQLite. Jangan menambah replika.
- Transaksi tulis memakai `IMMEDIATE`; retry hanya untuk `SQLITE_BUSY`.
- Tidak ada row lock seperti database server. Conditional update, transaksi
  pendek, dan unique index adalah pengganti `lockForUpdate()`.
- Worker, scheduler, dan web berbagi file yang sama; SQLite menyerialkan
  penulis, bukan menjalankannya paralel.
- VPS dengan banyak kasir simultan tetap memakai satu writer; skala horizontal
  hanya lewat profil Vercel/Turso.

## Dialek SQL

`app/Support/DbDialect.php` adalah satu-satunya tempat fragmen SQL spesifik
engine. API saat ini:

| Kebutuhan | Helper | Output |
|---|---|---|
| Tanggal | `DbDialect::date($expr)` | `DATE(expr)` |
| Format tanggal | `DbDialect::dateFormat($expr, 'YYYY-MM-DD')` | `strftime('%Y-%m-%d', expr)` |
| Pencarian case-insensitive | `DbDialect::likeInsensitive($column)` | `LOWER(col) LIKE LOWER(?)` |
| JSON bind | `DbDialect::jsonCast($placeholder)` | placeholder apa adanya (SQLite menyimpan JSON sebagai TEXT) |
| Cast integer | `DbDialect::integerCast($expr)` | `CAST(expr AS INTEGER)` |
| Matikan/aktifkan FK | `disableForeignKeys()` / `enableForeignKeys()` | `PRAGMA foreign_keys = OFF/ON` |

Token nama bulan (`MON`/`MONTH`) tidak didukung `strftime()` dan ditolak
dengan `InvalidArgumentException`; format nama bulan di PHP.

Aplikasi tidak boleh memanggil `DB::connection()->getDriverName()` langsung
untuk bercabang SQL. Gunakan `DbDialect` atau query Eloquent portabel.

## Migrasi dan seed

- Baseline: **23 create-only** `2026_06_28_000001`–`000023`, tanpa squash.
  `create_orders_table` tidak lagi membuat `receipt_token`.
- Migrasi additive setelah baseline: index, `public_id` `string(36)` nullable,
  tabel operasional, `schema_version`, dan `expires_at` recovery code. Total
  **29** migrasi = 23 create-only + 6 additive; 0 data-writing; 0 legacy names.
- Kontrak identitas publik: `public_id` UUID v4 36 karakter
  (`App\Support\PublicId`, `generate()` = `Str::uuid()`, `isValid()` =
  `Str::isUuid()`) untuk 14 tabel bisnis. `receipt_token` sudah dihapus dari
  schema/model/route/seed/offline/operasi; tidak ada URL legacy
  `/struk-pesanan/{token}`.
- **Tidak ada data-writing migration** di `database/migrations/`. Tiga data
  migration lama ada di `database/migrations-archive/` dan diganti command:
  `minepos:normalize-batch-codes`, `minepos:rebrand-files`,
  `minepos:backfill-menu-units`.
- `migrate:fresh --seed` hanya untuk local/testing/demo. Produksi memakai
  `migrate --force`; rollback data memakai restore backup, bukan
  `migrate:rollback`. Database existing sebelum batch single-UUID (masih
  memiliki `receipt_token`/`public_id` ULID) tidak punya jalur migrasi data atau
  legacy dan wajib reset penuh `migrate:fresh --seed`.
- Backfill `public_id` adalah command terpisah:
  `public_ids:backfill` lalu `public_ids:verify` (keduanya UUID; `verify`
  menolak NULL dan UUID invalid), baru unique index. Manifest/JSONL
  `offline:export`/`offline:import` juga memvalidasi `public_id` UUID.
- `migrate --pretend` dipakai di CI untuk memastikan DDL didukung libSQL.

Detail: [`docs/migrations-baseline.md`](migrations-baseline.md).

## Python data mining

FastAPI bersifat **stateless**: Laravel mengirim dataset bounded, Python
mengembalikan `summary`/`tables`/`charts` spec JSON v2, dan Python tidak
membuka koneksi database, tidak menulis tabel aplikasi, dan tidak memakai
adapter Turso. Jangan menambahkan koneksi database ke layanan mining.

## Verifikasi

```bash
# Test cepat tanpa database file
vendor/bin/phpunit -c phpunit.memory.xml

# Test default file-backed SQLite (butuh database/testing.sqlite)
touch database/testing.sqlite
php artisan test

# Kontrak Turso (nightly/manual; driver vendor + patch terpasang; butuh secret Turso)
vendor/bin/phpunit -c phpunit.turso.xml

# Kesehatan database
php artisan db:doctor
```

## Batasan

- SQLite tidak terenkripsi. Enkripsi volume/host dan backup; jangan
  mengklaim database terenkripsi.
- Turso/libSQL sudah di-vendor + patch (CharBox, predikat UTF-8, JSON decode,
  transaction handling, FFI autoload guard) dan terpasang; `phpunit.turso.xml`
  ada, tetapi tanpa `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN` suite kontrak remote
  tidak dijalankan dan tidak diklaim PASS.
- Backup dan restore SQLite ada di [`docs/backup-restore.md`](backup-restore.md).
- Deployment per profil ada di [`docs/deployment/`](deployment/README.md).
