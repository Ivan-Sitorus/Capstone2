# Deployment Android (`android`)

Status: **WAIVED — testing only.** Release APK terpasang, terukur, dan lulus
performance gate yang diuji; kiosk/DPC, production keystore, dan tested
lost-device procedure BELUM (lihat
[`../acceptance.md`](../acceptance.md)). Dokumen ini **tidak** mengklaim
aplikasi aman, tidak mengklaim SQLite terenkripsi, dan tidak menggantikan
tanda tangan risk acceptance di
[`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md).

Target: satu tablet **Samsung Galaxy Tab A7 Lite** (SM-T220/SM-T225), arm64,
**RAM 3 GB** (unit uji terukur **2,82 GB**), Android 13+ (unit uji Android 14),
NativePHP for Mobile 4.9.0, PHP 8.4.28 bundled.

Bukti P7-02 ada di `.omo/evidence/P7-02/summary.md`; bukti perangkat P7-04c,
P7-05, P7-07, dan P7-08 ada di direktori `.omo/evidence/` terkait (lokal, tidak
di-commit). Android 10–12 **tidak didukung** oleh support policy NativePHP dan
tidak dapat meng-install APK ini karena `minSdk 33`.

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

Status ringkas P7-02: **build PASS (statis)**. Untuk status perangkat, lihat
§1.1; jangan menaikkan status menjadi “secure” atau “production-ready”.

### 1.1 Status perangkat terukur (P7-05/P7-08)

| Item | Hasil terukur | Bukti |
|---|---|---|
| Perangkat | Samsung **SM-T225**, Android 14 / SDK 34, security patch **2025-05-01**, RAM **2,82 GB**, arm64-v8a, 1340×800, storage bebas **7 GB** | `.omo/evidence/P7-05/`, `.omo/evidence/P7-08/` |
| Aplikasi | `com.minepos.pos` 1.0.0 / **versionCode 2**; upgrade in-place ke **versionCode 3** lulus, data bertahan | `.omo/evidence/P7-08/summary.md` |
| SDK/ABI | minSdk **33**, targetSdk **36**, **arm64-v8a only** | `aapt2-badging.txt` |
| APK | **222.102.962 byte**, SHA-256 `b5e6448bde8385b7113f84405798d9d79ba54f48b3b3876adedaaecc1466bfc7`; `apksigner` v3 OK | `.omo/evidence/P7-05/`, `.omo/evidence/P7-08/` |
| 16 KB | `zipalign -P 16` sukses pada artefak **ter-install**; semua ELF `LOAD` segment `p_align=0x4000` | `raw/zipalign-check-installed-v3-pulled.txt`, `raw/elf-load-alignment-installed-v3-pulled.txt` |
| Kinerja | Cold start median **562 ms**; first content **±2,0 s**; PSS **191 MB** dashboard / **237 MB** tabel admin terberat; **0 ANR dalam 10 launch** | `.omo/evidence/P7-08/summary.md` §5 |
| Cut list | Customer/API, mining run, user management, QR table, export downloads, receipt settings, admin login, password-reset → **404** | `.omo/evidence/P7-04c/summary.md` |
| Signing | **Development keystore** di `C:\dev\toolchains\android\keystore\`; production key, secret manager, dan kebijakan `versionCode` **belum ada** | `.omo/evidence/P7-05/README.md` |
| Kiosk/DPC | **Belum dikonfigurasi** | §14 |

APK v2 (hash `b5e6…`) adalah artefak yang juga terpasang sebelum upgrade.
Artefak v3 terpasang terakhir berukuran 222.189.175 byte, SHA-256
`4ec4de0983901214628132a7d7bea3d193ccead7acc7fae3613982ae12503019`; file yang
di-pull dari perangkat itulah yang dipakai untuk `zipalign -P 16` dan ELF check.

Ini status build/perangkat, bukan status keamanan. Security posture (no-login,
SQLite plaintext, `APP_KEY` lokal) dan konsekuensinya ada di
[`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md).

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
| RAM | **3 GB** (unit uji terukur **2,82 GB**) |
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

Hasil terukur P7-05/P7-08 (jangan dibulatkan ke arah “lulus”):

| Metrik | Hasil | Status |
|---|---|---|
| Cold start | median **562 ms**; first content **±2,0 s** | **PASS** |
| Dashboard | first content ±2,0 s | **PASS** |
| RSS / PSS | RSS 247 MB dashboard / 297 MB admin; PSS 191 MB / 237 MB | **PASS** |
| Shift tanpa ANR | 0 ANR dalam 10 launch (bukan 8 jam penuh) | **PARSIAL** |
| Menu 100 item, order 5 item, list 100 baris, DB 100k order | tidak diuji (dataset 44 menu / 265 order) | **NOT MEASURED** |

