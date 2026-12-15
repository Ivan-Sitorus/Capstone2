# Runbook limit dan degradasi

Dokumen ini dipakai saat kuota database, durasi request, queue, atau resource
host mendekati batas. Prinsip: **Prevent → Detect → Degrade → Recover**.
Perintah dijalankan dari root repo. Alert, health, backup age, dan insiden
operasional ada di [`operations/runbook.md`](operations/runbook.md).

Batas query ada di `config/limits.php`; mode degradasi dibaca
`App\Support\LimitGuard`. `LIMIT_MODE` eksplisit selalu menang atas persentase.

## 1. Mode dan ambang

| Mode | Ambang default | Perilaku |
|---|---|---|
| `NORMAL` | < 70% | semua fitur sesuai capability profil |
| `CONSERVE` | ≥ 70% | dashboard dari cache; export/mining berat ditahan/ditunda |
| `READ_ONLY` | ≥ 90% | tulis ditolak `503` + `Retry-After`; baca tetap |
| `MAINTENANCE` | ≥ 100% | `503` + `Retry-After`; job ditahan, tidak dihapus |

```dotenv
LIMIT_MODE=                 # kosong = otomatis dari persentase
LIMIT_RU_PERCENT=0          # diisi monitoring kuota database (0 = belum ada data)
LIMIT_CONSERVE_RU_PERCENT=70
LIMIT_READ_ONLY_RU_PERCENT=90
LIMIT_MAINTENANCE_RU_PERCENT=100
```

`LIMIT_RU_PERCENT` adalah persentase anggaran database dari monitoring. Di
VPS/SQLite biarkan `0` kecuali operator mengisi dari monitoring disk/resource.
Di Vercel/Turso isi dari kuota plan. Nama env dipertahankan untuk kompatibilitas
kode; artinya bukan engine tertentu.

Cek mode:

```bash
php artisan tinker --execute="echo App\\Support\\LimitGuard::mode();"
php artisan tinker --execute="echo App\\Support\\LimitGuard::label();"
```

## 2. Tindakan per mode

### `CONSERVE`

1. Set `LIMIT_MODE=CONSERVE` atau isi `LIMIT_RU_PERCENT` sesuai monitoring.
2. Matikan data mining berat: `FEATURE_DATAMINING=false` bila perlu; hentikan
   run baru.
3. Tunda export besar; export berjalan sinkron di request sehingga request baru
   langsung ditolak/ditunda, bukan menunggu queue.
4. Pastikan dashboard memakai cache dan query bertanggal terbatas.
5. Cari query > `LIMIT_MAX_QUERY_SECONDS` (default 5 detik).

### `READ_ONLY`

1. Set `LIMIT_MODE=READ_ONLY` sebelum kuota habis.
2. Umumkan mode baca-saja; transaksi baru ditahan, bukan dihapus.
3. Pastikan halaman maintenance/penolakan tulis tampil untuk HTML dan JSON.
4. Jangan flush cache; cache adalah jalur baca murah.

### `MAINTENANCE`

1. Set `LIMIT_MODE=MAINTENANCE`.
2. Pastikan `503` + `Retry-After`; job tetap di tabel `jobs`.
3. Tunggu reset kuota, upgrade plan, atau pindahkan beban ke profile lain.
4. Setelah pulih, ikuti §7.

## 3. VPS: SQLite dan disk

Gejala: `database is locked`, request menggantung, disk penuh, queue backlog.

```bash
docker compose -f docker-compose.vps.yml ps
docker compose -f docker-compose.vps.yml logs --tail=200 app worker scheduler
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan db:doctor
docker compose -f docker-compose.vps.yml exec -u www-data app php artisan queue:monitor default --max=100
df -h
```

- `database is locked` biasanya berarti ada writer kedua, transaksi panjang,
  atau file DB di NFS/SMB. Pastikan hanya satu `app` dan satu file SQLite.
- Jangan menambah replika `app`; SQLite satu writer.
- Disk > 80%: hapus export kedaluwarsa (`exports:cleanup`), prune run mining
  (`datamining:prune`), prune data operasional (`ops:prune`), prune bukti QRIS
  (`qris:prune`), dan arsipkan backup lama. Jangan hapus database.
- Queue macet: pastikan `worker`, `mining-worker`, dan `scheduler` berjalan;
  cek `failed_jobs`; restart worker dengan `php artisan queue:restart`.
- Export sinkron tidak memakai worker; batas 100.000 baris dan 3 ekspor/menit
  per admin ada di `config/exports.php`. Mining web juga sinkron, tanpa job.

