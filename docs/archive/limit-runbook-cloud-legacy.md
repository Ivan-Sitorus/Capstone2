<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/limit-runbook.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Runbook Limit TiDB + Vercel

Dokumen ini dipakai saat pemakaian Request Unit (RU), koneksi, durasi
function, atau queue mendekati batas. Prinsip: **Prevent → Detect → Degrade →
Recover**. Semua perintah dijalankan dari root repo.

Referensi batas: plan bagian 19 dan `docs/deployment/tidb-vercel.md`.

## 1. Ambang dan mode

| RU bulanan | Ambang | Mode | Perilaku aplikasi |
|---|---|---|---|
| < 70% | < 35 juta RU | `NORMAL` | Semua fitur |
| ≥ 70% | 35 juta RU | `CONSERVE` | Dashboard dari cache; data mining berat mati; export masuk queue; banner aktif |
| ≥ 90% | 45 juta RU | `READ_ONLY` | Baca dari cache; tulis ditolak dengan pesan; POS menampilkan maintenance |
| ≥ 100% | 50 juta RU | `MAINTENANCE` | 503 + `Retry-After`; job ditahan; tidak ada data hilang |

Alert monitoring: **70%**, **85%** (42,5 juta), **95%** (47,5 juta).
Angka ambang mode dibaca dari `config/limits.php`:

```dotenv
LIMIT_MODE=                 # kosong = otomatis dari RU
LIMIT_RU_PERCENT=0          # diisi health check/monitoring
LIMIT_CONSERVE_RU_PERCENT=70
LIMIT_READ_ONLY_RU_PERCENT=90
LIMIT_MAINTENANCE_RU_PERCENT=100
```

`LIMIT_MODE` (mis. `CONSERVE`) selalu menang atas persentase. Setelah
mengubah `.env` di server/Vercel, jalankan `php artisan config:clear`
(config Vercel di-cache saat build, jadi ubah variable project lalu redeploy).

Verifikasi mode yang sedang aktif:

```bash
php artisan tinker --execute="echo App\\Support\\LimitGuard::mode();"
php artisan tinker --execute="echo App\\Support\\LimitGuard::label();"
```

## 2. Tindakan per ambang

### 70% — `CONSERVE`

1. Set `LIMIT_MODE=CONSERVE` (atau isi `LIMIT_RU_PERCENT=70`).
2. Matikan data mining berat / Prophet: `FEATURE_PYTHON_PROPHET=false` bila
   tidak dibutuhkan; jalankan data mining lewat queue.
3. Pastikan dashboard memakai cache (`CACHE_STORE=database` atau Redis),
   bukan query raw berulang.
4. Cek query lambat > 2 detik dan query tanpa filter tanggal.

### 85% — tetap `CONSERVE`, eskalasi

1. Beri tahu pemilik; siapkan opsi upgrade/spending limit.
2. Kurangi frekuensi export dan job nightly non-esensial.
3. Audit endpoint dengan RU tertinggi (dashboard, laporan, data mining).
4. Siapkan fallback PostgreSQL/Neon/Supabase bila tren bulanan melewati 100%.

### 95% — siap `READ_ONLY`

1. Set `LIMIT_MODE=READ_ONLY` sebelum kuota habis.
2. Umumkan mode baca-saja ke kasir; transaksi baru ditahan, bukan dihapus.
3. Pastikan halaman maintenance tampil dan pesan penolakan tulis jelas.
4. Jangan flush cache; cache adalah satu-satunya jalur baca yang murah.

### 100% — `MAINTENANCE`

1. Set `LIMIT_MODE=MAINTENANCE`.
2. Pastikan respons 503 + `Retry-After` dan job tetap di tabel `jobs`
   (tidak hilang, tidak diproses berulang).
3. Tunggu reset kuota, upgrade plan, atau pindah koneksi ke PostgreSQL.
4. Setelah pulih, ikuti bagian 7 (recovery).

## 3. Koneksi penuh (`Connection limit exceeded`)

Gejala: error koneksi baru, request menggantung, log `too many connections`.

1. Cek jumlah koneksi aktif di dashboard TiDB.
2. Turunkan concurrency worker/function; jangan menambah retry agresif.
3. Pastikan `PDO::ATTR_PERSISTENT` mati dan queue worker memakai
   `--max-time=1500` (recycle sebelum batas umur koneksi 30 menit).
4. Cari kebocoran: job tanpa `finally`, transaksi tanpa commit/rollback,
   koneksi yang dipegang selama panggilan HTTP ke layanan data mining.