Jangan mengubah “NOT MEASURED” menjadi PASS. Bila skenario skala gagal di
kemudian hari, aktifkan `admin-lite` atau eskalasi keputusan device.

## 7. Perintah verifikasi perangkat (referensi)

Perintah berikut dipakai pada P7-05/P7-08 dan tetap menjadi urutan verifikasi
untuk build berikutnya. Hasil terukur ada di `.omo/evidence/P7-05/` dan
`.omo/evidence/P7-08/`; jangan menjalankan ulang tanpa mencatat output baru.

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

Path DB terukur (P7-08):
`/data/user/0/com.minepos.pos/app_storage/persisted_data/database/database.sqlite`
(dibaca dengan build debuggable sementara; `run-as` menolak build release
non-debuggable). Cek tabel `migrations` dan `schema_version` lewat shell
aplikasi/tool SQLite yang tersedia.

## 8. Sisa verifikasi (wajib sebelum rilis)

Install, launch, path DB, cold start, dan memori sudah diukur di P7-05/P7-08.
Yang **belum** dan tetap menjadi blocker:

| Item | Status | Bukti yang dibutuhkan |
|---|---|---|
| Signing produksi | **BELUM** | keystore produksi milik owner + secret manager + kebijakan `versionCode` (§17) |
| Kiosk/DPC dan remote wipe | **BELUM** | device owner/lock task; uji home/back/recents; uji erase Find My Device/DPC |
| Lock OS dan FRP | **BELUM DIVERIFIKASI** | PIN/password kuat, timeout ≤5 menit, remote lock, FRP aktif |
| USB debugging/developer options off | **BELUM** | ADB dipakai saat pengukuran; status akhir wajib diverifikasi 0 |
| FBE | **BELUM DIUKUR** | `ro.crypto.state`/`ro.crypto.type` di perangkat |
| `allowBackup` manifest final | **BELUM DIAUDIT** | `adb backup` menolak paket release, tetapi flag paket masih memuat `ALLOW_BACKUP`; review manifest |
| Restore backup di perangkat | **BELUM** | export terenkripsi libsodium + restore drill |
| Lost-device drill | **BELUM** | tabletop/uji remote wipe |
| Skenario skala | **NOT MEASURED** | 100 menu, order 5 item, list 100 baris, DB 100k order, shift 8 jam |
| Risk sign-off no-login | **BELUM** | tanda tangan pemilik di [`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md) |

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
tampilkan layar error dan jangan lanjut. Path terukur ada di §7.6.

Tanpa queue worker, scheduler, atau FastAPI. Pekerjaan waktu dilakukan saat
boot/sebelum transaksi; jalankan `wal_checkpoint` saat boot dan
`PRAGMA integrity_check` setelah crash.

## 10. No-login risk acceptance (D8)

Android v1 **tanpa login atau PIN aplikasi**. Panel Filament memakai auto-login
owner; layar kasir React langsung terbuka. Ini **risiko yang diajukan untuk
diterima secara sadar, bukan kontrol keamanan**. Selama pemilik belum
menandatangani [`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md),
risiko **belum diterima**. Android tidak boleh disebut “secure” dalam
dokumentasi.

Siapa pun yang memegang tablet **dalam keadaan unlocked** memperoleh akses
kasir dan admin penuh:

- dapat membuat, membatalkan, dan memproses pesanan sebagai kasir default;
  `cashier_id` tidak membuktikan identitas;
- dapat melihat riwayat, piutang, nama/telepon pelanggan, dan ringkasan
  penjualan;
- dapat memakai panel admin auto-login (resource yang di-whitelist, termasuk
  stok dan piutang);
- dapat menyalin file SQLite lewat ADB/root/backup bila device lock ditembus.
  SQLite **tidak terenkripsi** (tanpa SQLCipher).

Mitigasi yang wajib diuji:

| Mitigasi | Implementasi | Verifikasi |
|---|---|---|
| OS/device lock | PIN/biometric kuat, timeout ≤5 menit | uji lock/unlock |
| Kiosk/DPC | lock task mode/DPC, hanya MinePOS (**belum dikonfigurasi**, §14) | uji home/back/recents + idle |
| USB/debug | USB debugging off, `allowBackup` sesuai keputusan security, tanpa root | `adb`/backup gagal |
| Enkripsi perangkat | Android FBE aktif | `ro.crypto.state=encrypted` |
| `APP_KEY` Android | lokal/non-secret; regenerate per install bila feasible | review sign-off |
| Backup | manual, terenkripsi **libsodium secretstream**, key di luar perangkat (§15) | restore drill |
| Fisik | tidak ditinggal tanpa pengawasan; privacy screen | checklist shift |
| Lost device | Find My Device/FRP atau DPC remote wipe; data dianggap bocor (§16) | runbook lost-device |

Residual risk: logout bukan security boundary karena auto-login owner;
“auto-lock app” bukan mitigasi karena auto-login langsung membukanya kembali.
Kontrol yang diuji adalah lock OS dan kiosk/DPC.

**Sign-off wajib** sebelum rilis Android: pemilik produk/operator, Security/Tech
Lead, dan Technical/Android menandatangani setiap item di
[`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md)
§13, dengan tanggal dan versi dokumen. Gate G-SEC-01/G7. Metode kiosk/DPC
(MDM vs lock task manual) masih `[PERLU KEPUTUSAN: Security]`; sampai
dikonfigurasi, Android tidak boleh dipakai untuk data nyata.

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
| Customer web `/pelanggan/*`, halaman pesanan publik `/pesanan/{order}`, dan customer API `/api/pesanan*` | server-only; route tidak didaftarkan (`order.show`/capability `receipt` false) dan diblokir middleware; `/pesanan/*` 404 |
| Struk digital publik dan WhatsApp | route/print/PDF cut; `receipt_token` sudah dihapus (batch single-UUID); import ke VPS memakai `public_id` UUID v4 |
| Upload gambar menu/logo/hero | bundle Android tanpa `gd`/`imagick`/`exif`; image processing tidak dipanggil |
| Upload bukti QRIS | tidak ada object storage; QRIS manual accept tetap ada |
| Export XLSX | tanpa worker/queue; export streaming sinkron di VPS/Vercel |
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
  libsodium secretstream (`offline:export`, default aktif) sebelum keluar
  perangkat. Kunci 32 byte disimpan offline/di secret manager dan **tidak
  pernah** di perangkat. Lihat §15.
- Frekuensi: mingguan + sebelum update APK. Retensi 7 harian/4 mingguan/12
  bulanan. Uji restore di perangkat fisik.
- Backup tanpa uji restore bukan backup.
- Android tidak memakai sync dua arah pada v1. Migrasi ke VPS:
  `offline:export`/`offline:import` dijalankan di VPS; UI Android cut.
  Manifest/JSONL offline memvalidasi `public_id` UUID v4 (36 karakter) dan
  menolak nilai non-UUID. Opsi aman lain: salin file SQLite hanya bila versi
  aplikasi/skema sama, verifikasi checksum + `PRAGMA integrity_check` +
  `foreign_key_check`, lalu `migrate --force` dan smoke.
- Batch single-UUID (2026-12-17) menghapus `receipt_token` dari
  `create_orders_table`, memakai `public_id` UUID v4 36 karakter, dan menghapus
  `receipt_footer`. Database Android existing dari sebelum batch itu (masih
  memiliki `receipt_token` dan/atau `public_id` ULID) tidak memiliki jalur
  migrasi data atau legacy; reset penuh `migrate:fresh --seed` (atau instal
  ulang/bersihkan data aplikasi pada perangkat testing) diperlukan.
- Enkripsi backup dan SQLite adalah dua hal berbeda. Jangan mengklaim SQLite
  terenkripsi.

## 14. Perlindungan perangkat: lock OS, Find My Device/FRP, DPC/kiosk

Status 2026-12-09: **BELUM DIKONFIGURASI/DIUJI.** Tidak ada OS-level
kiosk/DPC lock pada perangkat uji. Ini blocker sebelum tablet dipakai untuk data
nyata; aplikasi tidak punya login sehingga **satu-satunya kontrol adalah lock
OS/DPC dan pengawasan fisik**.

### 14.1 Lock screen (wajib)

1. Set PIN/password/pattern yang kuat, bukan swipe/none. Biometric boleh
   sebagai pelengkap; PIN/password tetap fallback.
2. Auto-lock ≤5 menit, lock saat tombol power, dan lock saat boot.
3. Hanya pemilik yang memegang kode; jangan dibagikan ke kasir.
4. Uji: lock manual, tunggu timeout, dan reboot — perangkat harus kembali
   terkunci.
5. “Auto-lock aplikasi” **bukan** mitigasi: auto-login owner langsung membuka
   aplikasi lagi. Logout juga bukan security boundary.

### 14.2 Find My Device dan FRP (wajib)

1. Login dengan akun Google/Samsung milik pemilik, bukan akun kasir.
2. Aktifkan **Find My Device** (Google) dan/atau **Samsung Find My Mobile**;
   aktifkan remote locate, lock, dan erase.
3. Pastikan **Factory Reset Protection (FRP)** aktif: setelah factory reset,
   perangkat meminta akun terakhir. Uji pada perangkat uji, bukan produksi.
4. Simpan kredensial dan recovery code di secret manager, **bukan** di tablet.
5. Factory reset menghapus database lokal. Export backup terenkripsi dan
   verifikasi sebelum melakukan reset.

### 14.3 DPC/kiosk (belum dikonfigurasi)

Opsi yang tersedia:

- **DPC/Android Enterprise device owner** lewat MDM: kiosk/lock task yang hanya
  mengizinkan `com.minepos.pos`, memblokir home/back/recents dan notification
  shade sesuai kebijakan, menonaktifkan settings/USB debugging yang tidak
  diperlukan, dan menyediakan remote wipe.
- **Lock task/pinned screen manual**: hanya lapisan UI. Tanpa device owner,
  pengguna dapat keluar dari mode ini; jangan dianggap kiosk penuh.

Langkah sebelum produksi:

1. Pilih MDM/DPC atau lock task; provisioning device owner umumnya memerlukan
   awal yang bersih/factory reset — ikuti dokumentasi MDM.
2. Allowlist hanya `com.minepos.pos`; blokir home/back/recents; set idle agar
   kembali ke lock OS.
3. Nonaktifkan developer options, USB debugging, dan unknown sources.
4. Uji tombol home/back/recents, notification shade, reboot, dan idle. Catat
   hasil di checklist sign-off.
5. Verifikasi device owner, misalnya lewat `adb shell dumpsys device_policy`,
   sebelum tablet diserahkan.

Sampai §14.3 selesai, tablet tetap merupakan perangkat Android biasa dengan
aplikasi terbuka. Jika DPC tidak tersedia, hanya lock OS + pengawasan fisik yang
melindungi; pemilik harus menerima konsekuensinya secara eksplisit di
[`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md)
item S-06.

## 15. Rotasi dan kustodi kunci backup

Backup Android memakai **libsodium secretstream** (`offline:export`, default
aktif) dan kunci 32 byte yang disediakan dari luar. Kunci dapat diberikan lewat
`--key-file` atau environment `MINEPOS_BACKUP_KEY`; `--key-file` diprioritaskan.
File kunci di dalam direktori export atau di dalam app storage **ditolak** oleh
perintah.

### 15.1 Aturan penyimpanan kunci

- Kunci **tidak boleh** berada di tablet, APK, app storage, direktori export,
  repo, log build, tiket, atau chat.
- Simpan di **secret manager** (1Password/Bitwarden/Vault/CI secret store) dan
  satu salinan offline di lokasi fisik berbeda.
- Catat metadata kunci: key ID/tanggal, siapa yang memegang, lokasi salinan, dan
  backup mana yang memakainya. Nilai kunci tidak dicatat.
- `--no-encrypt` hanya untuk debugging lokal; backup nyata wajib terenkripsi.

### 15.2 Rotasi kunci

Rotasi wajib: minimal **setiap 12 bulan**, setelah perangkat hilang/dicuri,
setelah pergantian staf yang memegang kunci, atau bila ada indikasi kunci
bocor.

1. Generate kunci baru di host tepercaya:
   ```bash
   php -r 'echo base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen()), PHP_EOL;' \
     > /secure/offline/minepos-backup-<tanggal>.key
   chmod 600 /secure/offline/minepos-backup-<tanggal>.key
   ```
2. Simpan kunci baru di secret manager + salinan offline; beri label tanggal
   dan pemilik.
3. Enkripsi ulang backup yang masih dipertahankan:
   - restore backup lama ke database sementara di VPS dengan kunci lama;
   - jalankan `offline:export` dengan `--key-file=<kunci-baru>`;
   - verifikasi checksum dan round-trip restore.
   Alternatif: pertahankan kunci lama **hanya** untuk backup lama sampai retensi
   habis, dan jangan memakainya untuk backup baru.
4. Setelah semua backup aktif memakai kunci baru, hentikan pemakaian kunci lama;
   musnahkan salinan lama setelah retensi backup lama berakhir dan catat
   tindakannya.
5. Jika kunci hilang: backup tidak dapat direstore. Export ulang dari perangkat
   selama data masih ada; jika perangkat juga hilang, data dianggap hilang.
6. Jika kunci bocor: anggap semua backup dengan kunci itu **bocor**; rotasi,
   enkripsi ulang, dan buka insiden.

Prosedur restore dan migrasi ke VPS ada di §13 dan
[`../security/incident-response.md`](../security/incident-response.md).

## 16. Prosedur perangkat hilang/dicuri

Jalankan berurutan; jangan menunggu konfirmasi bahwa perangkat benar-benar
hilang.

1. **Klasifikasikan SEV1** bila tablet mungkin unlocked atau berisi PII. Jika
   status lock tidak diketahui, anggap unlocked.
2. **Remote wipe/lock** lewat Find My Device, Samsung Find My Mobile, atau DPC.
   Jika remote wipe belum dikonfigurasi, **anggap data bocor**; tidak ada
   pencabutan akses server-side untuk perangkat Android.
3. **Catat** waktu, asset ID, versi/hash APK, status lock, status MDM, lokasi
   terakhir, dan tindakan yang diambil.
4. **Rotasi kunci backup** (§15). Jika kunci pernah berada di perangkat,
   anggap backup terkait bocor; enkripsi ulang dengan kunci baru.
5. **Restore** hanya dari backup terenkripsi yang terverifikasi: checksum,
   `PRAGMA integrity_check`, `PRAGMA foreign_key_check`, lalu smoke test.
6. **Re-issue terminal identity**: instalasi bersih di perangkat pengganti
   membuat `android.device_id` baru dan bootstrap terminal baru. Tetapkan
   terminal code hanya setelah verifikasi tidak ada writer aktif lain; catat
   perubahan identitas perangkat/terminal.
7. **Audit**: periksa `audit_events`/database untuk order, stok, piutang, atau
   perubahan lain setelah waktu hilang. Jika akun owner Android sama dengan akun
   server, periksa dan reset kredensial server yang relevan.
8. **Ganti perangkat**, jalankan smoke test, lalu perbarui inventory dan
   sign-off.
9. **Jangan hapus bukti** atau melepas perangkat dari MDM sebelum log diekspor.

Ringkasan playbook insiden ada di
[`../security/incident-response.md`](../security/incident-response.md).

## 17. Signing produksi (WAJIB SEBELUM DISTRIBUSI)

**Status: belum dijalankan.** APK yang diuji memakai **development keystore** di
`C:\dev\toolchains\android\keystore\` (password tercatat di
`.omo/evidence/P7-05/README.md`). Keystore itu hanya untuk tablet uji SM-T225.
**Production key, secret manager, dan kebijakan `versionCode` belum
ditetapkan.** APK tidak boleh didistribusikan ke perangkat lain sampai prosedur
ini selesai.

### 17.1 Keystore produksi milik owner

1. Pemilik (bukan developer) membuat keystore di luar repo, di mesin tepercaya:
   ```bash
   keytool -genkeypair -v -keystore minepos-production.jks -alias minepos \
     -keyalg RSA -keysize 4096 -validity 10000 \
     -dname "CN=MinePOS, O=<organisasi>, C=ID"
   ```
   Masukkan password secara interaktif; jangan menaruhnya di shell history.
2. Simpan keystore + password di **secret manager** (1Password/Bitwarden/Vault/
   CI secret store). Buat minimal dua salinan escrow di lokasi terpisah.
3. Jangan commit keystore, jangan taruh di `gradle.properties`, jangan cetak
   password di log build.
4. **Jangan pernah kehilangan kunci.** Android menolak update dengan sertifikat
   berbeda (`INSTALL_FAILED_UPDATE_INCOMPATIBLE`); kehilangan kunci berarti
   uninstall + kehilangan data di setiap perangkat.

### 17.2 Build di CI dari secret store

1. Simpan keystore sebagai secret base64; decode ke file sementara saat build,
   lalu hapus di `finally`/trap.
2. Inject alias dan password sebagai CI secret/env; jangan echo.
3. Build release dengan `native:package android --build-type=release` atau
   `gradlew assembleRelease`, memakai keystore dari secret store.
4. Artefak yang ditandatangani harus berasal dari commit yang tercatat, bukan
   working tree lokal yang tidak bersih.

### 17.3 Kebijakan `versionCode`

- `versionCode` adalah integer **monoton naik**; naikkan untuk **setiap**
  artefak yang keluar dari CI/perangkat. Jangan pernah memakai ulang nilai lama.
- Nilai saat ini: **2** terpasang, **3** diuji untuk upgrade. Rilis berikutnya
  harus **> 3**.
- Naikkan juga `NATIVEPHP_APP_VERSION`/`NATIVEPHP_APP_VERSION_CODE` pada rilis
  yang sama agar `assets/bundle_meta.json` berubah dan runtime mengekstrak
  bundle Laravel baru. Tanpa itu, rebuild dengan identitas sama dapat tetap
  menjalankan payload lama.
- Catat pemetaan `versionCode` → commit → tanggal → hash APK di release log.

### 17.4 Tanda tangani byte yang benar

1. Hasilkan APK release, lalu **strip signature Gradle** yang tidak dipakai
   (mis. `META-INF/MANIFEST.MF|*.SF|*.RSA`) atau gunakan output unsigned.
2. Align **sebelum** signing:
   ```bash
   zipalign -P 16 -f 4 input.apk aligned.apk
   ```
3. Sign dengan skema v3 (minSdk 33, jadi v1 tidak diperlukan):
   ```bash
   apksigner sign --ks <keystore> --ks-key-alias <alias> \
     --v1-signing-enabled false --v2-signing-enabled true \
     --v3-signing-enabled true --out minepos-release.apk aligned.apk
   ```
4. Verifikasi artefak final:
   ```bash
   apksigner verify --print-certs minepos-release.apk
   zipalign -c -P 16 -v 4 minepos-release.apk
   ```
   Semua ELF `LOAD` segment harus `p_align=0x4000` (16 KB). Jangan align ulang
   setelah signing karena akan merusak signature.
5. Catat per rilis: package, `versionCode`/`versionName`, SHA-256 APK, SHA-256
   sertifikat, commit, tanggal, dan penandatangan.

### 17.5 Gate distribusi

Distribusi di luar tablet uji **dilarang** sampai:

- keystore produksi milik owner dibuat dan disimpan di secret manager;
- build CI menandatangani dari secret store tanpa membocorkan password;
- kebijakan `versionCode` monoton ditetapkan dan dicatat;
- artefak final lolos `apksigner verify`, `zipalign -c -P 16`, dan ELF check;
- sign-off no-login di
  [`../security/risk-acceptance-android.md`](../security/risk-acceptance-android.md)
  sudah ditandatangani.

## 18. Status gate

| Gate | Status | Keterangan |
|---|---|---|
| P7-00 dependency NativePHP | **PASS** | `nativephp/mobile` 4.9.0 + `mobile-ui` 0.11.0 |
| P7-01 preflight | PASS manifest-level | artifact terpasang dan hash-verified di P7-02 |
| PHP 8.4 host + pin 8.4.28 | **PASS** | host 8.4.28 NTS; `nativephp.lock` pin 8.4.28 + ICU |
| ICU/intl artifact | **PASS** | `--enable-intl`, `icudt78_dat`, `zif_intl_*`; Filament/Livewire boot terverifikasi di perangkat |
| Build APK debug | **PASS** | 222.452.389 byte, SHA-256 `d47fb75c…bfc5` |
| Verifikasi artefak statis | **PASS** | zipalign 16 KB, apksigner, PHP/ICU/gd checks |
| 16 KB alignment | **PASS** | `zipalign -c -P 16` OK pada artefak ter-install; ELF LOAD `0x4000` |
| Install/launch perangkat | **PASS** | release v2 terpasang di SM-T225; upgrade v2→v3; 10 launch tanpa crash/ANR |
| Performance gate | **PASS terukur (parsial)** | cold start 562 ms, first content ±2,0 s, PSS 191/237 MB; skenario skala dan 8 jam belum diukur |
| Backup terenkripsi | **PASS implementasi** | libsodium secretstream, tests 28 lulus; export/restore di perangkat belum |
| Kiosk/DPC + Find My Device | **BELUM** | belum dikonfigurasi/diuji |
| Release signing produksi | **BELUM** | baru development keystore; §17 wajib |
| No-login sign-off | **BELUM** | menunggu tanda tangan pemilik |

Dokumen ini mengklaim build, instalasi, dan angka perangkat yang tercatat di
`.omo/evidence/`; dokumen ini **tidak** mengklaim aplikasi secure, SQLite
terenkripsi, kiosk aktif, atau distribusi siap.
