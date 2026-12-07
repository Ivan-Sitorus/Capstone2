# Risk acceptance Android no-login (D8)

Status: **BELUM DITANDATANGANI — ANDROID BLOCKED.**
Owner: Security + Tech Lead. Last verified: 2026-12-07.

Dokumen ini adalah lembar **risk acceptance operasional** untuk keputusan D8:
Android v1 tidak memakai login/PIN aplikasi dan mengandalkan lock OS/DPC.
Dokumen ini bukan kontrol keamanan, bukan bukti bahwa Android aman, dan tidak
boleh dipakai untuk menyebut Android “secure”.

Android saat ini **BLOCKED**: `nativephp/mobile` belum terpasang, belum ada
APK, belum ada perangkat Android 13+ yang diuji, dan belum ada tanda tangan
sign-off. Lihat [`../deployment/android.md`](../deployment/android.md) dan
[`threat-model.md`](threat-model.md).

## 1. Keputusan yang diminta

Pemilik produk/operator dan teknis menerima bahwa pada Android v1:

1. Tidak ada login, PIN, atau biometric aplikasi.
2. Siapa pun yang memegang tablet **dalam keadaan unlocked** memiliki akses
   penuh sebagai owner, termasuk panel admin yang di-whitelist.
3. `logout` bukan security boundary. Route `/logout` di Android hanya
   mengarahkan kembali ke dashboard tanpa menghapus sesi; request berikutnya
   akan auto-login owner lagi.
4. Kontrol keamanan yang diuji adalah **lock OS/DPC**, bukan lock internal
   aplikasi. “Auto-lock aplikasi” bukan mitigasi karena auto-login langsung
   membukanya kembali.
5. SQLite lokal **tidak terenkripsi** dan `APP_KEY` Android bersifat
   lokal/non-secret yang dapat diekstrak dari APK. FBE hanya melindungi saat
   perangkat terkunci; FBE bukan enkripsi aplikasi.
6. Risiko ini diterima hanya untuk satu tablet operasional dengan akses fisik
   terbatas, bukan untuk perangkat publik/multi-user.

Jika salah satu kondisi tidak dapat dipenuhi, Android **tidak boleh dirilis**.

## 2. Ruang lingkup dan status saat ini

| Item | Status |
|---|---|
| Profil | `android`, satu tablet, Android 13+ (API 33+), arm64, RAM 4 GB |
| NativePHP | belum terpasang; P7-00/P7-02 belum |
| Preflight P7-01 | **CONDITIONAL** — registry/manifest OK; artefak terpasang (`php -v`/`php -m`) belum diverifikasi |
| APK release | **BLOCKED** — belum dibangun, belum ditandatangani, belum diuji |
| Perangkat fisik | belum tersedia; tidak ada uji lock/DPC/FBE/ADB |
| Sign-off | **BELUM ADA** |
| Gate | G-SEC-01/G7 belum lulus |

Kode yang relevan:

- `app/Http/Middleware/AndroidOwnerLogin.php` — auto-login owner ke guard
  `web` dan `admin`, audit `device.auto_login`, skip eksplisit untuk `api/*`,
  health, dan cron.
- `app/Providers/Filament/AdminPanelProvider.php` — panel Android memakai
  whitelist eksplisit (`androidComponents`), `AndroidOwnerLogin`,
  `AuthenticateSession`, dan `EnsurePasswordChanged`; tanpa auto-discovery.
- `config/profiles.php` — Android mematikan `customer_web`, `customer_api`,
  `receipt`, `qris_proof`, `image_upload`, `queue`, `scheduler`, dan `auth`.
- `config/session.php` — Android memakai session database, lifetime 720 menit,
  `encrypt=true`, `secure=false`.
- `routes/web.php` — route login/reset/recovery tidak didaftarkan di Android;
  `/logout` adalah route aman yang tidak menghapus sesi.

Bukti P3-04c menunjukkan fallback auth Android route-safe: `/kasir/login` 404,
`/logout` 302 ke dashboard tanpa mengubah session ID, dan
`/kasir/auth-unavailable` 503 tanpa form. Ini **bukan** pengganti login; ini
hanya mencegah error 500 saat auto-login gagal.

