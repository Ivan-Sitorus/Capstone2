# Dokumentasi deployment

MinePOS memakai **satu codebase dengan tiga profil**: `vps`, `vercel`, dan
`android`. Profil dipilih hanya lewat `APP_PROFILE`; tidak ada fork controller
atau service per profil.

Tidak ada profil yang boleh disebut “live” tanpa bukti deploy. Status di bawah
adalah status dokumen dan gate, bukan status produksi.

## Profil

| Profil | Runtime | Database | Status | Runbook |
|---|---|---|---|---|
| `vps` | NGINX + PHP-FPM 8.5.12 di Docker Compose | SQLite file `/data/database.sqlite` | **UNVERIFIED LIVE** — runbook siap, host belum ada | [vps.md](vps.md) |
| `vercel` | Container FrankenPHP + service mining | Turso/libSQL remote | **WAIVED — Hobby smoke only** — smoke deployment berjalan dengan Turso dan export/mining sinkron; Hobby non-komersial, `queue=false`/`scheduler=false`, kredensial S3/R2 belum diverifikasi, tanpa failover/PITR drill | [vercel.md](vercel.md) |
| `android` | NativePHP 4.9.0 + PHP 8.4.28 | SQLite app storage | **WAIVED — testing only** — release APK terverifikasi di SM-T225 (16 KB aligned); kiosk/DPC, production keystore, dan lost-device procedure belum ada | [android.md](android.md) |

## Aturan profil

1. `APP_PROFILE` wajib di produksi; nilai valid hanya `vps`, `vercel`,
   `android`. Nilai kosong hanya boleh jatuh ke `vps` di `local`/`testing`.
2. `config/profiles.php` adalah sumber kebenaran 13 capability. Setiap profil
   wajib memuat seluruh key boolean secara eksplisit.
3. `config/features.php` hanya kill switch enam flag. Flag tidak boleh
   menyalakan fitur yang dipotong capability.
4. Profil tidak dikenal **fail closed**: boot berhenti, bukan memakai default
   diam-diam.
5. Android memakai Filament whitelist eksplisit, bukan auto-discovery.
6. Chart data mining adalah spec JSON data-only di payload; tidak ada file
   gambar chart dan tidak ada disk `datamining`.
7. Batch single-UUID (2026-12-17) menghapus `receipt_token` dari
   `create_orders_table` dan memakai `public_id` UUID v4 36 karakter; database
   existing dari sebelum batch itu tidak memiliki data migration/legacy dan
   wajib reset penuh `migrate:fresh --seed` (hanya pre-live/local/testing/demo;
   jangan pada database produksi berisi data tanpa backup dan keputusan owner).

## Perintah pemeriksaan umum

```bash
# Konsistensi profil (tidak membuka koneksi database)
php artisan profile:check

# Pemeriksaan khusus target (test/CI)
php artisan profile:check --profile=vps
php artisan profile:check --profile=vercel
php artisan profile:check --profile=android

# Kesehatan SQLite/libSQL: FK, journal, busy timeout, synchronous, WAL
php artisan db:doctor
```

Gate lengkap ada di [`docs/testing.md`](../testing.md). Backup/restore ada di
[`docs/backup-restore.md`](../backup-restore.md). Observability, alert, on-call,
dan insiden operasional ada di
[`docs/operations/runbook.md`](../operations/runbook.md) dan
[`docs/operations/README.md`](../operations/README.md); keduanya **draft** dan
**UNVERIFIED LIVE**.

## Catatan env Vercel

`.env.vercel.example` masih memakai konfigurasi pra-modernisasi dan **tidak
boleh dipakai**. File itu bukan dokumen; koreksinya milik **P6-09**. Sampai
P6-09 selesai, ikuti tabel env di [vercel.md](vercel.md).

## Dokumen yang diarsipkan

Dokumen deployment lama tidak lagi berlaku dan dipindahkan ke
[`docs/archive/`](../archive/README.md):

| File lama (arsip) | Digantikan oleh |
|---|---|
| `../archive/deployment-lan-vps.md` | [vps.md](vps.md) |
| `../archive/deployment-lite-sqlite.md` | [vps.md](vps.md) |
| `../archive/deployment-vercel-legacy.md` | [vercel.md](vercel.md) |
| `../archive/deployment-database-backup-restore.md` | [../backup-restore.md](../backup-restore.md) |
| `../archive/nativephp-cut-features.md` | [android.md](android.md) |
| `../archive/overhaul-status.md` | tidak ada; historis |

Jangan menautkan dokumen arsip sebagai acuan operasional. Arsip hanya untuk
jejak keputusan dan insiden lama.
