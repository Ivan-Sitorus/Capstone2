---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, DevOps, DB Engineer
consulted: Backend Lead, Security, QA
informed: Product Owner
---

# Vercel Daemons + Turso, deployment masih BLOCKED

## Konteks dan masalah

Profil `vercel` harus berjalan pada container FrankenPHP dengan filesystem
ephemeral. Data bisnis tidak boleh disimpan di container, sehingga database
memakai Turso/libSQL remote dan file memakai object storage S3-compatible.
Queue dan scheduler tidak dapat berjalan di request web; keduanya membutuhkan
proses daemon.

Vercel Daemons masih public beta: production only, tanpa autoscale, instance
fixed, storage ephemeral, dan tunduk pada kuota plan. Hobby dan Pro memiliki
batas berbeda; pilot Hobby hanya layak dengan satu daemon kecil dan Supervisor,
sedangkan deployment selalu-on membutuhkan Pro dengan dua daemon.

Saat ini profil `vercel` belum dapat diaktifkan: driver Turso belum terpasang,
adapter object storage belum ada, `Dockerfile.vercel` masih membawa driver
database lama, `vercel.json` belum mendefinisikan daemon, dan belum ada project
atau kredensial Vercel.

## Driver keputusan

- Tidak ada file SQLite bisnis di container Vercel.
- Queue/scheduler harus berjalan di proses terpisah dari web.
- Object storage harus S3-compatible; Vercel Blob tidak dipakai.
- Data mining membutuhkan service FastAPI terpisah dan binding URL.
- Deployment tidak boleh disebut live sebelum semua gate G6 lulus.
- Biaya dan kuota Daemons harus eksplisit, bukan asumsi.

## Opsi yang dipertimbangkan

1. **Vercel tanpa daemon, queue di request**: ditolak karena job dapat
   terpotong saat request selesai dan scheduler tidak berjalan.
2. **Worker eksternal/VPS-only untuk queue Vercel**: dipertahankan sebagai
   fallback operasional, bukan arsitektur default.
3. **Vercel container + Turso + S3 + Daemons worker/scheduler** (dipilih,
   dengan status deployment **BLOCKED** sampai gate lulus).

## Keputusan

- `vercel` memakai container `Dockerfile.vercel` (FrankenPHP), bukan runtime
  komunitas.
- Database memakai `libsql` ke Turso remote. Session memakai cookie
  terenkripsi; cache memakai array per request; queue dan rate limit memakai
  tabel di Turso.
- Media, bukti QRIS privat, dan export memakai object storage S3-compatible
  (R2/S3) dengan signed URL. Tidak ada disk lokal untuk data bisnis.
- `vercel.json` harus mendefinisikan service `web`, service `mining`, daemon
  `worker`, dan daemon `scheduler` sebelum deployment. Worker membutuhkan
  binding `DATAMINING_URL` sendiri.
- Daemons adalah public beta. Pro dua daemon adalah default deployment
  selalu-on; Hobby hanya pilot satu daemon 1 GiB + Supervisor dengan batas
  hari konservatif.
- Profil `vercel` tetap **BLOCKED** sampai: driver Turso lulus contract test,
  adapter S3/R2 terpasang, image hanya memuat driver SQLite/libSQL, daemon
  terdefinisi, env template dapat dipakai, dan secret tersedia.
- Data mining di Vercel dimatikan (`datamining_run=false`) sampai gate G6
  lulus; snapshot read-only tetap boleh.

## Konsekuensi

Positif:

- Arsitektur target tidak mengandalkan filesystem ephemeral.
- Queue/scheduler memiliki proses yang jelas dan dapat dipantau.
- Deployment gagal cepat bila driver/storage/daemon belum siap.

Negatif/risiko:

- Daemons public beta dapat berubah; kuota dan biaya harus dipantau.
- Turso menambah latency jaringan dan membutuhkan contract test khusus.
- Object storage menambah operasi bucket, CORS, dan signed URL.
- Sampai gate lulus, tidak ada klaim Vercel live/PASS.

## Konfirmasi

```bash
php artisan profile:check --profile=vercel
php artisan test --filter=Vercel
vendor/bin/phpunit -c phpunit.turso.xml   # BLOCKED tanpa driver + secret
```

Status dan blocker terbaru ada di
[`docs/deployment/vercel.md`](../deployment/vercel.md). Detail database ada di
[`docs/architecture/database.md`](../architecture/database.md).
