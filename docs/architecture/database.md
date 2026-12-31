# Arsitektur database

MinePOS memakai satu keluarga database: **SQLite**. VPS, local, testing, dan
Android memakai file SQLite; Vercel memakai Turso/libSQL remote. Tidak ada
engine database lain yang didukung runtime. Keputusan ini dicatat di
[ADR-0002](../adr/0002-sqlite-turso-family.md).

## 1. Matriks profil

| Profil | `DB_CONNECTION` | Lokasi | Session/cache/queue |
|---|---|---|---|
| `vps` | `sqlite` | `/data/database.sqlite` di volume persisten | database |
| `vercel` | `libsql` | `TURSO_DATABASE_URL` remote | cookie / array / database |
| `android` | `sqlite` | app storage perangkat | database / database / sync |
| local | `sqlite` | `database/database.sqlite` | database |
| testing | `sqlite` | `database/testing.sqlite` atau `:memory:` | array / array / sync |

`config/database.php` hanya mendefinisikan koneksi `sqlite` dan `libsql`.
`App\Support\DbDialect` menerima driver `sqlite`, `libsql`, dan `turso`;
driver lain menghasilkan exception, bukan fallback diam-diam.

## 2. PRAGMA SQLite

| Env | Nilai | Arti |
|---|---|---|
| `DB_FOREIGN_KEYS` | `true` | foreign key aktif |
| `DB_SQLITE_JOURNAL_MODE` | `WAL` | pembaca tidak memblokir penulis |
| `DB_SQLITE_BUSY_TIMEOUT` | `5000` | tunggu 5 detik sebelum `SQLITE_BUSY` |
| `DB_SQLITE_SYNCHRONOUS` | `NORMAL` | kompromi aman untuk WAL |
| `DB_SQLITE_TRANSACTION_MODE` | `IMMEDIATE` | ambil reserved lock di awal transaksi |

Jangan memakai `journal_mode=DELETE` untuk aplikasi normal. Jangan menaruh
file SQLite di NFS/SMB: WAL membutuhkan file locking POSIX yang benar.

## 3. Satu penulis

SQLite hanya punya satu penulis. Aturan operasional:

- Satu instance `app` untuk satu file SQLite; tidak ada replika terhadap file
  yang sama.
- Worker, scheduler, dan web berbagi file yang sama dan diserialkan SQLite.
- Transaksi tulis memakai `IMMEDIATE`; retry hanya untuk `SQLITE_BUSY` lewat
  `App\Support\Database\SqliteRetry`.
- Tidak ada row lock seperti database server. Conditional update, transaksi
  pendek, dan unique index menggantikan `lockForUpdate()`.
- `App\Support\TerminalIdentity` menegakkan satu terminal aktif dengan
  heartbeat/TTL; terminal kedua menerima 409.

Detail keputusan ada di [ADR-0010](../adr/0010-vps-single-writer.md) dan
[`docs/database-portability.md`](../database-portability.md).

## 4. Dialek SQL

`App\Support\DbDialect` adalah satu-satunya tempat fragmen SQL spesifik
engine. Helper yang tersedia:

| Kebutuhan | Helper | Output |
|---|---|---|
| Tanggal | `DbDialect::date($expr)` | `DATE(expr)` |
| Format tanggal | `DbDialect::dateFormat($expr, 'YYYY-MM-DD')` | `strftime('%Y-%m-%d', expr)` |
| Pencarian case-insensitive | `DbDialect::likeInsensitive($column)` | `LOWER(col) LIKE LOWER(?)` |
| JSON bind | `DbDialect::jsonCast($placeholder)` | placeholder apa adanya |
| Cast integer | `DbDialect::integerCast($expr)` | `CAST(expr AS INTEGER)` |
| Foreign key | `disableForeignKeys()` / `enableForeignKeys()` | `PRAGMA foreign_keys = OFF/ON` |

Token nama bulan (`MON`/`MONTH`) tidak didukung `strftime()` dan ditolak
dengan exception; format nama bulan di PHP.

## 5. Migrasi

- Baseline **23 create-only** `2026_06_28_000001`–`000023`, frozen, tanpa
  squash.
