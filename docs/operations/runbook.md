# Runbook observability dan insiden operasional

Status: **DRAFT — RUNBOOK STATIS, UNVERIFIED LIVE.**
Owner: DevOps + Tech Writer. Last verified: 2026-12-07.

Runbook ini adalah jalur cepat operator untuk profil `vps` (SQLite). Ia
merangkum health check, log, alert, umur backup, WAL/disk, queue, failed jobs,
dan insiden operasional. Langkah rinci per alert tetap ada di
[`docker/monitoring/RUNBOOK.md`](../../docker/monitoring/RUNBOOK.md); aturan dan
ambang ada di [`docker/monitoring/alerts.yml`](../../docker/monitoring/alerts.yml).

**Bukan klaim live.** Baseline monitoring belum dijalankan di VPS, belum ada
Alertmanager/receiver, dan belum ada drill restore/rollback. Profil `vercel`
dan `android` **BLOCKED**; langkah profil tersebut tidak boleh dipakai sebagai
klaim PASS.

Perintah dijalankan dari host VPS pada checkout aplikasi (contoh
`/opt/minepos`; sesuaikan dengan lokasi sebenarnya):

```bash
cd /opt/minepos
COMPOSE="docker compose -f docker-compose.vps.yml"
```

## 1. Aturan dasar

1. **Baca dulu, ubah kemudian.** Kumpulkan log, output `db:doctor`, dan
   timeline sebelum restart/restore.
2. **Jangan hapus atau edit** `/data/database.sqlite`, `-wal`, atau `-shm`
   dengan tangan. WAL yang hilang dapat membuang transaksi yang sudah commit.
3. **Jangan** menjalankan `migrate:fresh`, `db:wipe`, `queue:flush`, atau
   menghapus volume untuk "membersihkan" insiden.
4. **Jangan** menyalin database live dengan `cp`; pakai
   `scripts/backup-sqlite.sh` (`VACUUM INTO`/`.backup`).
5. **Jangan** menulis secret, token, password, atau PII ke tiket/chat/log
   insiden. Redaksi sebelum melampirkan bukti.
6. Catat semua waktu dalam **UTC dan Asia/Jakarta**.
7. Untuk insiden keamanan, gunakan
   [`../security/incident-response.md`](../security/incident-response.md).
   Runbook ini hanya untuk operasi: availability, kapasitas, queue, backup,
   deploy/rollback, dan korupsi data.

## 2. Health

<a id="health"></a>

### 2.1 Sinyal health

| Sinyal | Perintah | Arti |
|---|---|---|
| HTTP health | `curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/up` | `200` hanya berarti PHP/NGINX melayani request |
| Container | `$COMPOSE ps` | Status dan healthcheck tiap service |
| Profil | `$COMPOSE exec -u www-data app php artisan profile:check` | `APP_PROFILE`, capability, storage, queue/session |
| SQLite | `$COMPOSE exec -u www-data app php artisan db:doctor` | FK, journal, busy timeout, synchronous, integritas, WAL |
| Migrasi | `$COMPOSE exec -u www-data app php artisan migrate:status` | Skema dan migrasi yang sudah berjalan |
| Data mining | `$COMPOSE --profile mining exec datamining python -c "import urllib.request; print(urllib.request.urlopen('http://127.0.0.1:8001/health').status)"` | Hanya bila profile `mining` aktif |

`/up` **bukan** bukti database sehat. `db:doctor` dan `migrate:status` adalah
pemeriksaan database minimum.

### 2.2 `/up` gagal (`MineposHealthEndpointDown`)

1. Cek dari loopback untuk melewati TLS proxy:

   ```bash
   curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/up
   ```

2. Cek status service dan log 15 menit terakhir:

   ```bash
   $COMPOSE ps
   $COMPOSE logs --since=15m app | tail -n 100
   ```

3. Pastikan file database dan permission masih ada:

   ```bash
   $COMPOSE exec app sh -c 'ls -l /data/database.sqlite*; ps'
   ```

4. Jika app wedged, simpan log lalu restart **hanya app**:

   ```bash
   $COMPOSE restart app
   ```

