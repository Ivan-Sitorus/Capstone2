<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/architecture.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Optimasi Data Mining MinePOS (Wave 3a)

Dokumen ini punya dua bagian:

1. **Penjelasan sederhana** — untuk pemilik cafe / pembaca non-teknis.
2. **Penjelasan teknis** — file, fungsi, parameter, benchmark, parity, dan rollback.

Semua perubahan di Wave 3a **tidak mengubah hasil bisnis** (angka prakiraan,
klaster, dan pasangan menu tetap sama). Yang berubah adalah cara menjalankan,
menyimpan, dan menampilkan hasilnya.

---

## 1. Penjelasan sederhana

### Masalahnya apa?

Sebelumnya, saat pemilik cafe menekan tombol analisis:

- Sistem menunggu proses selesai hanya **1 detik**, lalu menyerah. Padahal
  perhitungan prakiraan (Prophet) bisa puluhan detik sampai beberapa menit.
- Semua model disimpan bersamaan di memori, sehingga server bisa kehabisan RAM
  ketika menu banyak.
- Setiap kali analisis dijalankan, semua perhitungan diulang dari nol.
- Halaman hasil langsung menampilkan angka teknis (MAE, RMSE, lift, silhouette)
  yang sulit dipahami orang bisnis.

### Apa yang diubah?

1. **Analisis berjalan di latar belakang.** Pemilik cafe menekan tombol, status
   berubah menjadi "Diproses", lalu "Selesai" saat hasil siap. Halaman tidak
   menggantung menunggu 1 detik.
2. **Hasil disimpan sementara selama 1 jam.** Jika data dan pengaturan tidak
   berubah, analisis berikutnya memakai hasil yang sama dalam hitungan detik.
3. **Model diproses satu per satu** lalu dibuang, bukan disimpan semua.
4. **Halaman hasil sekarang ramah bisnis.** Yang tampil lebih dulu:
   - prakiraan penjualan **7 hari** dan **30 hari**,
   - nama kelompok menu (misalnya "Paling Laris"),
   - bahan yang perlu disiapkan,
   - pasangan menu yang sering dibeli bersama,
   - pola hari kerja vs akhir pekan,
   - penjelasan **"Apa artinya?"**, tingkat keyakinan, dan catatan.
5. **Angka teknis tidak dihapus**, hanya dipindah ke tab **"Detail Teknis"**.

### Contoh kalimat yang sekarang muncul

> "Dalam 7 hari ke depan, total penjualan diperkirakan sekitar 420 unit; untuk
> 30 hari sekitar 1.800 unit."

> "Jika pelanggan membeli Kopi Robusta, sekitar 32% juga membeli Roti Bakar."

> "Tingkat keyakinan: Sedang — perkiraan cukup membantu, tetapi tetap
> bandingkan dengan kondisi lapangan."

### Yang perlu diingat

- Angka prakiraan adalah **perkiraan**, bukan jaminan.
- Hari libur, promo, atau cuaca bisa mengubah hasil.
- Analisis memakai data historis pada rentang tanggal yang dipilih.

---

## 2. Penjelasan teknis

### 2.1 Profiling baseline

Alat: `datamining/profile_pipeline.py` (deterministik, tanpa database).

```bash
cd datamining
python profile_pipeline.py --dataset fixture --repeat 3
python profile_pipeline.py --dataset synthetic --days 180 --menus 15 --orders-per-day 20 --repeat 3
python profile_pipeline.py --dataset synthetic --stages --repeat 5
```

Temuan utama:

| Pipeline | Dominasi waktu |
|---|---|
| `prediction` (menu) | **100% Prophet** (`fit` + `predict`) |
| `prediction-bahan-baku` | **100% Prophet** (`fit` + `predict`) |
| `clustering` | KMeans + persiapan data |
| `association` | encoding basket + FP-Growth |

Rincian per model Prophet (180 hari, 15 menu, test 45 baris,
median 5 run, `fixtures/profile_stages.json`):

| Tahap | Median |
|---|---:|
| `fit` pada data train | ~182 ms |
| `predict` test **dengan** interval (lama) | ~90 ms |
| `predict` test **tanpa** interval (baru) | ~42 ms |
| `predict` 2 hari dengan interval (dipertahankan) | ~82 ms |
| `predict` 30 hari tanpa interval (horizon bisnis baru) | ~32 ms |

Artinya: mematikan sampling uncertainty pada test menghemat ~48 ms per model.
Horizon 7/30 hari menambah ~32 ms per model. Pada data produksi, test set
tumbuh mengikuti panjang riwayat (25% dari rentang), sedangkan horizon tetap 30
hari, sehingga penghematan test akan lebih besar daripada biaya horizon.