## 3. Eksposur bila tablet terbuka

- Membuat, membatalkan, atau memproses pesanan sebagai kasir default;
  `cashier_id` tidak membuktikan identitas.
- Melihat riwayat, piutang, nama/telepon pelanggan, dan ringkasan penjualan.
- Memakai panel admin owner yang di-whitelist (stok, piutang, sebagian
  resource read-only).
- Menyalin file SQLite lewat ADB/root/backup bila lock perangkat ditembus.
- Mengubah data bisnis tanpa jejak identitas selain “owner perangkat”; audit
  `device.auto_login` mencatat perangkat, bukan orang.

Tidak termasuk eksposur Android v1: route pelanggan `/pelanggan/*`, customer
API `/api/pesanan*`, struk publik, upload QRIS/gambar, export, dan menjalankan
data mining. Route tersebut tidak didaftarkan atau dimatikan capability;
kebocoran route harus dianggap bug dan menghentikan rilis.

## 4. Risiko yang diterima

| ID | Risiko | Dampak | Kontrol kompensasi | Kondisi penerimaan | Residual |
|---|---|---|---|---|---|
| AR-01 | Tanpa login/PIN aplikasi | Siapa pun yang memegang tablet unlocked = owner | Lock OS kuat, timeout ≤5 menit, kiosk/DPC, pengawasan fisik | Perangkat hanya untuk operasional, akses fisik terbatas | Akses penuh saat unlocked |
| AR-02 | Auto-login owner ke panel admin | Ubah stok/piutang, lihat PII | Whitelist resource, `AuthenticateSession`, audit auto-login, lock OS | Panel Android hanya resource yang disetujui; tidak ada user management | Admin lokal penuh |
| AR-03 | SQLite plaintext | Baca data bila file didapat | FBE, sandbox app, USB debug off, `allowBackup=false`, backup terenkripsi | Tidak ada klaim enkripsi SQLite; tidak ada SQLCipher v1 | File DB dapat dibaca dengan akses filesystem |
| AR-04 | `APP_KEY` Android dapat diekstrak dari APK | Dekripsi session/cookie lokal; bukan akses server | Key lokal/non-secret; jangan pakai key server; preferensi generate per-install | Tidak ada secret server di APK; key tidak sama dengan VPS/Vercel | Key dapat diekstrak |
| AR-05 | Logout bukan security boundary | Sesi terbuka lagi otomatis | Lock OS/DPC; tidak mengandalkan logout | UI menjelaskan logout bukan pengaman | Sesi tetap aktif |
| AR-06 | Backup lokal berisi PII | Kebocoran bila backup dicuri | Backup manual terenkripsi, key offline, checksum, restore drill | Backup belum keluar perangkat sebelum dienkripsi | Backup tidak terenkripsi = tidak boleh |
| AR-07 | Tidak ada remote wipe bawaan | Data tetap ada bila hilang | MDM/DPC remote wipe; enkripsi perangkat | MDM terpasang dan diuji sebelum rilis | Tanpa MDM, perangkat hilang = data dianggap bocor |

**Residual risk utama:** tablet unlocked = akses kasir/admin penuh. Tidak ada
kontrol aplikasi yang mengurangi ini; hanya lock OS/DPC dan pengawasan fisik.

## 5. Persyaratan lock perangkat dan kiosk

Semua item wajib lulus sebelum sign-off. `[PERLU VERIFIKASI]` sampai ada
perangkat/APK.

