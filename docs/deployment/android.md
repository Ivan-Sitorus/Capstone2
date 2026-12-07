# Deployment Android (`android`)

Status: **DRAFT / BLOCKED — belum ada APK.** NativePHP belum terpasang di repo,
belum ada build Android, dan belum ada verifikasi perangkat. Dokumen ini adalah
runbook target, bukan laporan build.

Target: satu tablet Android 13+ (API 33+), arm64, RAM 4 GB, storage 64 GB,
NativePHP for Mobile v4.x, PHP 8.4.28 bundled.

Android 10–12 **tidak didukung** oleh support policy NativePHP. Jangan
mengklaim dukungan Android 10–12.

## 1. Prasyarat dan blocker

| Komponen | Target | Status |
|---|---|---|
| `nativephp/mobile` | 4.9.0 (pin ≥4.6.1) | belum terpasang (P7-00) |
| `nativephp/mobile-ui` | `^0.11` | belum terpasang (P7-00) |
| PHP build host | 8.4.28 | host saat ini 8.5.12; P7-02 butuh PHP 8.4 |
| Binary Android | release 4.2.2, PHP 8.4.28 | manifest terverifikasi; artifact belum |
| ICU/intl | binary ICU | `[PERLU VERIFIKASI]` sampai P7-02 membuktikan `php -m` |
| Android SDK/NDK/JDK | Android Studio 2024.2.1+, SDK API 33+, JDK 17 | belum tersedia |
| Perangkat fisik | arm64, Android 13+, RAM 4 GB | belum tersedia |
| Build APK + sign | `apksigner`, `zipalign -c -P 16` | **BLOCKED** |

Bukti manifest dan CVE ada di `.omo/evidence/P7-01/preflight.md`. Jangan
memakai hash manifest sebagai hash APK; hash zip ICU/non-ICU berbeda.

## 2. Build target

```bash
# Di host PHP 8.4.28 (bukan 8.5)
composer require nativephp/mobile:4.9.0 nativephp/mobile-ui:^0.11
php artisan native:install android --with-icu
php artisan native:plugin:register nativephp/mobile-ui

# Pin runtime PHP 8.4.28 + ICU di nativephp.lock sebelum build
# php.version = 8.4.28
# icu = true

npm run build -- --mode=android
php artisan native:build android
```

- `nativephp/mobile` 4.9.0 memilih PHP minor dari host bila `nativephp.lock`
  tidak di-pin. Tanpa pin, host 8.5 akan menghasilkan artifact PHP 8.5.13,
  bukan 8.4.28.
- `native:run` menolak host/lock minor yang tidak sama.
- Build harus memakai binary **ICU** agar Filament (`ext-intl`) dapat boot.
  Bila ICU build gagal atau `intl` tidak tersedia, aktifkan fallback
  `admin-lite` (layar kasir React + setting sederhana, tanpa Filament).
- `nativephp/mobile-ui` menyediakan WebView renderer; daftarkan plugin dan
  pastikan `native:plugin:list` menampilkannya.
- Inertia 3 memakai `axiosAdapter` agar request WebView melewati embedded
  runtime; tambahkan di entry frontend sebelum build.

## 3. Runtime dan environment

Nilai Android di-bake saat build; Android tidak membaca `.env` runtime.

| Variable | Nilai |
|---|---|
| `APP_PROFILE` | `android` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `http://localhost` |
| `APP_KEY` | lokal/non-secret, dibuat per install bila memungkinkan; dapat diekstrak dari APK |
| `DB_CONNECTION` | `sqlite` |
| `DB_DATABASE` | path app storage, mis. `/data/user/0/<package>/files/database.sqlite` `[PERLU VERIFIKASI]` |
| `DB_FOREIGN_KEYS` | `true` |
| `DB_SQLITE_JOURNAL_MODE` | `WAL` |
| `DB_SQLITE_BUSY_TIMEOUT` | `5000` |
| `DB_SQLITE_SYNCHRONOUS` | `NORMAL` |
| `DB_SQLITE_TRANSACTION_MODE` | `IMMEDIATE` |
| `SESSION_DRIVER` | `database` |
| `SESSION_SECURE_COOKIE` | `false` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `sync` |
| `FILESYSTEM_DISK` | `local` |
| `EXPORT_DISK` | `exports` |
| `POS_TERMINAL_CODE` | `T01` (default profil) |

