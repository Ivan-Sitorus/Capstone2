---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, DB Engineer, Orchestrator
consulted: Backend Lead, QA, DevOps
informed: Product Owner
---

# Baseline B-clean 23 create-only dan migrasi additive

## Konteks dan masalah

Repo memiliki 23 migrasi schema create-only dan tiga migrasi yang menulis
data. Migrasi data tersebut menjalankan normalisasi, rebrand nilai persisted,
dan backfill unit; satu di antaranya memakai `Storage` dan `Cache`. Migrasi
seperti itu tidak portabel ke profil dengan filesystem ephemeral, sulit
di-rollback, dan mencampur perubahan schema dengan perbaikan data.

Tidak ada data produksi yang perlu dipertahankan. Jalur pengembangan yang
disepakati adalah reset schema + seed (D13), sehingga nilai data lama tidak
menjadi alasan untuk mempertahankan migration yang menulis data.

## Driver keputusan

- Riwayat schema harus tetap auditabel dan tidak di-squash.
- Migrasi harus deterministik dan tidak bergantung pada storage/cache/HTTP.
- Fresh seed harus menghasilkan data yang benar tanpa migration data.
- Perubahan schema setelah baseline harus aman untuk database yang sudah ada.
- Perubahan destruktif harus memiliki gate dan rollback plan terpisah.

## Opsi yang dipertimbangkan

1. **Squash semua migrasi menjadi satu baseline baru**: ditolak karena
   menghapus riwayat audit dan memaksa rewrite yang tidak perlu.
2. **Mempertahankan tiga data migration**: ditolak karena side effect
   storage/cache, tidak portabel, dan tidak diperlukan untuk data seed-only.
3. **B-clean: 23 create-only frozen + archive data migration + additive
   schema** (dipilih).

## Keputusan

- 23 migrasi create-only `2026_06_28_000001`–`000023` **frozen**. Jangan edit
  atau squash file baseline.
- Tiga migrasi data dipindahkan ke `database/migrations-archive/` dan tidak
  dijalankan oleh `migrate`. Data fix diganti command idempoten:
  `minepos:normalize-batch-codes`, `minepos:rebrand-files`, dan
  `minepos:backfill-menu-units`.
- Tidak ada data-writing migration di `database/migrations/`. Backfill data
  dilakukan command atau seeder, bukan migration.
- Migrasi baru setelah baseline harus **non-destruktif/aditif**: tabel, kolom,
  atau index baru; nullable/default; backfill via command.
- Perubahan destruktif (drop, rename, type change, alter destruktif pada tabel
  besar) membutuhkan gate, backup terverifikasi, dan rollback plan terpisah.
- Unique index yang bergantung pada backfill harus menjadi migrasi terpisah
  setelah command backfill selesai.
- Jumlah file saat ini adalah 29: 23 create-only + 6 additive.

## Konsekuensi

Positif:

- Riwayat schema tetap dapat diaudit.
- Migrasi tidak lagi menyentuh storage/cache atau data bisnis.
- Database baru dapat dibangun dengan `migrate:fresh --seed` dan hasilnya
  konsisten.

Negatif/risiko:

- Setiap perbaikan data harus ditulis sebagai command idempoten dan diuji
  terpisah.
- Database yang sudah terlanjur memakai data migration lama memerlukan
  rekonsiliasi manual; tidak ada jalur upgrade otomatis.
- Rollback produksi memakai restore backup, bukan `migrate:rollback`.
- Additive migration tetap bisa mahal pada tabel besar; review tetap wajib.

## Konfirmasi

```bash
php artisan migrate:fresh --seed
php artisan migrate:status
php artisan db:doctor
```

Test kontrak ada di `tests/Feature/Migrations/CreateOnlyMigrationsTest.php`,
`tests/Feature/Migrations/MigrationPortabilityTest.php`, dan
`tests/Feature/Migrations/P204AdditiveSchemaTest.php`. Detail ada di
[`docs/migrations-baseline.md`](../migrations-baseline.md) dan
[`docs/architecture/database.md`](../architecture/database.md).
