# Deployment Android (`android`)

Status: **toolchain terpasang; debug APK terbangun dan terverifikasi secara
statis; verifikasi on-device masih pending.** Tidak ada perangkat yang terpasang
saat P7-02, jadi dokumen ini **tidak** mengklaim aplikasi berjalan, ter-install,
atau lulus performance gate.

Target: satu tablet **Samsung Galaxy Tab A7 Lite** (SM-T220/SM-T225), arm64,
**RAM 3 GB**, Android 13+ (unit harus sudah di Android 13/14; lihat §7),
NativePHP for Mobile 4.9.0, PHP 8.4.28 bundled.

Bukti P7-02 ada di `.omo/evidence/P7-02/summary.md` (lokal, tidak di-commit).
Android 10–12 **tidak didukung** oleh support policy NativePHP dan tidak dapat
meng-install APK ini karena `minSdk 33`.

## 1. Status terukur (P7-02)

Build dan pemeriksaan berikut **sudah** dilakukan dan hasilnya dapat dilacak ke
`.omo/evidence/P7-02/`:

| Item | Hasil | Bukti |
|---|---|---|
| Toolchain | Ter-provision di `C:\dev\toolchains\android`; total 3,44 GiB, 37 menit | `env.ps1`; provisioning P7-02 (toolchain di luar repo) |
| Runtime install | `native:install android --with-icu` exit 0; binary release 4.2.2 | `native-install.log` |
| Pin runtime | `nativephp.lock` → PHP 8.4.28, `icu: true` | file repo |
| Plugin | `nativephp/mobile-ui` 0.11.0 terdaftar; WebView renderer ada di dex | `summary.md` §4 |
| Frontend | `axiosAdapter()` aktif hanya saat `MODE === 'android'`; build web identik baseline | `build-web*.log`, `manifest-*.json` |
| Build APK debug | 222.452.389 byte, `com.minepos.pos`, arm64-v8a | `gradle-assemble-debug.log` |
| Verifikasi artefak | `zipalign -c -P 16` OK; `apksigner verify` OK; PHP 8.4.28 + ICU ada di `libphp_wrapper.so` | `summary.md` §7 |

Status ringkas: **build PASS (statis), runtime device PENDING.** Jangan
meningkatkan status ini menjadi “live”, “tested”, atau “performance PASS” tanpa
hasil dari perangkat.

## 2. Toolchain

Environment hanya berlaku per sesi PowerShell; script tidak mengubah registry
atau environment sistem.

| Komponen | Versi / path |
|---|---|
| PHP build host | **8.4.28 NTS** (VC++ 2022 x64), `C:\dev\toolchains\android\php84\php.exe` |
| JDK | **Temurin 17.0.21.1+2**, `JAVA_HOME=C:\dev\toolchains\android\jdk17` |
| SDK | `ANDROID_HOME=C:\dev\toolchains\android\sdk` |
| SDK platform | **android-36** (compileSdk 36) |
| build-tools | **36.0.0** |
| platform-tools / adb | **37.0.3** / adb 1.0.41 |
| NDK | **27.0.12077973** |
| CMake | **3.22.1** |
| cmdline-tools | 24.0.0 |
| Gradle | 8.14.5 (wrapper; diunduh sekali) |
| 7-Zip | **26.04**, `C:\dev\toolchains\android\7zip\7z.exe` |
| Env script | `C:\dev\toolchains\android\env.ps1` |

Sumber environment:

```powershell
. C:\dev\toolchains\android\env.ps1
$env:NATIVEPHP_7ZIP_LOCATION = 'C:\dev\toolchains\android\7zip\7z.exe'
adb version
```

Dua gotcha yang wajib:

- PHP 8.4 di host ini tidak punya CA bundle default. Setiap perintah PHP yang
  mengambil HTTPS harus diberi
  `-d curl.cainfo=C:\dev\toolchains\android\php84\cacert.pem`
  `-d openssl.cafile=C:\dev\toolchains\android\php84\cacert.pem`.
- `NATIVEPHP_7ZIP_LOCATION` wajib diarahkan ke 7-Zip 26.04 di atas. Default
  `C:\Program Files\7-Zip\7z.exe` tidak ada di host ini.

## 3. Paket dan runtime

| Komponen | Nilai |
|---|---|
| `nativephp/mobile` | **4.9.0** |
| `nativephp/mobile-ui` | **0.11.0** |
| Binary Android | release **4.2.2** (artifact PHP 8.4.28 ICU) |
| Pin | `nativephp.lock`: `{ "php": { "version": "8.4.28", "icu": true } }` |
| Provider | `app/Providers/NativeServiceProvider.php` (v4.9) |
| Plugin provider | `\Native\Mobile\UI\NativeUIServiceProvider::class` |
| Bridge | `NativeUI.Theme.Set`, `NativeUI.Transition.Set` |