DB berada di app storage, bukan di dalam APK. Saat boot: cek `migrations` dan
`schema_version`; backup DB → `migrate --force` → tulis versi; bila gagal,
tampilkan layar error dan jangan lanjut.

Tanpa queue worker, scheduler, atau FastAPI. Pekerjaan waktu dilakukan saat
boot/sebelum transaksi; jalankan `wal_checkpoint` saat boot dan
`PRAGMA integrity_check` setelah crash.

## 4. No-login risk acceptance (D8)

Android v1 **tanpa login atau PIN aplikasi**. Panel Filament memakai auto-login
owner; layar kasir React langsung terbuka. Ini **risiko yang diterima sadar,
bukan kontrol keamanan**. Android tidak boleh disebut “secure” dalam
dokumentasi.

Siapa pun yang memegang tablet **dalam keadaan unlocked** memperoleh akses
kasir dan admin penuh:

- dapat membuat, membatalkan, dan memproses pesanan sebagai kasir default;
  `cashier_id` tidak membuktikan identitas;
- dapat melihat riwayat, piutang, nama/telepon pelanggan, dan ringkasan
  penjualan;
- dapat memakai panel admin auto-login (7 resource, termasuk stok dan
  piutang);
- dapat menyalin file SQLite lewat ADB/root/backup bila device lock ditembus.
  SQLite **tidak terenkripsi** (tanpa SQLCipher).

Mitigasi yang wajib diuji:

| Mitigasi | Implementasi | Verifikasi |
|---|---|---|
| OS/device lock | PIN/biometric kuat, timeout ≤5 menit | uji lock/unlock |
| Kiosk/DPC | lock task mode/DPC, hanya MinePOS | uji home/back/recents + idle |
| USB/debug | USB debugging off, `allowBackup=false`, tanpa root | `adb`/backup gagal |
| Enkripsi perangkat | Android FBE aktif | `ro.crypto.state=encrypted` |
| `APP_KEY` Android | lokal/non-secret; regenerate per install bila feasible | review sign-off |
| Backup | manual, terenkripsi (age/gpg/platform-equivalent), key di luar perangkat | restore drill |
| Fisik | tidak ditinggal tanpa pengawasan; privacy screen | checklist shift |
| Lost device | MDM remote wipe; data dianggap bocor | runbook lost-device |

Residual risk: logout bukan security boundary karena auto-login owner;
“auto-lock app” bukan mitigasi karena auto-login langsung membukanya kembali.
Kontrol yang diuji adalah lock OS dan kiosk/DPC.

**Sign-off wajib** sebelum rilis Android: produk/operator/teknis, tanggal,
cakupan “menerima risiko no-login”, kedaluwarsa +6 bulan. Gate G-SEC-01/G7.
Metode kiosk/DPC (MDM vs lock task manual) masih `[PERLU KEPUTUSAN: Security]`.

## 5. Filament whitelist Android

Panel Android memakai registrasi eksplisit, tanpa `discover*`
(`AdminPanelProvider::androidComponents()`):

| Jenis | Keep | Cut / read-only |
|---|---|---|
| Resource | `CategoryResource`, `MenuResource` (image hidden), `StockResource`, `StockAdjustmentResource`, `ReceivableResource`; `OrderResource`, `CashierHistoryResource` (read-only) | `CafeTableResource`, `UserResource`, `AsosiatifMenuResource`, `KlasterisasiBahanBakuResource`, `KlasterisasiMenuResource`, `PrediksiBahanBakuResource`, `PrediksiMenuResource` |
| Page | `Dashboard` (5 widget), `CafeProfileSettingsPage` (text-only), `AboutSettingsPage`, `DataminingSnapshotPage` (read-only) | `ExportReports`, `ReceiptSettingsPage` |
| Widget | `DashboardStatsWidget`, `PenjualanChartWidget`, `PemakaianBahanBakuWidget`, `TopMenuWidget`, `TopBahanBakuWidget` | 22 widget mining + `AccountWidget` |

Catatan:

- `MenuForm` `FileUpload('image')` hidden; `CafeProfileSettingsPage`
  `logo_path`/`hero_path` hidden.
- `OrderResource` hanya list, tanpa edit/delete.
- `DataminingSnapshotPage` hanya menampilkan `summary`/`tables` terakhir yang
  tersedia (read-only), tanpa chart spec, gambar chart, tombol run, atau UI
  export/import.