5. Bila perlu restart worker queue (bukan database) dan pantau 5 menit.

```bash
php artisan queue:restart
php artisan queue:monitor datamining:10,default:100
```

Retry/backoff hanya untuk error koneksi sementara. Setelah N kegagalan,
sajikan data cache/503 — jangan 500 mentah.

## 4. Vercel function timeout

Gejala: `FUNCTION_INVOCATION_TIMEOUT`, 504, respons terpotong.

1. Pindahkan pekerjaan > 5 detik ke queue/daemon; function hanya menerima
   permintaan dan mengembalikan `202`.
2. Persempit rentang tanggal sesuai `config/limits.php` (dashboard 30 hari,
   laporan 366 hari, forecast 90 hari).
3. Pecah export per bulan/chunk; jangan memuat 100 ribu baris di memori
   function.
4. Pastikan job idempoten supaya retry tidak menggandakan order/export.
5. Jika tetap timeout, naikkan plan Vercel atau pindahkan worker ke host
   eksternal (VPS/Fly/Railway) dengan `QUEUE_CONNECTION=database`.

## 5. Queue backlog

Gejala: `jobs`/`failed_jobs` naik, run data mining tetap `pending`.

1. Cek jumlah job dan umur job tertua:

```bash
php artisan queue:monitor datamining:10,default:100
php artisan tinker --execute="echo DB::table('jobs')->count();"
php artisan tinker --execute="echo DB::table('failed_jobs')->count();"
```

2. Pastikan ada worker yang benar-benar berjalan (Vercel butuh
   daemon/background service; tanpa itu job tidak pernah diproses).
3. Naikkan worker hanya untuk queue ringan; queue `datamining` tetap
   concurrency 1 agar Prophet tidak menghabiskan RAM.
4. Job gagal: periksa `failed_jobs`, perbaiki penyebab, lalu
   `php artisan queue:retry all`. Jangan retry massal saat `MAINTENANCE`.
5. Job yang tidak lagi relevan boleh di-flush setelah bukti disimpan.

## 6. Maintenance dan komunikasi

- `MAINTENANCE` hanya untuk profil Vercel/TiDB; PostgreSQL LAN tetap lokal.
- Tulis status + estimasi pemulihan di banner admin dan halaman customer.
- Jangan menghapus data, jangan `migrate:fresh`, jangan `Cache::flush()`.
- Tahan job (jangan jalankan worker) sampai koneksi/kuota pulih.

## 7. Recovery

Urutan pemulihan:

1. Kembalikan `LIMIT_MODE` ke `NORMAL` (atau kosongkan agar otomatis).
2. Cek koneksi database dan migrasi: `php artisan migrate:status`.
3. Jalankan `php artisan queue:restart`, lalu proses job tertunda.
4. Verifikasi data: jumlah order, stok, pembayaran, dan satu run data mining.
5. Jalankan cek aplikasi: `curl -fsS https://<domain>/up`.
6. Catat insiden: waktu mulai/pulih, mode, penyebab, RU terpakai, job
   tertunda, dan tindakan pencegahan.

## 8. Bukti dan perintah pemeriksaan

```bash
# Konfigurasi limit terbaca
php artisan tinker --execute="dump(config('limits'));"

# Mode dan izin
php artisan tinker --execute="dump([App\\Support\\LimitGuard::mode(), App\\Support\\LimitGuard::allowsWrites(), App\\Support\\LimitGuard::allowsHeavyAnalytics()]);"

# Feature flag aktif
php artisan tinker --execute="dump(App\\Support\\Feature::all());"

# Kesehatan web + data mining
curl -fsS https://<domain>/up
curl -fsS http://<datamining-host>:8001/health

# Antrean
php artisan queue:monitor datamining:10,default:100

# Log query lambat (jika terpasang)
grep -i "slow" storage/logs/laravel.log | tail -50
```

Simpan output sebagai bukti di laporan insiden. Tanpa bukti, insiden dianggap
belum ditangani.

## 9. Integrasi guard di kode

Guard tidak lagi hanya berupa helper; sejak integrasi ini ia dipakai di route,
Filament action, dan job. Semua default tetap aktif sehingga lingkungan normal
tidak berubah perilaku.

### 9.1 Middleware