Catatan provider: NativePHP 4.9.0 memakai
`app/Providers/NativeServiceProvider.php`. Nama `NativeAppServiceProvider.php`
dari plan lama **tidak ada** di versi ini; jangan membuat file itu.

Install runtime (sekali per checkout; bukti: `native-install.log`):

```powershell
. C:\dev\toolchains\android\env.ps1
$env:NATIVEPHP_7ZIP_LOCATION = 'C:\dev\toolchains\android\7zip\7z.exe'
$php = 'C:\dev\toolchains\android\php84\php.exe'

& $php -d curl.cainfo=C:\dev\toolchains\android\php84\cacert.pem `
      -d openssl.cafile=C:\dev\toolchains\android\php84\cacert.pem `
      artisan native:install android --with-icu --no-interaction --force

& $php artisan vendor:publish --tag=nativephp-plugins-provider
& $php artisan native:plugin:register nativephp/mobile-ui --no-interaction
& $php artisan native:plugin:list
```

`native:plugin:list` harus menampilkan `nativephp/mobile-ui` 0.11.0 dengan
Android **Yes**. `native:debug` (setelah install) menampilkan package 4.9.0,
host PHP 8.4.28, embedded PHP 8.4.28, dan plugin 0.11.0.

## 4. Build APK: jalur yang benar-benar bekerja

**Realita NativePHP 4.9.0:** tidak ada CLI Android debug build.

| Perintah | Perilaku 4.9.0 di Windows |
|---|---|
| `native:build` | iOS-only; langsung menolak non-macOS (`requires macOS`) |
| `native:package` | Android packaging; `--build-type` hanya menerima `release` atau `bundle` |
| `native:run --build=debug` | Berhenti pada “No connected Android devices” **sebelum** build |

Jalur yang dipakai P7-02 dan harus diulang:

1. `native:package android --build-type=release` menjalankan
   `prepareAndroidBuild()` (app id, konfigurasi ICU, version, `local.properties`,
   Laravel bundle, kompilasi plugin) dan Gradle release. Ini juga mengunduh /
   mengompilasi dependency Gradle/NDK. Waktu terukur: **20m 54s**.
2. `gradlew assembleDebug --no-daemon` membangun varian debug dari project yang
   sudah disiapkan. Waktu terukur: **6m 56s**.

Jangan memakai APK release by-product dari langkah 1 sebagai deliverable; APK
itu ditandatangani dengan debug keystore lokal. Deliverable P7-02 adalah
`app-debug.apk`.

### 4.1 Prasyarat `.env` (build-only)

`.env` dibaca saat bundling. Backup `.env` dulu, lalu set untuk build:

```
APP_PROFILE=android
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local
SESSION_SECURE_COOKIE=false
NATIVEPHP_APP_ID=com.minepos.pos
```

Nilai-nilai ini **terbukti ikut masuk** ke `assets/laravel_bundle.zip` P7-02
(`APP_ENV=local` dan `APP_DEBUG=false` berasal dari `.env` repo saat itu).
Kembalikan `.env` setelah build. Tidak ada `.env` yang di-commit.

### 4.2 Urutan perintah

```powershell
. C:\dev\toolchains\android\env.ps1
$env:NATIVEPHP_7ZIP_LOCATION = 'C:\dev\toolchains\android\7zip\7z.exe'
$php = 'C:\dev\toolchains\android\php84\php.exe'

# Frontend harus dalam mode Android SEBELUM bundle dibuat.
# Mode ini mengaktifkan axiosAdapter(); build web biasa tidak berubah.
npm run build -- --mode=android

# Keystore lokal untuk langkah packaging (bukan upload key).
$ks = Join-Path $env:TEMP 'nativephp-debug.keystore'
keytool -genkeypair -v -keystore $ks -storepass android -alias androiddebugkey `
  -keypass android -keyalg RSA -keysize 2048 -validity 10000 `
  -dname "CN=Android Debug,O=Android,C=US"

# Menjalankan prepare/bundle/plugin/Gradle. ~21 menit pada build pertama.
& $php artisan native:package android --build-type=release `
  --keystore=$ks --keystore-password=android `
  --key-alias=androiddebugkey --key-password=android --no-interaction

# Varian debug dari project yang sudah disiapkan. ~7 menit.
Set-Location nativephp\android
.\gradlew.bat assembleDebug --no-daemon
Set-Location ..\..
```