- Tiga data migration lama diarsipkan di `database/migrations-archive/` dan
  diganti command idempoten.
- Saat ini ada 6 migrasi additive setelah baseline; total 29 file (23 + 6),
  `check-migrations` exit 0, 0 data-writing, 0 legacy names.
- `create_orders_table` di baseline tidak lagi membuat kolom `receipt_token`;
  additive `2026_12_07_000002` memakai `public_id` `string(36)` nullable (UUID
  v4) untuk 14 tabel bisnis. Tidak ada data-writing migration di
  `database/migrations/`.
- Database existing yang dibuat sebelum batch single-UUID (masih memiliki
  `receipt_token` dan/atau `public_id` ULID) tidak memiliki jalur migrasi data
  atau legacy; reset penuh dengan `migrate:fresh --seed` diperlukan.
- Future schema migration harus additive/non-destruktif. Destructive change
  memerlukan gate dan rollback plan terpisah.
- `migrate:fresh --seed` hanya local/testing/demo. Produksi memakai
  `migrate --force`; rollback data memakai restore backup.

Detail ada di [ADR-0003](../adr/0003-b-clean-23-create-only.md) dan
[`docs/migrations-baseline.md`](../migrations-baseline.md).

## 6. Backup dan retensi

- Backup SQLite file membutuhkan snapshot konsisten (backup API/`VACUUM INTO`
  atau volume snapshot); jangan menyalin file saat transaksi berjalan tanpa
  prosedur.
- Backup terenkripsi disimpan terpisah dari host.
- Retensi: 7 harian + 4 mingguan + 12 bulanan; uji restore wajib.
- Turso memakai mekanisme backup platform; belum diverifikasi live.
- Android memakai backup app storage; jalur upgrade tablet→VPS memakai command
  `offline:export`/`offline:import` (tersedia di repo; Manifest/JSONL
  memvalidasi `public_id` UUID) dan UI-nya dipotong.

Detail ada di [`docs/backup-restore.md`](../backup-restore.md) dan
[ADR-0012](../adr/0012-retention.md).

## 7. Test database

| Target | Config | Status |
|---|---|---|
| SQLite file | `phpunit.xml` | default PR |
| SQLite memory | `phpunit.memory.xml` | PR PHP 8.4; testsuite Unit + Feature yang sama |
| Turso/libSQL | `phpunit.turso.xml` | nightly/manual; driver vendor + patch terpasang; butuh secret Turso; belum ada bukti PASS kontrak remote |
| Android SQLite | test SQLite yang sama | release APK terverifikasi; status **WAIVED — testing only** |

Migrasi diuji sebagai 29 total = 23 create-only + 6 additive. Test harus menolak
data-writing migration, schema drift, dan driver di luar keluarga SQLite.

## 8. Siklus status order, draft, dan submitted

`orders.status` disimpan sebagai string dan dipetakan oleh
`App\Enums\OrderStatus`: `draft`, `submitted`, `pending`, `processing`,
`completed`, `cancelled`, `unpaid`. Tidak ada migrasi tambahan untuk `draft`
atau `submitted`; kolom status yang sudah ada menerima nilai baru.

- **Draft dibuat saat checkout pelanggan.** `POST /api/pesanan` membuat order
  QR berstatus `draft` beserta item dan reservasi stok (TTL default 30 menit)
  dalam satu transaksi. Checkout ulang oleh sesi yang sama melepas reservasi
  dan menghapus draft sebelumnya di transaksi yang sama; order yang sudah
  terkonfirmasi tidak disentuh.
