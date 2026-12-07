---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, Orchestrator
consulted: Backend Lead, Frontend Lead, DevOps, QA, Security
informed: Product Owner
---

# Satu codebase dengan tiga profil deployment

## Konteks dan masalah

MinePOS harus berjalan pada tiga lingkungan yang berbeda secara operasional:

- `vps`: NGINX + PHP-FPM, SQLite file di volume persisten, queue/scheduler
  database.
- `vercel`: container FrankenPHP, database remote, object storage, dan
  worker/scheduler terpisah.
- `android`: NativePHP, SQLite di app storage, satu tablet, tanpa server.

Kalau setiap lingkungan memelihara fork controller, service, atau model
sendiri, invariant bisnis (order, stok, pembayaran, piutang) akan menyimpang.
Fork juga membuat test dan perbaikan keamanan harus digandakan. Kegagalan
paling berbahaya adalah perilaku yang hanya benar di satu profil tanpa
terdeteksi.

## Driver keputusan

- Domain order/stok/pembayaran harus identik di semua profil.
- Perbedaan profil harus berupa komposisi konfigurasi, bukan salinan kode.
- Profil tidak dikenal harus gagal saat boot, bukan memilih default diam-diam.
- Cut fitur Android harus dapat diuji sebagai kontrak route dan registry.
- Satu suite test harus dapat memverifikasi semua profil tanpa database kedua.

## Opsi yang dipertimbangkan

1. **Satu codebase dengan profile layer** (dipilih).
2. **Fork/branch per platform**: ditolak karena drift, biaya test ganda, dan
   perbaikan keamanan yang tidak konsisten.
3. **Cabang runtime tersebar** (`if (env(...))` di controller/service):
   ditolak karena tidak ada matriks tunggal yang dapat divalidasi dan diuji.

## Keputusan

Satu codebase Laravel dengan profile layer:

- `APP_PROFILE` adalah satu-satunya sumber profil. Nilai valid `vps`,
  `vercel`, `android`; nilai kosong hanya boleh jatuh ke `vps` di
  `local`/`testing`.
- `config/profiles.php` memuat **13 capability** boolean eksplisit untuk
  setiap profil. `config/features.php` hanya memuat **enam kill switch**.
- `App\Profiles\ProfileManager` memvalidasi seluruh profil dan capability saat
  singleton dibuat. Profil/capability yang hilang, key asing, atau nilai
  non-boolean menghentikan boot.
- Perbedaan route, storage, queue, session, dan registrasi Filament dipasang
  oleh provider/middleware berdasarkan `ProfileManager`, bukan dengan membaca
  `APP_PROFILE` langsung di controller.
- `filament` dan `admin_lite` saling eksklusif; keduanya tidak boleh `true`
  pada profil yang sama.

## Konsekuensi

Positif:

- Perbaikan domain dan keamanan berlaku di semua profil.
- Cut Android dapat diuji lewat route 404, registry Filament, dan capability
  matrix.
- Tidak ada fork controller/service/model yang harus disinkronkan manual.

Negatif/risiko:

- Setiap fitur baru wajib memetakan capability dan gate route.
- Kode yang salah membaca env langsung dapat bocor antarprofil; review harus
  menolak pola itu.
- Profil Android tetap memerlukan cut list eksplisit karena satu codebase
  berarti semua kode ikut ter-build, meskipun route/panel tidak diregistrasi.
- Test profil harus dijalankan pada proses terpisah; mengganti env di tengah
  request tidak sah.

## Konfirmasi

```bash
php artisan profile:check
php artisan profile:check --profile=vps
php artisan test --filter=Profile
```

Test terkait ada di `tests/Feature/Profile`. Detail capability dan gate ada di
[`docs/architecture/profiles.md`](../architecture/profiles.md). Status deploy
tetap mengikuti [`docs/deployment/README.md`](../deployment/README.md).