Alert terkait: `MineposDiskSpaceLow/Critical`, `MineposSqliteWalLarge/Critical`,
`MineposSqliteBusySpike`, `MineposSqliteErrors`,
`MineposQueueBacklogHigh/Critical`. Aksi per alert ada di
[`operations/runbook.md#alert-dan-aksi`](operations/runbook.md#alert-dan-aksi).

## 4. Vercel: Turso dan durasi

Status Vercel **WAIVED — Hobby smoke only**; produksi belum disetujui.

- Kuota Turso (storage/reads/writes) dipantau; isi `LIMIT_RU_PERCENT` dari
  dashboard. Smoke Hobby berjalan, tetapi angka kuota live belum dipantau.
- Turso lambat/timeout: kurangi concurrency, persempit rentang tanggal,
  pastikan query memakai index, dan jangan retry agresif.
- Durasi function: `vercel.queue=false` dan `vercel.scheduler=false`; export
  dan mining berjalan **sinkron** di request (batas platform 300 s) dan tidak
  ada worker/daemon yang menampung job. Run yang melewati timeout dicatat
  `failed`, bukan pending.
- Scheduler jobs (`exports:cleanup`, `datamining:prune`, `ops:prune`,
  `qris:prune`, `backup:verify`) tidak berjalan di Vercel (RK-07); stale export
  dan mining row disapu oportunistik dari request path.
- Cold start: jangan menyimpan state di filesystem container; session cookie,
  cache array, data di Turso/S3 (bucket butuh kredensial).
- Hobby non-komersial; produksi membutuhkan Pro, kredensial S3/R2, cron
  eksternal/worker, dan drill failover/PITR.

## 5. Android: storage dan crash

- Tidak ada queue/scheduler/FastAPI. Job panjang harus ditolak atau dijalankan
  sinkron dengan batas waktu.
- Storage penuh: prune backup/export lama, cek `VACUUM`/file WAL, dan pastikan
  file backup dipindahkan ke PC.
- Setelah crash: jalankan `PRAGMA integrity_check`; bila gagal, restore backup
  terenkripsi terakhir. Jangan lanjut transaksi di database korup.
- Jangan mengandalkan background job Android untuk backup; backup manual.

## 6. Queue backlog

```bash
php artisan queue:monitor default --max=100
php artisan tinker --execute="echo DB::table('jobs')->count();"
php artisan tinker --execute="echo DB::table('failed_jobs')->count();"
```

1. Pastikan worker yang benar-benar berjalan (VPS container; Vercel
   `queue=false`; Android tidak ada).
2. Export dan mining tidak menambah job queue (keduanya sinkron); queue default
   tetap dipakai untuk notifikasi yang membutuhkan worker di VPS.
3. Job gagal: periksa `failed_jobs`, simpan exception, perbaiki penyebab, lalu
   retry satu per satu (`queue:retry <id>`). `queue:retry all` hanya setelah
   penyebab pasti dan tidak saat `MAINTENANCE`.
4. Job tidak relevan boleh di-flush setelah bukti disimpan; jangan
   `queue:flush` sebagai respons pertama.
5. Jangan `migrate:fresh` atau menghapus tabel `jobs` untuk “membersihkan”.

Ambang alert: backlog > 100 (warning), > 500 (critical); failed jobs > 0
(warning), > 10 (critical). Detail:
[`operations/runbook.md#queue-dan-failed-jobs`](operations/runbook.md#queue-dan-failed-jobs).

## 7. Recovery

1. Kembalikan `LIMIT_MODE` ke `NORMAL` atau kosongkan.
2. Cek database: `php artisan migrate:status` dan `php artisan db:doctor`.
3. `php artisan queue:restart`, lalu proses job tertunda.
4. Verifikasi jumlah order, stok, pembayaran, dan satu run data mining.
5. `curl -fsS https://<domain>/up`.
6. Catat insiden: waktu mulai/pulih, mode, penyebab, kuota/resource, job
   tertunda, dan tindakan pencegahan.

## 8. Guard di kode

| Alias/helper | Perilaku |
|---|---|
| `feature:<flag>` | `Feature::enabled()` false → 404 |
| `system.writable` | `LimitGuard::allowsWrites()` false → 503 + `Retry-After` |
| `QueryGuard::assertDateRange()` | rentang melebihi limit → 422 (JSON) / field error (Livewire) |
| `LimitGuard::allowsHeavyAnalytics()` | membatasi export/mining berat di luar `NORMAL` |

Verifikasi wiring:

```bash
php artisan route:list --except-vendor -v | grep -E 'EnsureSystemWritable|EnsureFeatureEnabled'
php artisan tinker --execute="dump([App\\Support\\LimitGuard::mode(), App\\Support\\LimitGuard::allowsWrites(), App\\Support\\LimitGuard::allowsHeavyAnalytics()]);"
docker compose -f docker-compose.vps.yml exec -T app php artisan test --filter=GuardIntegrationTest
```

Test terkait: `tests/Feature/GuardIntegrationTest.php`,
`tests/Feature/Admin/ExportReportsTest.php`,
`tests/Feature/DataminingRunnerTest.php`.

## 9. Batasan

- Angka 70/90/100 adalah default awal, bukan hasil benchmark final.
- `LIMIT_RU_PERCENT` hanya berguna bila monitoring benar-benar mengisinya.
- Baseline monitoring P5-07 baru berupa konfigurasi statis; Prometheus,
  collector, dan alert delivery belum dijalankan di VPS live.
- Vercel/Turso belum live; semua langkah Vercel adalah target.
- Jangan mengklaim mode degradasi sudah diuji di produksi.