| Persyaratan | Target | Cara verifikasi |
|---|---|---|
| Android | 13+ (API 33+), arm64, RAM 4 GB | `adb shell getprop ro.build.version.sdk` ≥33 |
| Lock screen | PIN/biometric kuat; timeout ≤5 menit; lock saat boot | Uji manual + kebijakan MDM |
| FBE | aktif | `adb shell getprop ro.crypto.state` = `encrypted`; `ro.crypto.type` = `file` |
| Kiosk/DPC | lock task/DPC, hanya MinePOS; home/back/recents diblokir; idle kembali ke lock OS | Uji tombol + idle; `adb shell dumpsys device_policy` untuk device owner/DPC |
| USB/debug | USB debugging off, developer options off, unknown sources off | `adb shell settings get global adb_enabled` = 0; `development_settings_enabled` = 0 |
| Backup | `allowBackup=false`; `adb backup` gagal | Cek manifest/APK + uji `adb backup` |
| Root | tidak ada root/custom ROM | Pemeriksaan perangkat/MDM |
| Screen privacy | privacy screen/visibility terbatas di area kasir | Checklist shift |
| Fisik | tidak ditinggal tanpa pengawasan; tersimpan saat tutup | Checklist shift |
| MDM/remote wipe | terdaftar, locate/erase berfungsi | Uji perangkat (bukan produksi) |
| APK | release build, signature valid, versi/hash dicatat | `apksigner verify --print-certs`; hash SHA-256 |
| Route cut | `/pelanggan/*` dan `/api/pesanan*` 404/tidak ada | HTTP probe di APK/perangkat |
| Admin whitelist | hanya resource/page yang disetujui | Review panel + uji akses |

Catatan: `adb backup` sudah deprecated di Android 12+ dan dapat berbeda antar
vendor. Jika command tidak tersedia, verifikasi `allowBackup=false` dari
manifest APK dan uji ekstraksi dengan tool vendor/MDM. Jangan menganggap
ketiadaan command sebagai bukti aman.

## 6. `APP_KEY` Android

- `APP_KEY` Android adalah **lokal/non-secret**, bukan server secret.
- Nilainya dapat diekstrak dari APK atau app storage pada perangkat
  root/debug. Ini diterima bersama D8.
- Preferensi: generate per-install dan simpan di app storage/Keystore; jika
  tidak feasible, key di-bake saat build dan dicatat sebagai accepted risk.
- Jangan memakai `APP_KEY` VPS/Vercel yang sama. Jangan menaruh token Turso,
  kredensial S3/R2, mail, `CRON_SECRET`, atau `DATAMINING_API_KEY` di APK.
- Sebelum rilis, buktikan:
  1. key Android berbeda dari key server;
  2. tidak ada secret server di APK;
  3. metode generate (per-install vs baked) tercatat di sign-off;
  4. rotasi/regenerate tidak memerlukan server.
- Jika `APP_KEY` Android bocor, dampaknya lokal (session/cookie lokal), bukan
  akses database server. Tetap perlakukan sebagai insiden perangkat dan
  lakukan rebuild/reinstall bersih.

## 7. SQLite tidak terenkripsi

- v1 **tidak** memakai SQLCipher. `database.sqlite` adalah file SQLite
  plaintext; header file `SQLite format 3` dapat dibaca tanpa kunci.
- FBE hanya melindungi saat perangkat terkunci dan **tidak** melindungi saat
  perangkat unlocked/root. FBE bukan enkripsi aplikasi.
- Backup harus dienkripsi terpisah sebelum keluar perangkat (age/gpg atau
  platform-equivalent), dengan key di luar perangkat.
- Bukti P9-04: `PRAGMA cipher_version` kosong dan header file SQLite plaintext
  pada sampel repo; lihat `.omo/evidence/P9-04/sqlite-plaintext-pragma.txt`.
- Jangan menulis “SQLite terenkripsi” di materi rilis, UI, atau dokumen lain.

## 8. Lost device dan insiden

Ringkasan; prosedur lengkap di [`incident-response.md`](incident-response.md).

1. Segera gunakan MDM untuk locate/lock/erase; jika tidak ada MDM, anggap
   perangkat dan data di dalamnya bocor.
2. Jika perangkat hilang dalam keadaan unlocked, anggap akses kasir/admin
   penuh; jangan menunggu konfirmasi.
3. Catat waktu, asset ID, versi APK, metode lock, status MDM, dan tindakan.
4. Jika backup terenkripsi berada di perangkat atau key backup pernah ada di
   perangkat, anggap backup tersebut bocor; buat key baru dan enkripsi ulang
   backup yang disimpan.
5. Ganti perangkat; restore hanya dari backup terenkripsi yang terverifikasi;
   jalankan smoke dan review sign-off.