**Caveat composer:** `native:package` secara internal menjalankan
`composer install --no-dev --no-interaction` dan
`composer dump-autoload --optimize --classmap-authoritative` di direktori
sementara sekali pakai (`C:\temp\<timestamp>`). Ini bagian dari bundle step
NativePHP, bukan perubahan dependency repo. `composer.json`, `composer.lock`,
dan `vendor/` repo tidak berubah (hash di `.omo/evidence/P7-02/summary.md` §8).

### 4.3 Artefak

| Field | Nilai |
|---|---|
| Path | `nativephp/android/app/build/outputs/apk/debug/app-debug.apk` |
| Ukuran | **222.452.389 byte** (212,15 MiB) |
| SHA-256 | **`d47fb75c09f05a9e5f7de602aa8be17c6e049f7d303d110e13d72d434dc1bfc5`** |
| Package | **`com.minepos.pos`** |
| versionCode / versionName | **1** / **DEBUG** |
| minSdk / targetSdk / compileSdk | **33** / **36** / 36 |
| ABI | **arm64-v8a only** |
| Label | MinePOS |
| Signer | `CN=Android Debug, O=Android, C=US`; cert SHA-256 `5df736e9b4a5845271a1ead0a54ad18ace7ee27562464fd69acf5e44e50fabd7` |

### 4.4 Pemeriksaan statis yang sudah lulus

- `zipalign -c -P 16 -v 4 app-debug.apk` → `Verification successful` (exit 0).
- Kelima `.so` yang dikemas punya `LOAD` segment `Align 0x4000` (16 KB):
  `libandroidx.graphics.path.so`, `libc++_shared.so`,
  `libimage_processing_util_jni.so`, `libphp_wrapper.so`,
  `libsurface_util_jni.so`.
- `libphp_wrapper.so` 43.516.384 byte; PHP 8.4.28 **statically linked**
  (tidak ada executable `php` terpisah di APK). Export `php_embed_init`,
  `php_execute_script`, `php_execute_script_ex`, `php_request_startup`.
- ICU ada di binary: simbol `icudt78_dat` dan `zif_intl_*`; build-defs memakai
  `--enable-intl` dengan ICU arm64-v8a.
- `gd`, `imagick`, `exif` **tidak ada**: 0 simbol `zif_gd_*` / `zif_exif_*` /
  `zif_imagick_*`, `--disable-gd`, dan tidak ada extension `.so`.
- Renderer `mobile-ui` terdaftar di
  `PluginRendererRegistration.kt` (`register("webview", "nativephp/mobile-ui",
  ... WebviewRenderer ...)`) dan class `WebviewRenderer` ditemukan di
  `classes5.dex` / `classes8.dex`.
- `apksigner verify` OK dengan debug certificate.

Pemeriksaan di atas adalah **verifikasi artefak statis**, bukan bukti runtime.
16 KB alignment adalah forward-compatibility; Android 14 di Tab A7 Lite memakai
page 4 KB.

## 5. Kontrak frontend

`resources/js/app.tsx`:

```tsx
const isAndroidBuild = import.meta.env.MODE === 'android';

createInertiaApp({
    ...(isAndroidBuild ? { http: axiosAdapter() } : {}),
    // ...
});
```

`vite.config.js` memuat `nativephpMobile()` dari
`vendor/nativephp/mobile/resources/js/vite-plugin.js`.

Hasil build (P7-02):

| Build | Hasil |
|---|---|
| Web sebelum/sesudah perubahan | manifest **byte-identical** `48b1138b89a417bd1577308803bf551fb3e796ddd225160edd020c629183b0dd` (44 entry) |
| `npm run build -- --mode=android` | manifest `ac53ee104ff0dcb6ff1873eec5a10ae99e0bd969c522ea01f63d8f97d785687c` (45 entry) |
| Delta Android | axios menjadi chunk terpisah `assets/index-D8QPLbqm.js` 59,31 kB dan di-import entry |
| Bundle di APK | `assets/laravel_bundle.zip` berisi manifest Android yang sama byte-for-byte |

`npm run typecheck` dan `npx eslint resources/js/app.tsx vite.config.js` exit 0.
Semua ini bukti build; **belum ada request Inertia/axios yang dijalankan di
WebView**.

## 6. Target perangkat dan performance gate

