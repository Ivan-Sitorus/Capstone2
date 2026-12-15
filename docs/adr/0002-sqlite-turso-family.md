---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, DB Engineer, Orchestrator
consulted: Backend Lead, DevOps, QA
informed: Product Owner
---

# Keluarga SQLite: file SQLite dan Turso/libSQL

## Konteks dan masalah

Tiga profil memiliki batasan penyimpanan yang berbeda:

- `vps` mempunyai volume persisten dan dapat memakai file SQLite.
- `android` menyimpan database di app storage perangkat.
- `vercel` memakai filesystem ephemeral; file SQLite lokal tidak dapat
  diandalkan sebagai penyimpanan bisnis.

Riwayat repo juga memuat matriks driver yang lebih luas daripada kebutuhan
produk. Matriks itu menambah permukaan test, dependensi image, dan risiko SQL
yang tidak portabel, sementara tidak ada data produksi yang perlu dipertahankan
(lihat ADR-0003 dan D13).

## Driver keputusan

- Hanya boleh ada satu keluarga dialek SQL yang diuji.
- Profil server tanpa disk persisten membutuhkan database remote.
- Tidak boleh ada engine database ketiga.
- Fragmen SQL spesifik engine harus terisolasi di satu tempat.
- Test harian harus memakai database yang sama dengan produksi terdekat.

## Opsi yang dipertimbangkan

1. **File SQLite di semua profil**: ditolak untuk `vercel` karena filesystem
   container ephemeral dan tidak ada volume persisten.
2. **Database server relasional terpisah untuk server**: ditolak karena
   menambah dialek kedua, biaya operasional, dan matriks test yang tidak
   diperlukan untuk beban cafe.
3. **Keluarga SQLite: file SQLite + libSQL remote** (dipilih).

## Keputusan

- `vps`, `local`, `testing`, dan `android` memakai koneksi `sqlite`.
- `vercel` memakai koneksi `libsql` ke Turso remote.
- `config/database.php` hanya mendefinisikan koneksi `sqlite` dan `libsql`.
- `App\Support\DbDialect` hanya menerima driver `sqlite`, `libsql`, dan
  `turso`; driver lain menghasilkan exception. Tidak ada fallback SQL diam-diam
  ke dialek lain.
- Query aplikasi memakai Eloquent portabel atau helper `DbDialect`, bukan
  percabangan langsung pada nama driver.
- PRAGMA file SQLite: foreign key ON, WAL, busy timeout 5000, synchronous
  NORMAL, transaction IMMEDIATE.
- Turso/libSQL tidak memakai PRAGMA file lokal; perilaku transaksi dan
  konkurensinya adalah kontrak driver yang harus diuji terpisah.

## Konsekuensi

Positif:

- Satu semantik SQL dan satu set migration untuk seluruh profil.
- Test default memakai SQLite file sehingga WAL dan transaksi nyata teruji.
- Image server tidak perlu driver database tambahan.

Negatif/risiko:

- SQLite tidak punya row lock; conditional update, unique index, transaksi
  pendek, dan retry `SQLITE_BUSY` menggantikan `lockForUpdate()`.
- Turso membutuhkan driver, kredensial, dan latency network. Driver
  Turso/libSQL kini di-vendor + patch dan terpasang; status deployment `vercel`
  mengikuti acceptance: **WAIVED — Hobby smoke only** (bukan production-ready).
- SQLite tidak terenkripsi; enkripsi volume/host dan backup menjadi kontrol
  pengganti.
- Perbedaan perilaku libSQL tidak boleh disimpulkan dari test SQLite; nightly
  contract tetap wajib.

## Konfirmasi

```bash
php artisan db:doctor
touch database/testing.sqlite
php artisan test
vendor/bin/phpunit -c phpunit.memory.xml
vendor/bin/phpunit -c phpunit.turso.xml   # driver terpasang; butuh secret Turso; tanpa secret bukan PASS
```

Test dialek ada di `tests/Unit/Support/DbDialectTest.php`. Detail operasional
ada di [`docs/architecture/database.md`](../architecture/database.md) dan
[`docs/database-portability.md`](../database-portability.md).