6. Jika owner email sama dengan akun server, periksa `audit_events` dan reset
   kredensial server yang relevan. Android sendiri tidak punya token server.
7. Jangan hapus bukti sebelum incident ticket selesai.

## 9. Checklist sign-off

### 9.1 Prasyarat teknis

- [ ] APK release build tersedia; versi, hash SHA-256, dan signature dicatat.
- [ ] Perangkat Android 13+ (API 33+) terdaftar dengan asset ID.
- [ ] Lock OS aktif, timeout ≤5 menit, PIN/biometric kuat.
- [ ] Kiosk/DPC/lock task diuji: home/back/recents diblokir, idle kembali ke lock.
- [ ] FBE aktif (`ro.crypto.state=encrypted`).
- [ ] USB debugging/developer options/unknown sources off.
- [ ] `allowBackup=false`; uji backup gagal.
- [ ] Tidak ada root/custom ROM.
- [ ] MDM remote wipe diuji.
- [ ] Panel admin whitelist direview; tidak ada user management/export/mining.
- [ ] Route pelanggan dan customer API tidak tersedia di APK final.
- [ ] `device.auto_login` tercatat di `audit_events`/log.
- [ ] `APP_KEY` Android berbeda dari key server; tidak ada secret server di APK.
- [ ] SQLite plaintext dan FBE limitation dipahami; tidak ada klaim enkripsi.
- [ ] Backup terenkripsi + restore drill berhasil.
- [ ] Lost-device drill/tabletop dilakukan.

### 9.2 Pernyataan pemahaman

- [ ] Saya memahami tidak ada login/PIN aplikasi.
- [ ] Saya memahami tablet unlocked = akses kasir/admin penuh.
- [ ] Saya memahami logout bukan security boundary.
- [ ] Saya memahami SQLite tidak terenkripsi dan `APP_KEY` dapat diekstrak.
- [ ] Saya memahami Android tidak boleh disebut “secure”.
- [ ] Saya memahami risiko ini berlaku hanya untuk satu tablet dengan akses
      fisik terbatas.
- [ ] Saya memahami sign-off kedaluwarsa dan harus direview ulang.

### 9.3 Tanda tangan

| Peran | Nama | Keputusan | Tanggal | Tanda tangan |
|---|---|---|---|---|
| Product/Operator |  | Terima / Tolak |  |  |
| Security/Tech Lead |  | Terima / Tolak |  |  |
| Technical/Android |  | Terima / Tolak |  |  |

Sign-off sah hanya jika ketiga peran menandatangani, tanggal diisi, dan
lampiran bukti (APK/hash, device, uji lock, backup) tersedia. Dokumen ini
**tidak** memberi persetujuan otomatis jika salah satu baris kosong.

## 10. Masa berlaku, review, dan pencabutan

- Masa berlaku: **6 bulan** dari tanggal sign-off (`Berlaku sampai: ____`).
- Review wajib lebih awal jika terjadi:
  - APK dibangun ulang atau versi Android berubah;
  - metode kiosk/MDM berubah;
  - perangkat hilang/dicuri atau insiden keamanan;
  - ada tablet kedua/multi-user;
  - route pelanggan/API diaktifkan di Android;
  - PIN/login/biometric atau SQLCipher ditambahkan;
  - perubahan arsitektur/auth yang memengaruhi D8.
- Sign-off yang kedaluwarsa berarti Android **BLOCKED** sampai review baru.
- Pencabutan: Product/Operator atau Security dapat mencabut kapan saja dengan
  catatan tertulis; rilis Android ditahan sampai risiko diterima ulang.
- Dokumen ini tidak mengubah plan. Keputusan D8 tetap berlaku sebagai
  exception sementara, bukan default permanen.

## 11. Status saat ini

| Item | Status |
|---|---|
| Keputusan arsitektur D8 | Tercatat |
| Sign-off operasional | **BELUM ADA** |
| APK/perangkat | **BLOCKED** |
| Uji lock/DPC/FBE/backup | **BELUM** |
| Review berikutnya | Setelah P7-00/P7-02/P7-09 atau paling lambat 6 bulan setelah sign-off |
