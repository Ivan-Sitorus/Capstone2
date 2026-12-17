---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, Backend Lead, Product Owner
consulted: Security, QA, Frontend Lead
informed: DevOps
---

# Fitur pelanggan hanya di profil server

## Konteks dan masalah

Fitur pelanggan mencakup halaman menu publik, sesi pelanggan anonim, QR meja,
pembuatan pesanan pelanggan, pemilihan pembayaran, unggah bukti QRIS, status
pesanan, struk publik, dan API pesanan. Semua fitur itu membutuhkan HTTPS,
alamat server yang dapat dijangkau banyak perangkat, penyimpanan file bukti,
serta rate limit dan origin check.

Profil `android` adalah satu tablet offline tanpa server, tanpa queue worker,
dan tanpa akses jaringan ke instance pelanggan. Menjalankan fitur pelanggan di
perangkat akan menciptakan endpoint publik di perangkat, menyimpan bukti QRIS
lokal, dan mengaburkan batas kepercayaan.

## Driver keputusan

- Fitur pelanggan membutuhkan server dan HTTPS.
- Android harus tetap mode kasir inti, bukan server mini.
- Route API pelanggan tidak boleh hanya disembunyikan di UI; harus 404.
- Masking/retensi PII pelanggan harus terpusat di server.
- `customer_web` dan `customer_api` adalah kill switch terpisah.

## Opsi yang dipertimbangkan

1. **Menjalankan fitur pelanggan di Android**: ditolak karena tidak ada server
   publik, risiko keamanan, dan tidak ada multi-perangkat.
2. **Menonaktifkan hanya UI pelanggan di Android**: ditolak karena route/API
   tetap dapat dipanggil langsung.
3. **Fitur pelanggan server-only; Android memblokir route dan UI** (dipilih).

## Keputusan

- `customer_web`, `customer_api`, `receipt`, `qris_proof`, dan `image_upload`
  hanya aktif di `vps` dan `vercel`; seluruhnya `false` di `android`.
- `customer_web` dan `customer_api` tetap flag terpisah di
  `config/features.php` dan capability terpisah di `config/profiles.php`.
- Route `/pelanggan/*`, `/api/pesanan*`, dan `/pesanan/{order}` (halaman
  pesanan/struk publik) tidak dimuat atau diblokir eksplisit di Android
  sehingga menghasilkan 404.
- Route customer memakai `profile.capability` dan `feature:*` sebagai dua
  lapisan. Origin check, customer session, throttle, dan `system.writable`
  tetap berlaku di server.
- Struk publik dan bukti QRIS tetap disajikan server; Android tidak mencetak
  struk fisik dan tidak menyimpan bukti QRIS pelanggan.
- UI customer tidak dirender di Android; tidak ada fallback "mode pelanggan"
  lokal.

## Konsekuensi

Positif:

- Batas kepercayaan jelas: perangkat kasir tidak menjadi endpoint publik.
- PII pelanggan, bukti QRIS, dan struk publik tetap di server dengan kontrol
  yang dapat diaudit.
- Cut Android dapat diuji lewat 404 dan registry route.

Negatif/risiko:

- Android tidak dapat melayani pelanggan secara offline.
- Dua flag (`customer_web`, `customer_api`) harus dijaga konsisten saat
  menambah route baru.
- Pelanggan tetap membutuhkan koneksi ke server `vps`/`vercel`; status Vercel
  saat ini **WAIVED — Hobby smoke only** (acceptance).

## Konfirmasi

```bash
php artisan test --filter=AndroidRouteCut
php artisan test --filter=AndroidAuthRouteCut
php artisan test --filter=ProfileRouteGate
```

Detail profil ada di [`docs/architecture/profiles.md`](../architecture/profiles.md)
dan [`docs/deployment/android.md`](../deployment/android.md).