5. Jika tetap gagal, eskalasi dengan log dan output `db:doctor`. Jangan
   restart seluruh stack sebelum bukti dikumpulkan.

### 2.3 `/up` lambat (`MineposHealthEndpointSlow`)

1. Cek CPU, memori, dan I/O:

   ```bash
   docker stats --no-stream
   uptime
   df -h
   ```

2. Cek log app/worker dan database:

   ```bash
   $COMPOSE logs --since=15m app worker | tail -n 120
   $COMPOSE exec -u www-data app php artisan db:doctor
   ```

3. Cari request/worker yang menggantung. Restart service yang terdampak pada
   jam sepi setelah log disimpan.

## 3. Log

<a id="log"></a>

Semua container memakai driver `json-file` dengan rotasi `max-size=10m` dan
`max-file=3` (lihat `docker-compose.vps.yml`). Aplikasi menulis ke `stderr`
(`LOG_CHANNEL=stderr`), jadi log utama dibaca lewat Docker, bukan file
`storage/logs/laravel.log`.

```bash
# Semua service aplikasi
$COMPOSE logs --since=30m --no-color app worker mining-worker scheduler

# Ikuti satu service
$COMPOSE logs -f --tail=100 worker

# Filter error dan SQLite
$COMPOSE logs --since=24h --no-color app worker mining-worker scheduler \
  | grep -Ei 'ERROR|CRITICAL|SQLITE_(BUSY|CORRUPT|IOERR|FULL|READONLY)|database is locked' \
  | tail -n 200
```

Log host yang perlu diperiksa:

| Path | Isi |
|---|---|
| `storage/logs/deploy/*.log` | Deploy/rollback (`scripts/deploy-vps.sh`, `scripts/rollback-vps.sh`) |
| `storage/logs/backup.log` | Backup harian dari cron host |
| `storage/logs/backup-verify.log` | Verifikasi backup harian |
| `storage/deploy/vps-release.env` | State release terakhir (bukan log) |

Aturan:

- Log Docker hanya 30 MB per service (10 MB × 3); ekspor log ke media
  terpisah bila perlu bukti lebih lama.
- `audit_events` di database adalah bukti audit aplikasi (retensi 365 hari),
  bukan pengganti log operasional.
- Jangan mengandalkan log file sebagai bukti permanen; retensi file 30 hari.
- Jangan pernah menyalin nilai secret/PII ke tiket.

## 4. Metrics dan alert

<a id="alert-dan-aksi"></a>

### 4.1 Baseline monitoring

Baseline P5-07 terdiri dari Prometheus, blackbox_exporter, node_exporter, dan
collector read-only:

- [`docker/monitoring/README.md`](../../docker/monitoring/README.md) — instalasi,
  metrik, dan timer collector;
- [`docker/monitoring/alerts.yml`](../../docker/monitoring/alerts.yml) — 17
  alert;
- [`docker/monitoring/RUNBOOK.md`](../../docker/monitoring/RUNBOOK.md) — langkah
  rinci per alert.

Instalasi stack (belum dijalankan di VPS live):

```bash
cd /opt/minepos
cp docker/monitoring/monitoring.env.example .env.monitoring
install -d -m 0755 /var/lib/minepos-monitoring/textfile

docker compose --env-file .env.monitoring \
  -f docker/monitoring/docker-compose.monitoring.yml up -d

curl -fsS http://127.0.0.1:9090/-/ready
curl -fsS http://127.0.0.1:9100/metrics | grep '^minepos_' || true
```

Collector dijalankan dari cron/systemd host setiap menit; contoh lengkap ada
di README monitoring. Collector membuka database **read-only** dan tidak
menulis, checkpoint, vacuum, atau menghapus apa pun.

### 4.2 Delivery alert

Prometheus hanya mengevaluasi aturan dan mengekspos seri `ALERTS`. Repo ini
**tidak** menyimpan receiver, webhook, token, atau nomor on-call. Tanpa
Alertmanager/notifikasi, alert hanya terlihat di UI Prometheus dan tidak
membangunkan siapa pun.