Benchmark end-to-end terkontrol (modul lama vs baru dimuat di proses yang sama,
dataset sintetis 180 hari × 15 menu, median 2 run bergantian): **5,92 s → 4,76 s
(~1,24x lebih cepat)**, dengan hasil prakiraan titik yang sama.

File mentah `fixtures/profile_before.json` dan `profile_after.json` memakai
fixture kecil 60 hari; angka wall-clock di sana mudah terpengaruh beban CPU dan
biaya horizon 30 hari yang baru. Untuk perbandingan yang adil, gunakan benchmark
terkontrol di atas dan `--stages`.

Micro-benchmark preprocessing (`datamining/test_optimization_parity.py`):

| Kasus | Sebelum | Sesudah | Speedup |
|---|---:|---:|---:|
| Encoding basket asosiasi | ~2.860 ms | ~176 ms | **~16x** |
| Pipeline asosiasi penuh | ~3.440 ms | ~760 ms | **~4,5x** |
| Preprocessing prediksi | ~340 ms | ~71 ms | **~4,7x** |
| Preprocessing bahan baku | ~263 ms | ~55 ms | **~4,8x** |

Angka bervariasi mengikuti beban CPU host; rasio adalah median beberapa run.

### 2.2 Perubahan performa (output dijaga)

| Masalah | Solusi | Bukti |
|---|---|---|
| Prophet menghitung interval test yang tidak pernah dipakai | `evaluate_model()` memakai `_predict_point_forecast()`: set `model.uncertainty_samples = 0` sementara, lalu dikembalikan. Prediksi 2 hari tetap memakai interval. | `test_saving_ms` ~48 ms/model; `test_pipeline_parity` lulus |
| Semua model disimpan | Loop per menu: fit → evaluasi → forecast → `del model`. | Memori puncak = 1 model, bukan N |
| Loop per menu saat melengkapi tanggal & IQR | `_fill_missing_dates()` menerima daftar kolom; `api.run_pipeline()` memakai `_fill_missing_dates` + `_cap_iqr` | preprocess 7,4x |
| Matriks basket padat | `SparseDtype("bool")` sebelum FP-Growth | encoding 19x, hasil sama |
| Query memakai `DATE(created_at)` di WHERE | Range half-open: `created_at >= from` dan `created_at < to+1day` | index `orders(status, created_at)` terpakai |
| Cache hasil | `DataMiningRunner` + `RunDataMiningJob`, key `{type, from, to, fingerprint, code_version}`, TTL 1 jam | `DataminingRunnerTest` |

Catatan indeks: migrasi `orders` sudah memiliki `index(['status', 'created_at'])`
dan `order_items` memiliki index `order_id`/`menu_id`, sehingga tidak perlu
migrasi indeks baru. Query baru memakai kolom `created_at` langsung agar index
tersebut terpakai.

### 2.3 Arsitektur eksekusi

```
Filament action
   └─ DataMiningRunner::dispatch()
        ├─ buat datamining_runs status=running
        ├─ hitung fingerprint (max updated_at + jumlah baris tabel sumber)
        ├─ Cache::get(key)
        │    ├─ hit  → simpan payload ke run, status=completed (tanpa Python)
        │    └─ miss → RunDataMiningJob (queue "datamining")
        │                 └─ POST {DATAMINING_URL}/run (timeout 900 dtk)
        │                      └─ Python update datamining_runs
        │                 └─ Cache::put(payload, 3600 dtk)
        └─ Filament polling tabel & widget selama status=running
```

Konfigurasi (`config/datamining.php`):

| Env | Default | Fungsi |
|---|---|---|
| `DATAMINING_TIMEOUT` | `900` | timeout HTTP/job (bukan 1 detik lagi) |
| `DATAMINING_CACHE_TTL` | `3600` | umur cache payload |
| `DATAMINING_QUEUE` | `datamining` | queue khusus worker |
| `DATAMINING_CODE_VERSION` | `3a` | naikkan jika rumus/pipeline berubah |

Prasyarat background execution: `QUEUE_CONNECTION=database` (atau `redis`) dan
migrasi tabel queue (`jobs`, `job_batches`, `failed_jobs`). Pada `.env.example`
nilai default sudah `database`; jalankan `php artisan migrate` sekali.

Worker tunggal (concurrency 1) di `docker-compose.yml`:

```bash
php artisan queue:work --queue=datamining --tries=1 --timeout=900 --sleep=2
```

Jika `QUEUE_CONNECTION=sync` (mis. test), job tetap dijalankan inline; test
`DataminingRunnerTest` memakai `Queue::fake()`/sync dan tidak butuh worker.

Polling berhenti otomatis ketika tidak ada run berstatus `running`
(`DataminingRunTable`, trait `PollsActiveDataminingRun`).

### 2.4 Cache & fingerprint

Key:

```
datamining:{type}:{date_from}:{date_to}:{fingerprint}:{code_version}
```

