# Backup dan restore database

Dokumen ini adalah acuan backup/restore untuk tiga profil. Git hanya
mengembalikan kode, bukan data. Backup database dan file storage adalah yang
melindungi data kafe. Untuk alert umur backup, health, disk/WAL, dan insiden,
lihat [`operations/runbook.md`](operations/runbook.md).

## RPO dan RTO

| Profil | Metode baseline | RPO target | RTO target |
|---|---|---|---|
| `vps` | `VACUUM INTO`/`.backup` harian + sebelum deploy, checksum, manifest | 24 jam | 30–60 menit |
| `vercel` | Turso PITR + `turso db dump` | mengikuti PITR/plan | 30–60 menit |
| `android` | `VACUUM INTO` manual mingguan + sebelum update APK, terenkripsi | 7 hari | 15 menit |

Angka di atas adalah **target**, bukan jaminan. Tanpa WAL archiving, Litestream,
atau backup kontinu, RPO sebenarnya sama dengan interval backup terakhir.
`vps` belum memakai Litestream. `vercel` belum punya instance Turso, sehingga
PITR belum diverifikasi.

## Lokasi dan retensi

- VPS: `/srv/minepos/backups` (host), di-mount ke container sebagai `/backups`.
- Vercel: bucket object storage terenkripsi + fitur backup/PITR Turso.
- Android: app storage, lalu disalin ke PC sebagai file terenkripsi.
- Permission file `600`, direktori `700`; jangan commit dan jangan taruh di
  folder yang disajikan web server.
- Retensi disarankan: 7 harian, 4 mingguan, 12 bulanan. Script backup tidak
  menghapus file lama; pruning adalah keputusan operator/cron.
- Simpan minimal satu salinan di luar mesin. Backup di disk yang sama dengan
  database bukan backup.

## VPS (SQLite)

### Backup

Gunakan `scripts/backup-sqlite.sh`. Script memakai `VACUUM INTO`/online backup,
bukan `cp`, sehingga snapshot konsisten saat WAL aktif.

```bash
# Dari dalam container app (online, tanpa menghentikan stack)
SQLITE_CONTAINER="$(docker compose -f docker-compose.vps.yml ps -q app)" \
SQLITE_CONTAINER_PATH=/data/database.sqlite \
BACKUP_DIR=/srv/minepos/backups \
    ./scripts/backup-sqlite.sh

# Atau dari host, bila file database dapat diakses langsung
SQLITE_DB_PATH=/data/database.sqlite \
BACKUP_DIR=/srv/minepos/backups \
    ./scripts/backup-sqlite.sh
```

Satu backup menghasilkan tiga artefak dengan timestamp yang sama:

```text
sqlite-database-<YYYYmmddTHHMMSSZ>.sqlite
sqlite-database-<YYYYmmddTHHMMSSZ>.sqlite.sha256
sqlite-database-<YYYYmmddTHHMMSSZ>.sqlite.manifest.json
```

Manifest memuat `created_at`, ukuran, SHA-256, row count per tabel,
`integrity_check`, dan `foreign_key_violations`.

Verifikasi:

```bash
cd /srv/minepos/backups
sha256sum -c sqlite-database-<ts>.sqlite.sha256

# Verifikasi read-only lengkap (checksum, ukuran, integrity, FK, row count, umur)
docker compose -f docker-compose.vps.yml exec -u www-data scheduler \
    php artisan backup:verify --dir=/backups --max-age=26
```

`backup:verify` menolak backup yang lebih tua dari 26 jam secara default,
checksum tidak cocok, `integrity_check` bukan `ok`, ada pelanggaran FK, atau
row count berbeda dari manifest.

#### Backup terenkripsi

`backup:verify` dan `restore-sqlite.sh` tidak dapat menjalankan
`integrity_check` pada ciphertext. Jika `AGE_RECIPIENT` atau `GPG_RECIPIENT`
dipakai, verifikasi **bukan** dengan `backup:verify --dir` ke direktori
`.age/.gpg`; command akan menolak dan tampak seperti backup rusak. Gunakan
`restore-sqlite.sh` ke target uji: script mendekripsi, memeriksa
`plaintext_sha256` dari manifest, menjalankan integritas/FK/row count, lalu
menulis target uji.

```bash
# Target uji harus throwaway dan tidak boleh database produksi.
RESTORE_DECRYPT=auto \
AGE_IDENTITY_FILE=/offline/age.key \
    ./scripts/restore-sqlite.sh \
    /srv/minepos/backups/sqlite-database-<ts>.sqlite.age \
    /tmp/minepos-restore-check.sqlite --force

# Setelah drill, hapus salinan plaintext target uji.
rm -f /tmp/minepos-restore-check.sqlite
```