- **Konfirmasi metode bayar dan deferred QRIS.** `ChooseCash` dan `ChooseQris`
  (lewat `OrderPaymentChoice`) memindahkan `draft → submitted` secara
  conditional (`WHERE status = draft`); hanya satu konfirmasi bersamaan yang
  menang dan pemilihan tunai menetapkan kode order unik. Untuk QRIS dengan
  `qrisProofEnabled=true`, `Payment/Choose` tidak memanggil `qris-init` dan
  order tetap `draft` (`payment_method = null`) sampai pelanggan mengunggah
  bukti atau memilih **Lewati unggah bukti**. Unggah bukti Draft adalah
  upload-and-submit atomik (`WHERE status = draft AND payment_method IS NULL`):
  `draft → submitted`, `payment_method = qris`, `qris_status = proof_submitted`,
  `payment_proof = path`, `rejection_note = null`, `qris_note = null`,
  `qris_resubmit_attempts = 0`, dan `updated_at = now()` (mereset TTL
  acceptance). Skip Draft memakai `qris-init` (`draft → submitted`,
  `payment_method = qris`, `qris_status = null`, tanpa proof). Konfirmasi Draft
  bersamaan tetap hanya menghasilkan satu pemenang; transisi sah dari draft
  hanya `submitted` atau `cancelled` (`OrderStateMachine`). Unggah ulang
  Submitted/Pending tidak memperpanjang TTL dan dibatasi 3 attempts.
- **Penerimaan kasir.** Pesanan `submitted` menunggu diterima kasir dalam
  `limits.customer_acceptance_ttl_minutes` (default 15 menit,
  `LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES`). Tunai diterima lewat
  `acceptSubmitted` (`submitted → pending`; hanya tunai, QRIS ditolak); QRIS
  diterima lewat endpoint `acceptQris` (`submitted`/`pending` → `pending` dengan
  `qris_status = accepted`). `startProcessing` memindahkan `pending →
  processing` (QRIS wajib `accepted`), lalu `processing → completed`;
  `unpaid → completed|cancelled`, dan pembatalan tersedia dari
  `draft`/`submitted`/`pending`/`processing`.
- **Submitted kedaluwarsa.** Submitted yang melewati TTL tidak dapat diterima
  meski reaper belum berjalan. `SubmittedOrderReaper` membatalkannya dengan
  catatan `Tidak diterima kasir (kedaluwarsa)` dan melepas reservasi aktifnya.
  Reaper berjalan oportunistik saat order dibuat, pembacaan ketersediaan menu,
  serta sekali per GET terautentikasi kasir lewat middleware
  `TrackCashierHistory` (`1af814f9`; `kasir.order.create` dikecualikan karena
  sudah lewat jalur menu), dan lewat command terjadwal
  `stock:release-expired-reservations`.
- **Draft tidak pernah terlihat.** Draft dikecualikan dari riwayat pelanggan,
  daftar/query kasir dan aktif, dashboard, widget, laporan export (Penjualan
  dan Pendapatan & Laba), resource Filament, dan daftar piutang. Form unggah
  QRIS dan halaman pesanan untuk draft mengarahkan pemilik ke halaman pilih
  pembayaran; publik yang membuka `/pesanan/{order}` untuk draft mendapat 404.
  Submitted tampil di riwayat pelanggan dan daftar aktif/hitungan pending
  kasir, tetapi belum dihitung sebagai pendapatan dashboard dan dikecualikan
  dari export Penjualan/Pendapatan & Laba sampai diterima kasir.
- **Halaman pesanan/struk terpadu dan riwayat.** Tunai dan QRIS memakai satu
  route publik `/pesanan/{order}` (`order.show`, `ReceiptController::show`,
  `Receipt/Show`) yang di-resolve dari `public_id` UUID v4 36 karakter;
  halaman status lama `/pelanggan/pesanan/{order}/status` dan `QrisStatus`
  sudah dihapus. Payload memuat data struk/status termasuk `qris_status` dan
  `rejection_note`, `receiptUrl`, dan `isOwner`; `receipt_token` dan
  `receipt_footer` sudah dihapus dari skema/kontrak. Riwayat memakai filter
  status server-side (`all|pending|processing|completed`; `pending` =
  `submitted` + `pending`; draft dikecualikan; 10 baris/halaman; query string
  dipertahankan) dan membawa `receipt_url` dari accessor `Order::receipt_url`
  (`/pesanan/{public_id}`). Tidak ada perubahan skema atau migrasi untuk batch
  UI/filter ini; perubahan skema berasal dari penghapusan `receipt_token` dan
  panjang `public_id` UUID 36 di migrasi create-only/additive yang sudah ada,
  sehingga database existing perlu reset penuh.
