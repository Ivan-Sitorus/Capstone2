---
status: accepted
date: 2026-12-08
decision-makers: Security, Tech Lead, Product Owner
consulted: Android Lead, DevOps
informed: Orchestrator
---

# Android 13+ tanpa login sebagai risiko diterima

## Konteks dan masalah

Profil `android` ditujukan untuk satu tablet kasir di cafe yang dikendalikan
secara fisik. NativePHP for Mobile v4 menetapkan Android 13+ (API 33+) sebagai
baseline dukungan. Menambah login/PIN aplikasi menambah friksi operasional dan
belum menjadi kebutuhan produk v1 (D8).

Tablet tetap menyimpan data bisnis: order, nama/telepon pelanggan, piutang,
stok, dan riwayat kasir. SQLite di perangkat tidak terenkripsi dan `APP_KEY`
lokal dapat diekstrak dari APK. Karena itu "tanpa login" tidak boleh disebut
kontrol keamanan.

## Driver keputusan

- Operasi cafe target memakai satu tablet; belum ada kebutuhan multi-tablet.
- Device lock/MDM adalah kontrol fisik utama yang tersedia.
- Login aplikasi tanpa identity provider server tidak menambah jaminan kuat;
  data tetap dapat dibaca dari filesystem bila perangkat terbuka.
- Android 10–12 tidak termasuk support policy NativePHP v4.
- Risiko harus eksplisit, ditinjau berkala, dan bukan default permanen.

## Opsi yang dipertimbangkan

1. **Login/PIN aplikasi v1**: ditolak untuk v1 karena friksi dan tidak
   menyelesaikan ancaman perangkat terbuka; dapat ditambahkan kemudian.
2. **Tanpa login, mengandalkan kunci perangkat + MDM** (dipilih sebagai
   risiko diterima sementara).
3. **Tidak mendukung Android**: ditolak karena mode offline satu tablet
   merupakan kebutuhan produk.

## Keputusan

- Android v1 berjalan pada Android 13+ (API 33+), arm64, RAM 4 GB.
- Tidak ada login/PIN aplikasi. Panel Filament memakai auto-login owner; layar
  kasir React langsung terbuka.
- Risiko diterima secara tertulis dengan syarat:
  - kunci perangkat/OS dan MDM wajib aktif serta diuji;
  - full-disk/file-based encryption perangkat aktif;
  - remote wipe tersedia dan diuji;
  - akses fisik dibatasi ke staf yang dipercaya;
  - review berkala terhadap insiden kehilangan perangkat;
  - dokumen risk acceptance menyatakan SQLite tidak terenkripsi dan
    `APP_KEY` dapat diekstrak;
  - logout bukan security boundary.
- Android 10–12 tidak didukung. Dukungan versi lebih rendah membutuhkan
  keputusan produk baru.
- Tidak ada sinkronisasi multi-tablet, outbox, atau login server di perangkat.
- Status 2026-12-15: release APK sudah terverifikasi di SM-T225, tetapi
  kiosk/DPC, production keystore, dan tested lost-device procedure belum ada;
  Android tetap **WAIVED — testing only**.
- Risk acceptance berstatus accepted-with-conditions (owner, 2026-12-09;
  §13.3 tetap kosong/tidak ditandatangani); ADR ini mencatat keputusan
  arsitektur, bukan menggantikan sign-off keamanan.

## Konsekuensi

Positif:

- Operasional tablet sederhana dan tidak bergantung pada jaringan.
- Scope keamanan jelas: kontrol fisik, bukan klaim aplikasi aman.

Negatif/risiko:

- Siapa pun yang memegang tablet terbuka memperoleh akses kasir dan admin.
- Kehilangan perangkat berarti potensi kebocoran data pelanggan.
- Tidak ada audit identitas per pengguna; `cashier_id` bukan bukti identitas.
- Risiko ini tidak boleh direplikasi ke `vps`/`vercel`.

## Konfirmasi

- Risk acceptance: [`docs/security/risk-acceptance-android.md`](../security/risk-acceptance-android.md).
- Route cut: `php artisan test --filter=AndroidRouteCut`.
- Status perangkat/APK: [`docs/deployment/android.md`](../deployment/android.md).
- Dokumen ini tidak menyatakan Android aman atau sudah diuji di perangkat.