| Field | Nilai |
|---|---|
| Perangkat | Samsung Galaxy Tab A7 Lite |
| Model | SM-T220 (Wi-Fi), SM-T225 (LTE) |
| OS | ship Android 11; upgradable sampai Android 14 |
| Syarat install | **Android 13+** karena `minSdk 33`; Android 11/12 stock tidak bisa install |
| RAM | **3 GB** |
| SoC | Helio P22T (MT8768T) |
| Layar | 1340×800 |
| ABI | arm64-v8a |

Performance gate di plan ditulis untuk tablet **4 GB**. Perangkat target nyata
adalah **3 GB**. Karena itu:

- jalankan gate apa adanya di Tab A7 Lite 3 GB;
- laporkan angka terukur **apa adanya**;
- jangan menurunkan ambang, mengganti device, atau menyesuaikan hasil supaya
  “lulus”;
- bila hasil 3 GB gagal, tulis FAIL dan aktifkan fallback `admin-lite` atau
  eskalasi keputusan device — jangan mengklaim PASS.

| Metrik | Ambang plan (device 4 GB) |
|---|---|
| Cold start | ≤ 8 detik |
| Menu 100 item | ≤ 1,5 detik |
| Order 5 item | ≤ 1,5 detik p95 |
| Dashboard | ≤ 3 detik |
| Filament list 100 baris | ≤ 3 detik |
| RSS | ≤ 512 MB |
| Shift 8 jam | tanpa ANR |
| Query utama DB 100k order | < 500 ms |

## 7. Perintah verifikasi perangkat (belum dijalankan)

Tidak ada device/emulator saat P7-02. Perintah berikut adalah urutan yang harus
dijalankan di Tab A7 Lite; **belum ada hasil** di dokumen ini.

### 7.1 Sumber environment dan cek device

```powershell
. C:\dev\toolchains\android\env.ps1
adb devices
```

`adb devices` harus menampilkan satu device berstatus `device`, bukan
`unauthorized` atau `offline`.

### 7.2 Install APK

```powershell
$apk = 'nativephp\android\app\build\outputs\apk\debug\app-debug.apk'
(Get-FileHash $apk -Algorithm SHA256).Hash.ToLower()
# harus: d47fb75c09f05a9e5f7de602aa8be17c6e049f7d303d110e13d72d434dc1bfc5
adb install -r $apk
```

### 7.3 Cold start

Launch pertama setelah install melakukan ekstraksi bundle (perkiraan P7-02:
20–30 detik) dan **bukan** angka cold start. Setelah launch pertama selesai:

```powershell
adb shell am force-stop com.minepos.pos
adb shell am start -W -n com.minepos.pos/com.nativephp.mobile.ui.MainActivity
```

`am start -W` mencetak `TotalTime` dan `WaitTime`. Catat nilai apa adanya.

### 7.4 Memory

```powershell
adb shell dumpsys meminfo com.minepos.pos
```

Catat `TOTAL PSS` dan `TOTAL RSS` (mis. dengan
`adb shell dumpsys meminfo com.minepos.pos | Select-String 'TOTAL'`). Bandingkan
dengan ambang 512 MB tanpa penyesuaian.

### 7.5 Log

```powershell
adb logcat -c
# jalankan skenario: launch, navigasi Inertia, request axios, buka dashboard
adb logcat -d -v threadtime > android-logcat.txt
```

Untuk crash spesifik, cari `FATAL EXCEPTION`, `AndroidRuntime`, error bridge
WebView, dan error PHP/intl di file log tersebut.

### 7.6 Cek SQLite dan migrasi

APK debug bersifat debuggable, jadi `run-as` dapat dipakai:

```powershell
adb shell run-as com.minepos.pos ls -l files
adb shell run-as com.minepos.pos ls -l databases
```

Path DB final masih `[PERLU VERIFIKASI]`; jangan menulis path tertentu sebagai
fakta sampai dicek di device. Setelah path ditemukan, cek tabel `migrations`
dan `schema_version` lewat shell aplikasi/tool SQLite yang tersedia.

## 8. Belum diverifikasi (wajib sebelum rilis)

| Item | Status | Bukti yang dibutuhkan |
|---|---|---|
| Install dan launch APK | **PENDING DEVICE** | `adb install -r`, launch pertama, tidak ada crash |
| Filament/Livewire boot di binary ICU | **PENDING DEVICE** | dashboard/admin terbuka tanpa error `intl`; risiko R-02 |
| Navigasi Inertia | **PENDING DEVICE** | pindah halaman tanpa white screen/full reload |
| Bridge axios → PHP | **PENDING DEVICE** | request WebView sampai ke runtime PHP (`127.0.0.1`), tanpa error bridge |
| Path SQLite + migrasi | **PENDING DEVICE** | file DB ditemukan, `migrations`/`schema_version` benar, `migrate --force` aman |
| Cold start dan RAM di 3 GB | **PENDING DEVICE** | `am start -W` dan `dumpsys meminfo` di Tab A7 Lite; laporkan apa adanya |
| Release signing | **PENDING** | upload keystore nyata, `apksigner verify --print-certs` bukan debug cert, kebijakan `versionCode` |