- **Identitas sesi pelanggan (tanpa perubahan skema).** Identitas kanonik
  (nama/phone, `customer_discount_access`, meja) berada di Laravel session,
  bukan tabel baru; `POST /pelanggan/identitas` memvalidasi phone 10–15 digit
  (`CustomerSession::isValidPhone()`, trim) dan `hasIdentity()` mensyaratkan
  nama + phone valid; sesi legacy phone invalid dirender Identity dan dapat
  diperbaiki. Aturan checkout: bila `hasIdentity()` true, `customer_name`/`phone`
  **selalu** dari server (payload diabaikan) dan `has_discount_access` payload
  ditimpa hanya bila `discountAccess() !== null` (eksplisit false
  dipertahankan); identity ada tetapi discount null → payload discount fallback
  dan di-bind; tanpa identity server → payload identity/discount dipakai dan
  di-bind. Riwayat memakai phone server valid plus `rememberedOrderIds`
  fallback (`where phone` + `orWhereIn id`; phone null/invalid hanya remembered
  IDs), `?phone=` diabaikan; draft tetap dikecualikan.
  `sessionStorage.minepos_customer` hanya cache/prefill. Tidak ada migrasi
  tambahan untuk batch ini (tetap 29).
- **Reaping.** `DraftOrderReaper` menghapus draft yang usianya melewati TTL
  reservasi + 5 menit dan lebih dulu melepas reservasi aktifnya. Kedua reaper
  berjalan oportunistik dari pembuatan order dan pembacaan ketersediaan menu;
  `SubmittedOrderReaper` juga berjalan sekali per GET terautentikasi kasir lewat
  middleware `TrackCashierHistory` (`1af814f9`; `kasir.order.create`
  dikecualikan karena sudah lewat jalur menu), dan keduanya dari command
  terjadwal `stock:release-expired-reservations`. Order yang sudah
  diterima/diproses tidak disentuh.

## 9. Gap yang diketahui

- Driver Turso/libSQL di-vendor + patch (CharBox, predikat UTF-8, JSON
  decode, transaction handling, FFI autoload guard) dan terpasang;
  `phpunit.turso.xml` ada di repo. Tanpa `TURSO_DATABASE_URL`/`TURSO_AUTH_TOKEN`
  suite kontrak remote tidak dijalankan dan tidak diklaim PASS; smoke Turso
  Vercel Hobby bukan bukti kontrak penuh.
- Disk S3/R2 (`media-s3`/`private-s3`/`exports-s3`) sudah dipetakan di
  `config/filesystems.php`, tetapi kredensial bucket belum dikonfigurasi dan
  diverifikasi di Vercel; tanpa kredensial upload gagal (RK-08). Profil Vercel
  **WAIVED — Hobby smoke only**. Export streaming tidak menulis file.
- SQLite tidak terenkripsi. Enkripsi volume/host dan backup adalah kontrol
  pengganti; jangan mengklaim database terenkripsi.
- Backup/restore drill VPS belum dijalankan; status **UNVERIFIED LIVE**.
- Bukti latency Turso dari jaringan nyata ada (p99 11,49 s P6-06; read load p99
  5,05 s P10-03) tetapi tanpa SLA tail latency; transaksi tulis >~5 s dapat
  di-rollback paksa oleh Turso (RK-01).
- `db:doctor` memeriksa kesehatan lokal, bukan menggantikan load test.

## 10. Verifikasi

```bash
php artisan db:doctor
touch database/testing.sqlite
php artisan test
vendor/bin/phpunit -c phpunit.memory.xml
vendor/bin/phpunit -c phpunit.turso.xml   # driver terpasang; butuh secret Turso; tanpa secret bukan PASS
```

## 11. Referensi

- [`docs/database-portability.md`](../database-portability.md)
- [`docs/migrations-baseline.md`](../migrations-baseline.md)
- [`docs/backup-restore.md`](../backup-restore.md)
- [`docs/architecture/profiles.md`](profiles.md)