- Bila Filament gagal performance gate, ICU build tidak tersedia, atau ada
  path yang memanggil image processing, aktifkan `admin-lite`.

## 6. Fitur yang dipotong

| Fitur | Alasan |
|---|---|
| Customer web `/pelanggan/*` dan customer API `/api/pesanan*` | server-only; route tidak didaftarkan dan diblokir middleware |
| Struk digital publik dan WhatsApp | route/print/PDF cut; `receipt_token` tetap dibuat untuk import ke VPS |
| Upload gambar menu/logo/hero | bundle Android tanpa `gd`/`imagick`/`exif`; image processing tidak dipanggil |
| Upload bukti QRIS | tidak ada object storage; QRIS manual accept tetap ada |
| Export XLSX dan queue export | tanpa worker/queue; export di VPS/Vercel |
| Data mining run | tanpa FastAPI/queue; hanya snapshot read-only |
| QR meja | `CafeTableResource` cut |
| User management | `UserResource` cut |
| Printer thermal | tidak ada printer di semua profil |

Data mining tetap server-side. Spike Chaquopy (numpy/scikit-learn/mlxtend) tidak
menjadi bagian target v1; dokumen historisnya ada di
[`docs/archive/nativephp-cut-features.md`](../archive/nativephp-cut-features.md).

## 7. Database, backup, dan migrasi

- Satu tablet, satu writer. Jangan membuka database yang sama dari dua
  perangkat atau menyalin file saat aplikasi menulis.
- Backup memakai `VACUUM INTO` ke app storage, lalu **enkripsi** dengan
  age/gpg atau platform-equivalent sebelum keluar perangkat. Private key
  disimpan offline.
- Frekuensi: mingguan + sebelum update APK. Retensi 7 harian/4 mingguan/12
  bulanan. Uji restore di perangkat fisik.
- Backup tanpa uji restore bukan backup.
- Android tidak memakai sync dua arah pada v1. Migrasi ke VPS:
  `offline:export`/`offline:import` dijalankan di VPS; UI Android cut.
  Opsi aman lain: salin file SQLite hanya bila versi aplikasi/skema sama,
  verifikasi checksum + `PRAGMA integrity_check` + `foreign_key_check`, lalu
  `migrate --force` dan smoke.
- Enkripsi backup dan SQLite adalah dua hal berbeda. Jangan mengklaim SQLite
  terenkripsi.

## 8. Performance dan rilis

Performance gate di tablet Android 13+/4 GB:

| Metrik | Ambang |
|---|---|
| Cold start | ≤ 8 detik |
| Menu 100 item | ≤ 1,5 detik |
| Order 5 item | ≤ 1,5 detik p95 |
| Dashboard | ≤ 3 detik |
| Filament list 100 baris | ≤ 3 detik |
| RSS | ≤ 512 MB |
| Shift 8 jam | tanpa ANR |
| Query utama DB 100k order | < 500 ms |

Rilis:

```bash
php artisan native:build android
apksigner verify --print-certs <apk>
zipalign -c -P 16 <apk>
```

16 KB page size: `zipalign -c -P 16` dan pemeriksaan ELF alignment wajib.
Jangan rilis bila native library belum align.

Update APK: naikkan `versionCode`, package id tetap, data tidak dihapus.
Backup dulu, uji update, lalu rollback ke APK sebelumnya bila gagal.

## 9. Status gate

| Gate | Status | Blocker |
|---|---|---|
| P7-00 dependency NativePHP | **BELUM** | `composer.json`/`composer.lock` belum memuat paket |
| P7-01 preflight | PASS manifest-level | artifact/installed `[PERLU VERIFIKASI]` |
| PHP 8.4 host + pin 8.4.28 | **BLOCKED** | host 8.5.12; butuh PHP 8.4 |
| ICU/intl artifact | **CONDITIONAL** | buktikan `php -m` setelah install |
| Build APK + sign | **BLOCKED** | SDK/NDK/JDK + perangkat |
| Device performance | **BLOCKED** | perangkat fisik |
| No-login sign-off | **BELUM** | tanda tangan produk/operator/keamanan |
| 16 KB alignment | **BELUM** | APK nyata |
| Live install | **TIDAK ADA** | belum ada APK |

Dokumen ini tidak mengklaim ada build APK, instalasi perangkat, lulus
performance gate, atau verifikasi kiosk/DPC.