Sebelum go-live:

1. Pasang Alertmanager atau integrasi notifikasi operator.
2. Route `critical` ke kanal yang benar-benar dipantau 24/7; `warning` ke
   tiket/chat operasional.
3. Kirim test alert dan buktikan penerimaan, termasuk `MineposCollectorMissing`
   dan `MineposBackupMissing`.
4. Catat kontak dan jadwal on-call di secret store/offline, bukan repo.

Selama delivery belum ada, status observability tetap **UNVERIFIED LIVE**.

### 4.3 Matriks alert dan aksi pertama

Setiap alert di `alerts.yml` punya severity, ambang numerik, durasi, dan anchor
runbook. Aksi pertama di bawah adalah ringkasan; langkah lengkap ada di tautan
kanonik.

| Alert | Ambang | Aksi pertama | Detail |
|---|---|---|---|
| `MineposHealthEndpointDown` | `/up` != 200 selama 2m | Cek loopback, `$COMPOSE ps`, log app; restart app setelah log disimpan; eskalasi bila tetap gagal | [anchor](../../docker/monitoring/RUNBOOK.md#health-endpoint-down) |
| `MineposHealthEndpointSlow` | probe > 2.5s selama 5m | Cek `docker stats`, `uptime`, `df -h`, `db:doctor`; restart service terdampak di jam sepi | [anchor](../../docker/monitoring/RUNBOOK.md#health-endpoint-slow) |
| `MineposDiskSpaceLow` | free < 15% selama 10m | `df -h`, `du -sh /srv/minepos/backups`, `docker system df`; pindahkan backup lama, jangan hapus database | [anchor](../../docker/monitoring/RUNBOOK.md#disk-space-low) |
| `MineposDiskSpaceCritical` | free < 5% selama 5m | Hentikan export/mining, salin backup terverifikasi keluar host, bebaskan ruang; jangan hapus WAL | [anchor](../../docker/monitoring/RUNBOOK.md#disk-space-critical) |
| `MineposSqliteWalLarge` | WAL > 64 MiB selama 10m | Cek `ls -lh /data/database.sqlite*`, `db:doctor`, cari reader/transaksi panjang; jangan hapus WAL | [anchor](../../docker/monitoring/RUNBOOK.md#sqlite-wal-large) |
| `MineposSqliteWalCritical` | WAL > 256 MiB selama 5m | Hentikan beban tulis besar, ambil backup terverifikasi, restart reader basi satu per satu; jangan `VACUUM` saat beban tinggi | [anchor](../../docker/monitoring/RUNBOOK.md#sqlite-wal-critical) |
| `MineposSqliteBusySpike` | > 3 baris busy per 10m selama 5m | Cek `DB_SQLITE_BUSY_TIMEOUT=5000` dan `IMMEDIATE`, log worker, transaksi panjang; restart worker terdampak | [anchor](../../docker/monitoring/RUNBOOK.md#sqlite-busy-spike) |
| `MineposSqliteErrors` | > 0 error SQLite per 10m selama 2m | Simpan error, `db:doctor`, verifikasi backup; jika korup hentikan writer dan restore | [anchor](../../docker/monitoring/RUNBOOK.md#sqlite-errors) |
| `MineposCollectorStale` | collector > 300s selama 5m | Cek timer dan `/var/lib/minepos-monitoring/textfile`, jalankan collector manual, cek target Prometheus | [anchor](../../docker/monitoring/RUNBOOK.md#collector-stale) |
| `MineposCollectorMissing` | metrik collector tidak ada 10m | Cek stack monitoring, network, mount textfile, scrape node_exporter | [anchor](../../docker/monitoring/RUNBOOK.md#collector-missing) |
| `MineposQueueBacklogHigh` | > 100 job selama 10m | Cek `$COMPOSE ps worker`, ukuran queue, log worker, CPU/disk | [anchor](../../docker/monitoring/RUNBOOK.md#queue-backlog-high) |
| `MineposQueueBacklogCritical` | > 500 job selama 20m | Hentikan bulk export/mining, cari job macet, pastikan worker drain | [anchor](../../docker/monitoring/RUNBOOK.md#queue-backlog-critical) |
| `MineposFailedJobs` | > 0 selama 5m | `queue:failed`, baca exception, perbaiki penyebab, retry satu per satu | [anchor](../../docker/monitoring/RUNBOOK.md#failed-jobs) |
| `MineposFailedJobsCritical` | > 10 selama 5m | Simpan semua exception, korelasikan dengan deploy/disk/WAL, pause producer non-esensial, eskalasi | [anchor](../../docker/monitoring/RUNBOOK.md#failed-jobs-critical) |
| `MineposBackupMissing` | tidak ada backup 10m | Cek mount `/backups`, timer host, log scheduler; jalankan backup manual + checksum | [anchor](../../docker/monitoring/RUNBOOK.md#backup-missing) |
| `MineposBackupTooOld` | umur > 26 jam selama 10m | Jalankan backup baru, verifikasi, catat RPO gap, cek jadwal | [anchor](../../docker/monitoring/RUNBOOK.md#backup-too-old) |
| `MineposBackupCritical` | umur > 48 jam selama 10m | Anggap pipeline rusak; backup + verifikasi sebelum maintenance destruktif, eskalasi data-loss window | [anchor](../../docker/monitoring/RUNBOOK.md#backup-critical) |

Tidak ada alert tanpa aksi. Jika menambah alert baru, tambahkan anchor dan aksi
di `docker/monitoring/RUNBOOK.md` lebih dulu.

## 5. Backup age

<a id="backup-age"></a>

Target VPS: RPO **24 jam**, RTO **30–60 menit**. Angka ini target, bukan
jaminan; tanpa WAL archiving/Litestream, RPO aktual mengikuti backup terakhir
yang lolos verifikasi. Detail: [`../backup-restore.md`](../backup-restore.md).

### 5.1 Cek dan buat backup

```bash
# Lihat artefak terbaru
ls -lah /srv/minepos/backups

# Verifikasi backup terbaru dari container scheduler
$COMPOSE exec -u www-data scheduler \
  php artisan backup:verify --dir=/backups --max-age=26

# Backup manual online dari container app
SQLITE_CONTAINER="$($COMPOSE ps -q app)" \
SQLITE_CONTAINER_PATH=/data/database.sqlite \
BACKUP_DIR=/srv/minepos/backups \
  ./scripts/backup-sqlite.sh
```

Satu backup menghasilkan tiga file: `.sqlite`, `.sha256`, dan
`.manifest.json`. Jangan memisahkan ketiganya saat menyalin offsite.

**Prasyarat jadwal `backup:verify` 03:00:** command Laravel membaca env
`BACKUP_DIR`, lalu default ke `storage/backups`. Set `BACKUP_DIR=/backups` di
`.env` (mount scheduler) atau jadwal akan memeriksa direktori yang salah dan
gagal. Jadwal 03:00 memverifikasi backup, **bukan** membuat backup; pembuatan
backup ada di cron/systemd host pukul 02:00.

**Backup terenkripsi:** `backup:verify` dan `restore-sqlite.sh` tidak bisa
menjalankan `integrity_check` pada ciphertext. Jika `AGE_RECIPIENT`/`GPG_RECIPIENT`
dipakai, verifikasi memakai `scripts/restore-sqlite.sh <artifact> /tmp/restore-check.sqlite`
(dekripsi + checksum plaintext + integritas + FK + row count), lalu hapus target
uji. Jangan mengarahkan `backup:verify --dir` ke direktori yang hanya berisi
`.age/.gpg`; command akan menolak dan tampak seperti backup rusak. Lihat
[`../backup-restore.md`](../backup-restore.md).

### 5.2 Aksi per alert

| Alert | Arti | Aksi |
|---|---|---|
| `MineposBackupMissing` | Tidak ada `sqlite-*.sqlite` di `/backups` | Cek mount, permission, timer host, log scheduler; jalankan backup manual dan verifikasi |
| `MineposBackupTooOld` | Backup terbaru > 26 jam | Jalankan backup baru, verifikasi, catat RPO gap; cek apakah cron host mati |
| `MineposBackupCritical` | Backup terbaru > 48 jam | Anggap pipeline rusak ≥2 hari; jangan maintenance destruktif; backup + verifikasi + salin offsite; eskalasi |

Jangan menghapus backup lama sebelum ada backup baru yang lolos verifikasi dan
salinan offsite. Retensi yang disarankan: 7 harian, 4 mingguan, 12 bulanan.

## 6. Disk dan WAL

<a id="disk-dan-wal"></a>

Ambang alert: disk bebas < 15% (warning), < 5% (critical); WAL > 64 MiB
(warning), > 256 MiB (critical).

```bash
# Disk dan pemakai terbesar
df -h
du -sh /srv/minepos/backups 2>/dev/null
docker system df

# Ukuran database/WAL/SHM dan kesehatan SQLite
$COMPOSE exec app ls -lh /data/database.sqlite*
$COMPOSE exec -u www-data app php artisan db:doctor

# Reader yang masih memegang database
$COMPOSE exec app sh -c 'ls -l /proc/*/fd 2>/dev/null | grep database.sqlite' || true

# Log worker/scheduler untuk transaksi atau job panjang
$COMPOSE logs --since=30m --no-color worker mining-worker scheduler | tail -n 150
```

Aksi:

1. **Jangan hapus/truncate** `database.sqlite-wal` atau `-shm`.
2. Disk > 80%: jalankan retensi terjadwal (`exports:cleanup`,
   `datamining:prune`, `ops:prune`, `qris:prune`), arsipkan backup lama ke
   offsite, dan perluas volume. Jangan hapus database.
3. WAL besar: cari reader/transaksi panjang; restart worker/scheduler yang
   macet satu per satu setelah log disimpan; biarkan checkpoint otomatis.
   Jangan menjalankan `VACUUM` atau checkpoint manual saat beban tinggi.
4. Jika muncul `SQLITE_FULL`, `SQLITE_CORRUPT`, `SQLITE_IOERR`, atau
   `SQLITE_READONLY`, ikuti `MineposSqliteErrors`: hentikan writer, simpan
   bukti, verifikasi backup, lalu restore bila perlu.

## 7. Queue dan failed jobs

<a id="queue-dan-failed-jobs"></a>

Ambang alert: backlog > 100 (warning, 10m), > 500 (critical, 20m); failed jobs
> 0 (warning, 5m), > 10 (critical, 5m).

```bash
# Worker dan scheduler harus hidup
$COMPOSE ps worker mining-worker scheduler

# Monitor per queue (satu --max per command; queue:monitor tidak memakai nama:max)
$COMPOSE exec -u www-data app php artisan queue:monitor default --max=100
$COMPOSE exec -u www-data app php artisan queue:monitor exports --max=10
$COMPOSE exec -u www-data app php artisan queue:monitor datamining --max=10

# Jumlah mentah dan job gagal
$COMPOSE exec -u www-data app php artisan tinker --execute="echo DB::table('jobs')->count();"
$COMPOSE exec -u www-data app php artisan tinker --execute="echo DB::table('failed_jobs')->count();"
$COMPOSE exec -u www-data app php artisan queue:failed
```

Aksi:

1. Jika worker mati/crash-loop: simpan log, lalu
   `$COMPOSE restart worker` (atau `mining-worker`) dan pantau drain.
2. Jika worker hidup tetapi lambat: cari job lambat di log sebelum mengubah
   timeout. Export timeout 1800 detik; `DB_QUEUE_RETRY_AFTER=1900` harus lebih
   besar.
3. Job gagal: baca exception, perbaiki penyebab, retry satu per satu
   (`queue:retry <id>`). Jangan `queue:flush` sebelum bukti disimpan.
4. Setelah perbaikan massal, `queue:retry all` boleh dipakai hanya bila
   penyebab sudah pasti dan tidak ada mode `MAINTENANCE`.
5. `$COMPOSE exec -u www-data app php artisan queue:restart` setelah deploy
   atau perubahan kode agar worker memuat kode baru.
6. Jangan menghapus tabel `jobs`/`failed_jobs` untuk "membersihkan" backlog.

## 8. Insiden operasional

<a id="insiden"></a>

Insiden keamanan, kebocoran data, token, tablet hilang, atau ransomware:
gunakan [`../security/incident-response.md`](../security/incident-response.md).
Bagian ini hanya untuk availability, kapasitas, queue, backup, deploy, dan
korupsi data.

### 8.1 Severity operasional

| Severity | Contoh | Target awal |
|---|---|---|
| **SEV1** | Aplikasi tidak bisa dipakai; database korup; data loss; restore gagal; backup hilang total | IC aktif segera; containment/mitigasi dalam 15–60 menit (best effort) |
| **SEV2** | Sebagian fitur gagal; queue > 500; backup > 48 jam; disk < 5%; WAL > 256 MiB | Triase hari yang sama; mitigasi terkontrol |
| **SEV3** | Warning berulang; failed job tunggal; backup > 26 jam | Triage terjadwal; perbaikan SLA normal |

Jika ragu, pilih severity lebih tinggi.

### 8.2 Peran dan eskalasi

| Peran | Tanggung jawab |
|---|---|
| Operator/piket | Deteksi, hentikan pemakaian berbahaya, catat gejala, hubungi DevOps |
| DevOps on-call | Host/container, backup, restore, deploy/rollback, monitoring |
| Incident Commander (Tech Lead) | Keputusan mitigation, prioritas, komunikasi |
| DB owner | Integritas SQLite, restore, data-loss window |
| Security Lead | Hanya bila ada indikasi keamanan/PII |

Kontak disimpan offline di secret store; jangan commit nomor pribadi. Belum ada
rotasi on-call atau SLA; status `[PERLU VERIFIKASI]`.

### 8.3 15 menit pertama

1. Catat waktu deteksi, pelapor, kanal, gejala, dan alert yang berbunyi
   (UTC + Asia/Jakarta).
2. Tetapkan IC sementara dan buat tiket insiden.
3. Tentukan blast radius: satu service, satu queue, satu host, atau data.
4. Lindungi bukti: log, output `db:doctor`, `$COMPOSE ps`, snapshot DB bila
   aman, dan timeline.
5. Hentikan penulisan bila ada indikasi korupsi atau `SQLITE_FULL`.
6. Pilih mitigasi:
   - app wedged → restart app/worker terdampak;
   - deploy buruk → rollback;
   - data korup → restore backup terverifikasi;
   - kapasitas → mode degradasi + retensi;
   - keamanan → eskalasi ke Security Lead.
7. Komunikasikan status awal ke operator/staff; jangan menunggu root cause.

### 8.4 Pohon keputusan

| Situasi | Tindakan |
|---|---|
| `/up` gagal, database masih bisa dibaca | Simpan log, restart `app`; jika tetap gagal eskalasi/rollback |
| Deploy baru menyebabkan error | Rollback sesuai [`deployment/vps.md#8-deploy-dan-rollback`](../deployment/vps.md#8-deploy-dan-rollback) |
| `db:doctor`/`integrity_check` gagal | Hentikan semua writer, simpan file rusak, restore backup terverifikasi |
| Disk < 5% atau `SQLITE_FULL` | Hentikan export/mining, salin backup keluar, bebaskan ruang; jangan hapus WAL |
| Queue > 500 atau failed jobs > 10 | Cek worker, hentikan producer non-esensial, retry setelah penyebab jelas |
| Backup > 48 jam | Perlakukan sebagai risiko data-loss; backup + verifikasi sebelum maintenance |
| Indikasi secret/PII/tablet hilang | Ikuti [`../security/incident-response.md`](../security/incident-response.md) |

### 8.5 Mitigasi

**Restart terbatas** (setelah log disimpan):

```bash
$COMPOSE restart app
$COMPOSE restart worker
$COMPOSE restart mining-worker
```

**Rollback deploy** (membuang tulisan setelah snapshot; konfirmasi eksplisit):

```bash
scripts/rollback-vps.sh --yes --reason "insiden: <ringkas>"
```

**Restore database** (maintenance window; semua writer berhenti):

```bash
$COMPOSE stop app worker mining-worker scheduler
# Hentikan datamining bila profile mining aktif:
# $COMPOSE --profile mining stop datamining

LITE_IMAGE="${POS_IMAGE:-minepos-vps}:${IMAGE_TAG:-latest}" \
SQLITE_VOLUME=minepos-vps_minepos-data \
SQLITE_OWNER_UID=82 \
  ./scripts/restore-sqlite.sh /srv/minepos/backups/<file>.sqlite --force

$COMPOSE up -d
# Jika profile mining aktif, gunakan: $COMPOSE --profile mining up -d
$COMPOSE exec -u www-data app php artisan migrate --force
```

Detail restore, checksum, manifest, dan drill: [`../backup-restore.md`](../backup-restore.md).
Jangan menjalankan `migrate:rollback` sebagai pengganti restore data.

**Degradasi kapasitas:** set `LIMIT_MODE` atau `LIMIT_RU_PERCENT` sesuai
[`../limit-runbook.md`](../limit-runbook.md). Job tetap di tabel `jobs`, tidak
dihapus.

### 8.6 Verifikasi pemulihan

Sebelum menutup insiden, jalankan minimum:

```bash
curl -fsS http://127.0.0.1:8080/up
$COMPOSE exec -u www-data app php artisan profile:check
$COMPOSE exec -u www-data app php artisan db:doctor
$COMPOSE exec -u www-data app php artisan migrate:status
$COMPOSE ps
$COMPOSE exec -u www-data scheduler php artisan backup:verify --dir=/backups --max-age=26
```

Lalu smoke manual: login admin/kasir, buat order, bayar, buka riwayat, cek
stok, dan (bila aktif) QRIS/export/data mining. Pastikan queue drain dan tidak
ada failed job baru.

### 8.7 Kriteria penutupan

- Penyebab langsung sudah dihentikan atau diisolasi.
- Data yang hilang/berubah sudah dihitung (data-loss window) dan dikomunikasikan.
- Restore/rollback terverifikasi; `/up`, `profile:check`, `db:doctor`,
  `migrate:status`, dan smoke lulus.
- Backup baru setelah insiden lolos verifikasi.
- Queue kembali normal; failed job sudah ditriage.
- Komunikasi internal/staff (dan eksternal bila perlu) selesai.
- Timeline, postmortem, dan corrective action dijadwalkan.

Jangan menutup insiden hanya karena layanan sudah "up".

### 8.8 Komunikasi awal

```text
[MinePOS] Insiden operasional — <tanggal/waktu>
Dampak terverifikasi: <fitur/proses yang gagal>.
Sedang diselidiki: <penyebab/belum>.
Tindakan sementara: <mode baca-saja/restart/rollback/restore>.
Yang perlu dilakukan staff: <...>.
Pembaruan berikutnya: <waktu>.
```

Jangan menulis "semua aman" atau "tidak ada data hilang" tanpa bukti.

## 9. Postmortem dan drill

- Postmortem blameless dalam 5 hari kerja (target).
- Isi: timeline, akar penyebab, kontrol yang gagal, dampak/data, deteksi,
  respons, biaya, corrective action dengan owner/tanggal.
- Update runbook/alert jika ada sinyal atau aksi yang kurang.
- Simpan evidence dan hash bukti; redaksi PII/secret.

| Drill | Status |
|---|---|
| Monitoring live + test alert | **BELUM** — belum ada host/Alertmanager |
| Backup harian otomatis + verifikasi | **BELUM** — script ada, cron host belum |
| Restore VPS dari backup | **BELUM** — butuh host + backup nyata |
| Rollback deploy VPS | **BELUM** — script ada, host belum |
| Tabletop insiden operasional | **BELUM** |
| Rotasi `APP_KEY`/token (keamanan) | **BELUM/BLOCKED** — lihat security runbook |

Drill hanya lulus jika bukti tersimpan di `.omo/evidence/` dan hasilnya
diverifikasi reviewer. Tidak ada klaim live ops PASS.