Karena itu, untuk jadwal harian yang memakai `backup:verify`, simpan backup
lokal sebagai plaintext di disk host yang terenkripsi, lalu enkripsi salinan
offsite. Jika backup lokal langsung ditulis sebagai `.age/.gpg`, jadwal
`backup:verify` 03:00 tidak bisa memverifikasi artefak terbaru; arahkan
`BACKUP_DIR` ke direktori plaintext atau tambahkan wrapper decrypt-verify
sebelum mengandalkan alert umur backup. Prasyarat `BACKUP_DIR=/backups` untuk
scheduler dijelaskan di [`deployment/vps.md`](deployment/vps.md#3-environment).

Enkripsi sebelum keluar host:

```bash
# Contoh: enkripsi dengan age; private key disimpan offline
age -r <age-public-key> -o sqlite-database-<ts>.sqlite.age \
    sqlite-database-<ts>.sqlite
sha256sum sqlite-database-<ts>.sqlite.age > sqlite-database-<ts>.sqlite.age.sha256
```

Script juga menerima `AGE_RECIPIENT` atau `GPG_RECIPIENT` untuk langsung
menulis artefak terenkripsi. Jika opsi itu dipakai, jangan arahkan
`backup:verify` ke direktori artefak `.age/.gpg`; lihat §Backup terenkripsi.
Salin artefak, `.sha256`, dan manifest ke NAS/S3/B2 dengan akun terpisah.

Jadwal yang disarankan (backup lokal plaintext di disk host terenkripsi,
verifikasi plaintext, lalu enkripsi salinan offsite):

```cron
# 02:00 setiap hari
0 2 * * * cd /opt/minepos && \
  SQLITE_CONTAINER="$(docker compose -f docker-compose.vps.yml ps -q app)" \
  SQLITE_CONTAINER_PATH=/data/database.sqlite \
  BACKUP_DIR=/srv/minepos/backups ./scripts/backup-sqlite.sh \
  >> storage/logs/backup.log 2>&1

# 02:30 verifikasi backup plaintext terbaru
30 2 * * * cd /opt/minepos && \
  docker compose -f docker-compose.vps.yml exec -u www-data scheduler \
  php artisan backup:verify --dir=/backups --max-age=26 \
  >> storage/logs/backup-verify.log 2>&1

# 02:45 enkripsi salinan offsite (contoh; key disimpan offline)
45 2 * * * cd /opt/minepos && \
  age -r <age-public-key> \
    -o /srv/minepos/backups/<file>.sqlite.age \
    /srv/minepos/backups/<file>.sqlite \
  >> storage/logs/backup.log 2>&1
```

`backup:verify` 03:00 yang dijadwalkan Laravel memakai env `BACKUP_DIR`; isi
`BACKUP_DIR=/backups` di `.env` scheduler. Tanpa itu command mencari
`storage/backups` di container dan gagal.

### Restore

Restore penuh membutuhkan maintenance window. Hentikan **semua** writer:
`app`, `worker`, `mining-worker`, `scheduler`, dan `datamining` bila aktif.

```bash
docker compose -f docker-compose.vps.yml stop app worker mining-worker scheduler
docker compose -f docker-compose.vps.yml --profile mining stop datamining

# Restore ke named volume. Script memverifikasi checksum, integrity,
# foreign_key_check, dan row count manifest sebelum menimpa target.
LITE_IMAGE="${POS_IMAGE:-minepos-vps}:${IMAGE_TAG:-latest}" \
SQLITE_VOLUME=minepos-vps_minepos-data \
SQLITE_OWNER_UID=82 \
    ./scripts/restore-sqlite.sh /srv/minepos/backups/<file>.sqlite --force

docker compose -f docker-compose.vps.yml up -d
# Jika profile mining tadi dihentikan, aktifkan lagi:
# docker compose -f docker-compose.vps.yml --profile mining up -d
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate --force
curl -fsS http://127.0.0.1:8080/up
```

`scripts/restore-sqlite.sh` selalu menulis snapshot pre-restore ke `BACKUP_DIR` dan
menolak melanjutkan bila snapshot itu gagal. Untuk restore ke file host:

```bash
SQLITE_DB_PATH=/srv/minepos/database.sqlite \
BACKUP_DIR=/srv/minepos/backups \
    ./scripts/restore-sqlite.sh /srv/minepos/backups/<file>.sqlite --force
```

### Drill VPS

1. Ambil backup baru dan verifikasi checksum.
2. Catat baseline: jumlah `orders`, `order_items`, `order_payments`, `menus`,
   `ingredients`, `datamining_runs`; order terbaru.
3. Restore ke volume uji atau file uji.
4. Jalankan `PRAGMA integrity_check` dan `PRAGMA foreign_key_check`.
5. Bandingkan row count dengan manifest/sumber.
6. Jalankan aplikasi terhadap database uji, login, buka satu order lama.
7. Catat waktu total sebagai RTO terukur.
8. Hapus target uji setelah selesai.

## Vercel (Turso/libSQL)

Status: **BELUM DIVERIFIKASI — Vercel hanya Hobby smoke (WAIVED — Hobby smoke
only).** Database Turso sudah dipakai smoke deployment, tetapi backup/PITR/
branch restore belum diuji. Jangan mengklaim backup Turso berjalan sebelum
drill dan kredensial diverifikasi.

Target prosedur setelah gate:

```bash
# Backup logis dari workstation/CI yang punya token
turso db dump <database-name> > minepos-<ts>.sql
sha256sum minepos-<ts>.sql > minepos-<ts>.sql.sha256
```

- Aktifkan backup/PITR sesuai plan Turso; catat retensi dan waktu restore.
- Restore ke branch/database baru terlebih dahulu, jalankan migrasi dan smoke,
  baru promote.
- Jangan restore langsung ke database produksi tanpa maintenance window.
- Simpan dump terenkripsi di bucket terpisah dari akun Turso.
- `[PERLU VERIFIKASI: DevOps, G6]` untuk perintah, kuota, dan PITR nyata.

## Android (SQLite)

```bash
# Di perangkat/aplikasi: snapshot konsisten ke app storage
# VACUUM INTO '/data/user/0/<package>/files/backup-<ts>.sqlite';

# Enkripsi sebelum keluar perangkat (contoh age; key offline)
age -r <age-public-key> -o backup-<ts>.sqlite.age backup-<ts>.sqlite
sha256sum backup-<ts>.sqlite.age > backup-<ts>.sqlite.age.sha256
```

- Backup mingguan + sebelum update APK.
- Verifikasi `PRAGMA integrity_check` dan `PRAGMA foreign_key_check` sebelum
  mengenkripsi.
- Uji restore di perangkat fisik; backup tanpa uji restore bukan backup.
- Jangan menyalin `database.sqlite` mentah saat aplikasi menulis.
- SQLite tidak terenkripsi; enkripsi hanya melindungi artefak backup.

## File non-database

Database saja tidak cukup. Backup file storage pada waktu yang berdekatan
dengan backup database.

| Profil | Path | Isi |
|---|---|---|
| `vps` | volume `minepos-vps_minepos-storage` (`storage/app`) | `media` (gambar menu/kafe), `private` (bukti QRIS), `exports` |
| `vercel` | bucket S3/R2 `media`, `private` (kredensial wajib) | gambar, bukti QRIS; export streaming tidak menyimpan file |
| `android` | app storage | gambar lokal (jika ada), backup, file sementara |

Contoh arsip volume VPS:

```bash
docker run --rm \
    -v minepos-vps_minepos-storage:/data:ro \
    -v /srv/minepos/backups:/backup \
    alpine tar czf /backup/minepos-storage-<ts>.tar.gz -C /data .

sha256sum /srv/minepos/backups/minepos-storage-<ts>.tar.gz \
    > /srv/minepos/backups/minepos-storage-<ts>.tar.gz.sha256
```

## Verifikasi setelah restore

```bash
# VPS
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan migrate:status
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan db:doctor
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan tinker --execute="echo App\\Models\\Order::count();"

# Turso
php artisan migrate:status
php artisan db:doctor
```

Cek manual:

- Login admin dan kasir.
- Riwayat order terbaru muncul.
- Stok bahan baku konsisten.
- Gambar menu dan bukti QRIS masih ada.
- Satu order baru bisa dibuat dan dibayar.
- Satu run data mining lama dapat dibaca (payload v2).

## Kriteria drill lulus

- Checksum cocok dan ukuran > 0.
- `PRAGMA integrity_check` = `ok`.
- `PRAGMA foreign_key_check` = 0 baris.
- Row count tabel utama sama dengan manifest/sumber.
- Aplikasi bisa login dan membaca order lama.
- Waktu restore di bawah RTO target.
- Tidak ada error permission setelah restore.

Jika salah satu gagal, backup dianggap tidak valid. Perbaiki sebelum go-live.

## Status

| Item | Status | Catatan |
|---|---|---|
| `scripts/backup-sqlite.sh` | Tersedia | `bash -n`/drill lokal tercatat di evidence P5 |
| `scripts/restore-sqlite.sh` | Tersedia | verifikasi checksum + manifest |
| `php artisan backup:verify` | Tersedia | read-only, default max-age 26 jam |
| Backup/restore VPS live | **UNVERIFIED LIVE** | butuh host |
| Turso PITR/dump | **BELUM** | Hobby smoke punya Turso DB; PITR/branch restore drill belum dijalankan (driver terpasang) |
| Android backup terenkripsi | **BELUM** | implementasi/tes ada; export/restore di perangkat belum diuji (APK release terverifikasi) |
| Drill restore | **BELUM** | dijadwalkan |
| Litestream/WAL archiving | **BELUM** | RPO masih 24 jam |
