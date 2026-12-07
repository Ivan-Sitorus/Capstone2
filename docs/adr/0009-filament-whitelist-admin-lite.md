---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, Filament Engineer, Product Owner
consulted: Android Lead, QA, Security
informed: Backend Lead
---

# Filament whitelist Android dan fallback admin-lite

## Konteks dan masalah

Auto-discovery Filament mendaftarkan seluruh resource/page/widget yang ada.
Pada Android itu membawa fitur yang tidak layak untuk tablet: customer/QR meja,
user management, export, receipt settings, dan widget mining yang berat.
Auto-discovery juga membuat resource baru otomatis muncul di perangkat tanpa
keputusan produk.

Performance gate Android 13+ (API 33+)/RAM 4 GB belum dijalankan karena APK
belum ada. Jika panel penuh terlalu berat, diperlukan fallback `admin-lite`
berbasis layar kasir React dan setting sederhana, bukan memaksa Filament.

## Driver keputusan

- Hanya resource yang aman dan relevan untuk tablet yang boleh terdaftar.
- Resource baru tidak boleh otomatis masuk Android tanpa review.
- `filament` dan `admin_lite` tidak boleh aktif bersamaan.
- Server tetap memakai auto-discovery penuh agar fitur admin tidak tertinggal.
- Cut list harus dapat diuji dan didokumentasikan.

## Opsi yang dipertimbangkan

1. **Auto-discovery di semua profil**: ditolak karena membawa resource yang
   dipotong dan tidak dapat dikontrol per perangkat.
2. **Whitelist Android tanpa fallback**: ditolak karena performance gate
   belum terbukti; jika gagal, tidak ada jalur operasional.
3. **Whitelist eksplisit Android + fallback admin-lite** (dipilih).

## Keputusan

- `vps`/`vercel` memakai auto-discovery penuh (`discoverResources`,
  `discoverPages`, `discoverWidgets`).
- `android` memakai daftar eksplisit di `AdminPanelProvider`:
  - 7 resource: Category, Menu, Stock, StockAdjustment, Receivable, Order,
    CashierHistory (Order dan CashierHistory read-only).
  - 4 page: Dashboard, CafeProfileSettings, AboutSettings,
    DataminingSnapshot.
  - 5 widget: DashboardStats, PenjualanChart, PemakaianBahanBaku, TopMenu,
    TopBahanBaku.
- Android tidak memakai `discover*`. Resource/page/widget baru hanya muncul di
  Android bila ditambahkan eksplisit ke daftar.
- `filament` dan `admin_lite` adalah capability yang saling eksklusif. Saat
  ini `admin_lite` `false` di semua profil dan implementasinya belum ada.
- Jika performance gate Android gagal, fallback yang disetujui adalah
  `admin-lite` (layar kasir React + setting sederhana, tanpa Filament), bukan
  memaksa panel penuh.
- Cut Android mencakup customer/QR meja, user management, 5 resource mining,
  2 page export/receipt settings, dan widget mining berat.

## Konsekuensi

Positif:

- Permukaan admin Android kecil dan dapat direview.
- Resource sensitif tidak terdaftar di perangkat.
- Ada jalur fallback bila Filament tidak memenuhi performance gate.

Negatif/risiko:

- Setiap resource/page/widget baru memerlukan keputusan eksplisit untuk
  Android.
- Dua mode admin menambah permukaan test dan dokumentasi.
- `admin-lite` belum diimplementasikan; sampai ada, fallback hanya rencana.
- Whitelist tidak menjamin performa; uji perangkat tetap wajib.

## Konfirmasi

```bash
php artisan test --filter=FilamentRegistry
php artisan test --filter=ProfileMatrix
php artisan profile:check --profile=android
```

Detail daftar dan status ada di [`docs/architecture/profiles.md`](../architecture/profiles.md)
dan [`docs/deployment/android.md`](../deployment/android.md).