Selain itu, build P7-02 membekukan `APP_ENV=local`. Build rilis harus memakai
`APP_ENV=production`, `APP_DEBUG=false`, ikon/splash nyata (P7-02 memakai
template default), dan `allowBackup` sesuai keputusan security.

## 9. Runtime dan environment Android

Nilai Android di-bake saat build; Android tidak membaca `.env` runtime. Nilai
yang terbukti ada di bundle P7-02:

```
APP_ENV=local
APP_DEBUG=false
SESSION_SECURE_COOKIE=false
FILESYSTEM_DISK=local
QUEUE_CONNECTION=sync
NATIVEPHP_APP_ID=com.minepos.pos
APP_PROFILE=android
```

Target rilis mengubah `APP_ENV` menjadi `production`; sisanya dipertahankan
kecuali keputusan security menentukan lain.

DB berada di app storage, bukan di dalam APK. Saat boot: cek `migrations` dan
`schema_version`; backup DB → `migrate --force` → tulis versi; bila gagal,
tampilkan layar error dan jangan lanjut. Path pasti DB `[PERLU VERIFIKASI]` di
device (lihat §7.6).

Tanpa queue worker, scheduler, atau FastAPI. Pekerjaan waktu dilakukan saat
boot/sebelum transaksi; jalankan `wal_checkpoint` saat boot dan
`PRAGMA integrity_check` setelah crash.

## 10. No-login risk acceptance (D8)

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

## 11. Filament whitelist Android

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

## 12. Fitur yang dipotong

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

## 13. Database, backup, dan migrasi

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

## 14. Rilis dan signing

Status signing saat ini:

- APK debug ditandatangani **debug certificate** (AGP). Boleh untuk uji
  internal, tidak boleh untuk distribusi.
- APK release by-product dari `native:package` juga memakai debug keystore
  lokal. **Jangan ship APK itu.**
- Belum ada upload keystore, kebijakan `versionCode`, atau pembuktian update
  APK.

Langkah rilis yang belum dijalankan:

```bash
# build release dengan upload keystore (di luar repo/secret store)
php artisan native:package android --build-type=release \
  --keystore=<upload.keystore> --keystore-password=<...> \
  --key-alias=<...> --key-password=<...> --no-interaction

apksigner verify --print-certs <apk>   # harus cert upload, bukan debug
zipalign -c -P 16 -v 4 <apk>           # wajib sukses
```

16 KB page size: `zipalign -c -P 16` dan pemeriksaan ELF alignment wajib.
Jangan rilis bila native library belum align.

Update APK: naikkan `versionCode`, package id tetap, data tidak dihapus.
Backup dulu, uji update, lalu rollback ke APK sebelumnya bila gagal.

## 15. Status gate

| Gate | Status | Keterangan |
|---|---|---|
| P7-00 dependency NativePHP | **PASS** | `nativephp/mobile` 4.9.0 + `mobile-ui` 0.11.0 |
| P7-01 preflight | PASS manifest-level | artifact terpasang dan hash-verified di P7-02 |
| PHP 8.4 host + pin 8.4.28 | **PASS** | host 8.4.28 NTS; `nativephp.lock` pin 8.4.28 + ICU |
| ICU/intl artifact | **PASS statis** | `--enable-intl`, `icudt78_dat`, `zif_intl_*`; boot Filament belum diuji |
| Build APK debug | **PASS** | 222.452.389 byte, SHA-256 `d47fb75c…bfc5` |
| Verifikasi artefak statis | **PASS** | zipalign 16 KB, apksigner, PHP/ICU/gd checks |
| 16 KB alignment | **PASS statis** | `zipalign -c -P 16` OK; 5 `.so` LOAD align 0x4000 |
| Device install/launch | **PENDING** | belum ada perangkat |
| Device performance | **PENDING** | belum ada perangkat; target 3 GB |
| Release signing | **PENDING** | baru debug key |
| No-login sign-off | **BELUM** | tanda tangan produk/operator/keamanan |

Dokumen ini tidak mengklaim aplikasi berjalan di device, instalasi perangkat,
lulus performance gate, atau verifikasi kiosk/DPC. Satu-satunya klaim build
adalah artefak APK dan pemeriksaan statis di §4.