Fingerprint: `sha1` dari `max(updated_at)` + jumlah baris tabel sumber:

- menu prediction/clustering/association: `orders`, `order_items`, `menus`;
- bahan baku: `orders`, `order_items`, `menu_ingredients`, `ingredients`.

Jika data berubah, fingerprint berubah → key baru → cache miss otomatis.
Jika rumus berubah, naikkan `DATAMINING_CODE_VERSION`.

Catatan: payload penuh tetap disimpan di `datamining_runs.payload`; cache hanya
menyimpan payload yang sama agar run berikutnya cepat.

### 2.5 Perubahan UI (Filament)

Setiap halaman detail data mining sekarang memakai dua tab:

- **Ringkasan Bisnis** (default):
  - `DataminingBusinessSummaryWidget` — KPI bisnis (7/30 hari, jumlah menu,
    pasangan terkuat, dll).
  - `DataminingBusinessNarrativeWidget` — "Apa artinya?", tingkat keyakinan,
    catatan, dan daftar detail bisnis.
- **Detail Teknis**:
  - seluruh widget lama dipertahankan: MAE/RMSE/MAPE, silhouette, lift/support/
    confidence, elbow, error chart, tabel prediksi, dan preprocessing log.

Sumber ringkasan: `App\Support\DataminingSummary` (DTO bisnis).
Payload dibaca sekali per request lewat `App\Support\DataminingPayload`
(memoization + flush saat request selesai).

### 2.6 Field baru yang aditif

Pipeline prediksi menambah field berikut **tanpa mengubah field lama**:

- `predictions[].forecast_7d`, `predictions[].forecast_30d`;
- `summary_table[].total_forecast_7d`, `summary_table[].total_forecast_30d`;
- `forecast_horizon_days`, `forecast_range_30d`.

`forecast`, `total_forecast`, `forecast_range`, dan `forecast_days=2` tetap
sama seperti sebelumnya.

### 2.7 Parity (hasil sama)

Dataset beku: `datamining/fixtures/parity_orders.csv` dan
`parity_ingredients.csv` (dibuat oleh `make_parity_fixtures.py`).

Golden "sebelum": `datamining/fixtures/golden/*.json` (dibuat sebelum perubahan
oleh `make_parity_golden.py`).

Test: `datamining/test_pipeline_parity.py`

```bash
cd datamining
python -m unittest test_pipeline_parity -v
```

Aturan perbandingan:

- string/integer harus sama persis;
- float dibandingkan dengan toleransi `1e-6`;
- `batas_bawah`/`batas_atas` dilewati karena interval Prophet memakai sampling
  Monte-Carlo (stokastik), bukan nilai bisnis;
- urutan rule asosiasi dinormalisasi karena beberapa rule bisa memiliki `lift`
  yang sama; keanggotaan dan metrik tetap dibandingkan.

Test tambahan: `test_optimization_parity.py` (fungsi lama vs baru),
`test_kmeans_parity.py`, `test_db_portability.py`.

### 2.8 Test yang dijalankan

Python (container `minepos-datamining:latest`):

```bash
python -m unittest test_pipeline_parity -v
python test_optimization_parity.py
python test_kmeans_parity.py
python -m unittest test_db_portability -v
```

PHP (SQLite terisolasi, bukan suite PostgreSQL bersama):

```bash
vendor/bin/phpunit -c phpunit.sqlite.xml --filter="DataminingRunnerTest|DataminingBusinessSummaryWidgetTest|DataminingSummaryTest|DataminingResourceTest|PredictionSummaryWidgetTest|DataMiningPagesSmokeTest"
```

### 2.9 Rollback

1. Kembalikan file pipeline Python:
   `git checkout -- datamining/src/minepos_mining/pipelines/prediction.py datamining/src/minepos_mining/pipelines/prediksibaku.py datamining/src/minepos_mining/api/main.py datamining/src/minepos_mining/pipelines/association.py`
   (atau revert commit Wave 3a).
2. Kembalikan file Laravel:
   `app/Services/DataMiningRunner.php`, `app/Jobs/RunDataMiningJob.php`,
   `app/Services/DataMiningFingerprint.php`, `app/Support/Datamining*.php`,
   widget data mining, resource/view data mining, `config/datamining.php`.
3. Set `DATAMINING_CODE_VERSION` ke nilai baru (mis. `rollback-1`) agar cache
   lama tidak dipakai; atau hapus cache dengan prefix `datamining:`.
4. Matikan worker `datamining` jika ingin kembali ke mode lama.
5. Jalankan ulang test parity Python dan test Filament.

Tidak ada perubahan destruktif pada tabel: `datamining_runs.payload` tetap
kompatibel; field baru hanya aditif dan widget lama tetap membaca field lama.