| Alias | Kelas | Perilaku |
|---|---|---|
| `feature:<flag>` | `App\Http\Middleware\EnsureFeatureEnabled` | `Feature::enabled($flag)` false -> 404 (route dipotong tidak membocorkan keberadaan) |
| `system.writable` | `App\Http\Middleware\EnsureSystemWritable` | `LimitGuard::allowsWrites()` false -> 503 + `Retry-After: 60`; JSON `{message}` untuk permintaan JSON, halaman error Inertia untuk HTML |

`EnsureSystemWritable` hanya memeriksa `POST/PUT/PATCH/DELETE`. `GET/HEAD`
tetap jalan agar halaman baca dan cache masih bisa dipakai. Route autentikasi
(`kasir.login.attempt`, `customer.login.attempt`, `logout`) tidak dipasangi
middleware ini dan tetap dikecualikan sebagai pengaman tambahan.

Halaman error Inertia menyalin header `Retry-After` (serta `Cache-Control` dan
`Pragma`) dari exception aslinya, jadi browser/proxy tetap tahu kapan boleh
mencoba lagi.

### 9.2 Titik pasang

| Area | Route/aksi | Middleware / guard |
|---|---|---|
| Web pelanggan | `/pelanggan/*` | `feature:customer_web` |
| Pesanan pelanggan | `POST /api/pesanan`, `POST /api/pesanan/{order}/pay/*` | `system.writable` |
| Bukti QRIS pelanggan | `GET /pelanggan/pesanan/{order}/payment/qris`, `POST /api/pesanan/{order}/qris-proof` | `feature:qris_proof`, `system.writable` |
| Pesanan kasir | `POST /kasir/pesanan-baru`, `PATCH .../status`, `.../cancel`, `.../konfirmasi-*` | `system.writable` |
| Piutang kasir | `POST /kasir/piutang/{order}/pembayaran` | `system.writable` |
| Bukti QRIS kasir | `GET .../qris/proof`, `POST .../qris/reject` | `feature:qris_proof`, `system.writable` |
| Terima QRIS | `POST .../qris/accept` | `system.writable`; penerimaan bukti ditolak 404 di controller bila `qris_proof` mati, penerimaan tanpa bukti tetap hidup agar QRIS tidak ikut mati |
| Struk/WhatsApp | `GET /struk-pesanan/{token}`, `POST .../whatsapp-link` | `feature:receipt_whatsapp` |
| Filament data mining | 5 resource analitik | `canViewAny()` membaca `datamining`; prediksi juga `prophet` |
| Trigger data mining | `DataMiningRunner::assertAllowed()` + `RunDataMiningJob::handle()` | flag, mode, dan batas rentang divalidasi ulang sebelum pipeline Python dipanggil |
| Piutang/penyesuaian stok Filament | Buat piutang, catat/void pembayaran, buat penyesuaian stok | tombol disembunyikan dan aksi ditolak saat `LimitGuard::allowsWrites()` false |

### 9.3 QueryGuard dan LimitGuard

| Call site | Batas |
|---|---|
| `ExportReports::download()` dan `GenerateReportExportJob` | `limits.report_max_days` (default 366) lewat `QueryGuard::assertDateRange()` |
| `CustomerOrderController::history()` (`from`/`to` opsional) | `limits.customer_history_max_days` (default 90) |
| `DataMiningRunner` tipe forecast (`prediction`, `prediction-bahan-baku`) | `limits.datamining_forecast_max_days` (default 90) |
| `DataMiningRunner` tipe training (`clustering`, `clustering-bahan-baku`, `association`) | `limits.datamining_training_max_days` (default 365) |
| Export berat | `LimitGuard::allowsHeavyAnalytics()`; pada `CONSERVE`/`READ_ONLY`/`MAINTENANCE` ekspor ditunda dengan notifikasi dan tidak dijalankan inline |
| Data mining berat | `LimitGuard::allowsHeavyAnalytics()`; di luar `NORMAL` trigger ditolak dengan pesan mode |

Bila `QueryGuard` menolak rentang dari request JSON hasilnya **422**; dari
halaman Livewire/Filament error ditampilkan sebagai validasi field.

### 9.4 Verifikasi cepat

```bash
php artisan route:list --except-vendor -v | grep -E 'EnsureSystemWritable|EnsureFeatureEnabled'
php artisan tinker --execute="dump(App\\Support\\LimitGuard::allowsWrites());"
docker compose exec -T app php artisan test --filter=GuardIntegrationTest
```

Test bukti integrasi ada di `tests/Feature/GuardIntegrationTest.php`,
`tests/Feature/Admin/ExportReportsTest.php`, dan
`tests/Feature/DataminingRunnerTest.php`.
