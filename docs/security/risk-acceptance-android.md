# Risk acceptance Android no-login (D8) — paket sign-off

Status: **ACCEPTED WITH CONDITIONS (owner, 2026-12-09).** Pemilik menerima
risiko Android no-login S-01..S-13 secara **elektronik dan tertulis**
(“terima risikonya”) dalam percakapan proyek pada 2026-12-09, dengan pemahaman
kiosk/DPC dan keystore produksi wajib dipasang sebelum pemakaian kafe nyata.
Ini adalah **penerimaan elektronik yang dicatat tertulis, bukan dokumen kertas
bertanda tangan**; blok tanda tangan §13.3 tetap **kosong dan tidak
ditandatangani**, dan tidak ada tanda tangan yang dibuat atau nama yang
diturunkan dari username. Aplikasi tetap **testing only** sampai prasyarat
blocking terpenuhi.

| Kontrol dokumen | Nilai |
|---|---|
| ID dokumen | `SEC-ANDROID-D8-RA` |
| Versi | **2.0** |
| Tanggal disiapkan | 2026-12-09 |
| Disiapkan oleh | Lane P7-09 (Security + Tech Lead); isi ditulis agen, bukan tanda tangan |
| Pihak yang harus menandatangani (blok kertas §13.3) | Pemilik produk/operator; Security/Tech Lead; Technical/Android — **tetap kosong** |
| Cakupan | Satu tablet operasional `com.minepos.pos`, Android 13+ (API 33+), arm64-v8a |
| Status | **ACCEPTED (owner, 2026-12-09) — elektronik/tertulis; §13.3 belum ditandatangani** |
| Dasar penerimaan | “terima risikonya” — percakapan proyek, 2026-12-09 (lihat *Acceptance record*) |
| Masa berlaku | 6 bulan dari 2026-12-09 sampai **2027-06-09** (lihat §11) |

> **Pernyataan inti.** Aplikasi Android **tidak diklaim secure**. Tidak ada
> login, PIN, atau biometric aplikasi. Mitigasi yang diandalkan adalah
> **kontrol fisik perangkat** ditambah **lock OS dan DPC/kiosk**; DPC/kiosk
> **belum dikonfigurasi** pada perangkat uji (lihat §6). Siapa pun yang memegang
> tablet dalam keadaan unlocked memiliki akses owner penuh.

Dokumen ini adalah lembar **risk acceptance operasional** untuk keputusan D8,
bukan kontrol keamanan, bukan audit, dan bukan bukti bahwa Android aman. Dokumen
ini tidak boleh dipakai untuk menyebut Android “secure”, “terenkripsi”, atau
“aman untuk data pelanggan”. Lihat juga
[`../deployment/android.md`](../deployment/android.md),
[`threat-model.md`](threat-model.md),
[`incident-response.md`](incident-response.md), dan
[`../adr/0007-android-13-no-login-risk.md`](../adr/0007-android-13-no-login-risk.md).

## Acceptance record

| Field | Nilai |
|---|---|
| Tanggal | **2026-12-09** |
| Acceptor | **Pemilik (owner)** — produk/operator; nama tidak dicatat dan **tidak diturunkan dari username** |
| Diterima | **S-01 s.d. S-13** (seluruh 13 item), mencakup risiko **R-01 s.d. R-12** |
| Kalimat penerimaan | **“terima risikonya”** — pernyataan tertulis pemilik dalam percakapan proyek |
| Kanal | **Penerimaan tertulis dalam percakapan proyek** (melalui asisten) pada 2026-12-09; bukan tanda tangan kertas |
| Pemahaman | Kiosk/DPC dan keystore produksi wajib dipasang sebelum pemakaian kafe nyata |
| Masa berlaku | **2027-06-09** (6 bulan dari 2026-12-09) |
| Review | Wajib lebih awal bila salah satu pemicu §11 terjadi |
| Tanda tangan §13.3 | **Tetap kosong/tidak ditandatangani**; tidak ada tanda tangan yang dibuat dan tidak ada nama yang dikarang |

Ini adalah **electronic acceptance recorded in writing** — penerimaan elektronik
yang dicatat tertulis — bukan dokumen kertas bertanda tangan dan bukan tanda
tangan digital. Tidak ada nama penandatangan yang dikarang; identitas cukup
“owner” sesuai pernyataan tertulis pemilik.

## Preconditions before real café use (BLOCKING)

> **BLOCKING — wajib sebelum pemakaian kafe nyata.** Sampai ketiga prasyarat di
> bawah terpenuhi dan diverifikasi, aplikasi **hanya untuk testing** dan
> **tidak boleh** dipakai untuk data pelanggan/kafe nyata.

1. **(a) OS screen lock + kiosk/DPC aktif.** PIN/password/biometric kuat,
   auto-lock ≤5 menit, lock saat boot; device owner/lock task hanya untuk
   `com.minepos.pos`; home/back/recents diblokir; idle kembali ke lock OS.
2. **(b) Production keystore + secret manager + kebijakan `versionCode`.** APK
   produksi ditandatangani keystore produksi (bukan development keystore),
   kunci disimpan di secret manager, dan kebijakan `versionCode` monoton
   ditetapkan serta diaudit.
3. **(c) Prosedur perangkat hilang teruji (remote wipe)** — ATAU acceptance
   tertulis eksplisit bahwa **perangkat hilang diperlakukan sebagai data
   breach**. Prosedur mencakup remote lock/erase yang diuji, rotasi kunci
   backup, dan re-issue terminal identity.

Status prasyarat ini dicatat di §6 dan §12. Penerimaan risiko **tidak**
menggantikan prasyarat ini.

## 1. Keputusan yang diminta

Pemilik produk/operator dan teknis diminta menerima bahwa pada Android v1:

1. Tidak ada login, PIN, atau biometric aplikasi; sesi owner dibuat otomatis.
2. Siapa pun yang memegang tablet **dalam keadaan unlocked** memiliki akses
   penuh sebagai owner, termasuk panel admin yang di-whitelist.
3. **Logout bukan security boundary.** Route `/logout` di Android hanya
   mengarahkan kembali ke dashboard tanpa menghapus sesi; request berikutnya
   akan auto-login owner lagi.
4. Kontrol keamanan yang diuji adalah **lock OS dan DPC/kiosk**, bukan lock
   internal aplikasi. “Auto-lock aplikasi” bukan mitigasi karena auto-login
   langsung membukanya kembali.
5. SQLite lokal **tidak terenkripsi at rest** dan `APP_KEY` Android bersifat
   lokal/non-secret yang dapat diekstrak dari APK. FBE hanya melindungi saat
   perangkat terkunci; FBE bukan enkripsi aplikasi.
6. Risiko ini hanya untuk **satu tablet operasional** dengan akses fisik
   terbatas, bukan untuk perangkat publik, multi-user, atau multi-tablet.
7. Aplikasi **tidak diklaim secure** dan tidak ada jaminan bahwa data lokal
   aman bila perangkat hilang atau jatuh ke pihak lain.

Jika salah satu kondisi di §6 tidak dapat dipenuhi — terutama lock OS dan
DPC/kiosk — Android **tidak boleh dirilis** dan tidak boleh dipakai untuk data
pelanggan nyata.

## 2. Fakta terukur (2026-12-08 s.d. 2026-12-09)

Angka berikut berasal dari pengukuran perangkat, bukan estimasi. Jangan
menurunkan ambang, mengganti perangkat, atau membulatkan ke arah “aman”.

| Fakta | Nilai terukur |
|---|---|
| Perangkat | Samsung **SM-T225** (Galaxy Tab A7 Lite), **Android 14 / SDK 34**, arm64-v8a, layar **1340×800** |
| Security patch | **2025-05-01** — perangkat tidak menerima patch Android terbaru |
| RAM / storage bebas | **2,82 GB** / **7 GB** |
| Aplikasi | `com.minepos.pos` **1.0.0**, **versionCode 2**; jalur upgrade diuji ke **versionCode 3** |
| SDK / ABI | **minSdk 33**, **targetSdk 36**, **arm64-v8a only** |
| APK release v2 | **222.102.962 byte**, SHA-256 `b5e6448bde8385b7113f84405798d9d79ba54f48b3b3876adedaaecc1466bfc7` |
| Tanda tangan APK | APK Signature Scheme **v3** terverifikasi (`apksigner`); sertifikat `CN=MinePOS` |
| 16 KB alignment | `zipalign -P 16` sukses pada artefak yang **ter-install**; semua ELF `LOAD` segment `p_align=0x4000` |
| Keystore | **development keystore** di `C:\dev\toolchains\android\keystore\`; password tercatat di evidence. **Bukan** kunci produksi |
| Kinerja | Cold start median **562 ms**, first content **±2,0 s**, PSS **191 MB** setelah dashboard / **237 MB** setelah tabel admin terberat, **0 ANR dalam 10 launch** |
| Backup | Export backup dienkripsi **libsodium secretstream**; kunci harus berada **di luar perangkat** |
| Kiosk/DPC | **Tidak ada** OS-level kiosk/DPC lock yang dikonfigurasi |
| Cut list terverifikasi | Customer/API, mining run, user management, QR table, export downloads, receipt settings, admin login, dan password-reset → **404** |

Catatan artefak: SHA-256 `b5e6…` adalah APK **v2** (222.102.962 byte) yang juga
terpasang sebelum upgrade. Artefak **v3** yang terpasang terakhir berukuran
222.189.175 byte, SHA-256
`4ec4de0983901214628132a7d7bea3d193ccead7acc7fae3613982ae12503019`;
`zipalign -P 16` dan pemeriksaan ELF dijalankan pada file yang di-pull dari
perangkat.

Bukti mentah: `.omo/evidence/P7-02/`, `.omo/evidence/P7-04c/`,
`.omo/evidence/P7-05/`, `.omo/evidence/P7-07/`, `.omo/evidence/P7-08/`.
Bukti ini tidak di-commit; dokumen ini merangkum angka yang dapat dilacak ke
direktori tersebut.

## 3. Batas eksposur: yang tidak tersedia di perangkat

Build Android yang diukur memotong permukaan berikut dan memverifikasinya di
perangkat (HTTP probe, P7-04c):

- customer web `/pelanggan/*` dan customer API `/api/pesanan*` → **404**;
- mining run / data mining → **404**;
- user management → **404**;
- QR table → **404**;
- export downloads → **404**;
- receipt settings → **404**;
- admin login dan password-reset → **404**.

Cut list **mengurangi permukaan serangan**, tetapi **tidak melindungi data
lokal**. Attacker yang memegang tablet unlocked tetap dapat membaca dan
mengubah data bisnis lewat UI aplikasi. Kebocoran route yang sudah dipotong
harus dianggap bug dan menghentikan rilis.

Berdasarkan desain profil Android, bundle tidak memuat kredensial server
(Turso, S3/R2, mail, `CRON_SECRET`, `DATAMINING_API_KEY`) dan `APP_KEY` Android
berbeda dari key server. Ini adalah **prasyarat yang harus diverifikasi ulang
pada build produksi** (checklist S-10), bukan klaim yang sudah terbukti untuk
semua build.

## 4. Apa yang bisa dilakukan attacker dengan device unlocked

Ditulis apa adanya, tanpa eufemisme. Attacker yang memegang tablet unlocked
dapat:

1. Membuka aplikasi dan bertindak sebagai owner karena auto-login; tidak ada
   prompt identitas.
2. Membuat, membatalkan, atau memproses pesanan sebagai kasir default.
   `cashier_id` tidak membuktikan identitas siapa pun.
3. Melihat riwayat order, piutang, nama/telepon pelanggan, ringkasan
   penjualan, stok, dan data menu.
4. Memakai panel admin yang di-whitelist: menu, stok, penyesuaian stok,
   piutang, order (read-only), riwayat kasir (read-only), profil kafe
   (text-only), dan snapshot mining (read-only).
5. Mengubah data bisnis tanpa jejak identitas orang; audit `device.auto_login`
   mencatat perangkat, bukan individu.
6. Mengubah setelan Android: mematikan lock screen, mengaktifkan developer
   options/USB debugging, memasang aplikasi lain, mengganti jaringan, atau
   menghapus data aplikasi (yang menghapus database lokal tanpa backup).
7. Menyalin file database **jika** ia mendapatkan akses filesystem: root/custom
   ROM, build debuggable, atau backup yang tidak semestinya. Pada build release
   non-debuggable, `run-as` dan `adb backup` menolak paket (P7-08).
8. Tetap memegang seluruh data lokal yang ada di tablet; tidak ada remote
   revoke dari sisi server untuk akses perangkat.

Yang **tidak** bisa dilakukan berdasarkan build terukur: membuka route
pelanggan/API, menjalankan mining, mengelola user, membuka QR table, mengunduh
export, membuka receipt settings, atau memakai admin login/password-reset
(semuanya 404). Attacker juga tidak otomatis mendapat kredensial server karena
Android tidak memakai token server. Ini membatasi dampak ke perangkat, tetapi
**tidak** menghilangkan kebocoran data pelanggan di perangkat.

## 5. Daftar risiko bernomor

Semua status di kolom terakhir adalah **ACCEPTED (owner, 2026-12-09)** —
diterima secara elektronik/tertulis pada 2026-12-09 (lihat *Acceptance record*).
Residual risk adalah sisa risiko setelah mitigasi saat ini; penerimaan tidak
menghapus residual risk dan tidak memenuhi prasyarat blocking.

| ID | Risiko | Dampak | Kemungkinan | Mitigasi saat ini | Residual risk | Status |
|---|---|---|---|---|---|---|
| **R-01** | Tidak ada login/PIN/biometric aplikasi; auto-login owner | Siapa pun yang memegang tablet unlocked = owner penuh (kasir + admin whitelist) | **Tinggi** (by design) | Lock OS (PIN/biometric, timeout ≤5 menit, lock saat boot), DPC/kiosk, pengawasan fisik. **Belum dikonfigurasi/diuji** | Akses penuh selama unlocked; tidak ada kontrol aplikasi yang mengurangi | **ACCEPTED (owner, 2026-12-09)** (S-01, S-06) |
| **R-02** | Auto-login owner membuka panel admin | Ubah stok/piutang/menu; lihat PII pelanggan dan riwayat penjualan | **Tinggi** | Whitelist resource (tanpa user management/export/mining), `AuthenticateSession`, audit `device.auto_login` | Admin lokal penuh pada resource whitelist; audit mencatat perangkat, bukan orang | **ACCEPTED (owner, 2026-12-09)** (S-01) |
| **R-03** | Logout bukan security boundary | Sesi owner pulih otomatis; UI logout memberi rasa aman palsu | **Tinggi** | Dokumentasi eksplisit; jangan mengandalkan logout; gunakan lock OS | Siapa pun yang mendapat perangkat setelah “logout” tetap owner | **ACCEPTED (owner, 2026-12-09)** (S-02) |
| **R-04** | SQLite tidak terenkripsi at rest | Seluruh DB (order, PII, piutang, stok) terbaca bila file diperoleh | **Sedang** | FBE saat locked; sandbox app; rilis non-debuggable; `run-as`/`adb backup` ditolak pada build release; backup export terenkripsi | Dengan root/custom ROM/akses filesystem, DB terbaca penuh. FBE bukan enkripsi aplikasi | **ACCEPTED (owner, 2026-12-09)** (S-03) |
| **R-05** | `APP_KEY` Android lokal/non-secret dan dapat diekstrak | Dekripsi session/cookie lokal; bukan akses server. Jika disamakan dengan key server, dampak meluas | **Sedang** | Key Android berbeda dari key server; tidak ada secret server di APK (verifikasi build produksi); generate per install bila feasible | Key dapat diekstrak; session lokal dapat didekripsi | **ACCEPTED (owner, 2026-12-09)** (S-04) |
| **R-06** | Build debuggable membuka data lewat `run-as`/ADB | Siapa pun dengan ADB dapat membaca DB dan app storage | **Rendah** (hanya jika build salah didistribusikan) | Artefak distribusi wajib release non-debuggable; P7-08 membuktikan `run-as` dan `adb backup` menolak build release | Jika build debuggable terpasang tanpa sengaja, seluruh data terbuka; kontrol ada di proses rilis | **ACCEPTED (owner, 2026-12-09)** (S-10) |
| **R-07** | Backup export berisi PII; kustodi kunci backup | Kunci bocor = backup dapat didekripsi. Kunci hilang = restore tidak mungkin | **Sedang** | libsodium secretstream (AEAD); key 32 byte di luar perangkat; `--key-file` menolak key di app storage/export dir; checksum; wrong key/tamper gagal; import hanya VPS CLI | Kustodi key adalah kontrol operasional, bukan teknis; backup yang keluar perangkat = data pelanggan | **ACCEPTED (owner, 2026-12-09)** (S-08) |
| **R-08** | Perangkat hilang/dicuri; remote wipe belum terverifikasi | Data lokal dianggap bocor; jika unlocked, akses penuh | **Sedang** | Find My Device/FRP dan DPC remote wipe (**belum dikonfigurasi/diuji**); FBE saat locked | Tanpa remote wipe, kehilangan = kebocoran data; tidak ada pencabutan akses server-side | **ACCEPTED (owner, 2026-12-09)** (S-09) |
| **R-09** | Tidak ada kiosk/DPC; user dapat keluar dari aplikasi | Home/back/recents, aplikasi lain, setelan perangkat, atau hapus data | **Tinggi** (saat ini) | Lock task/DPC (**belum dikonfigurasi**) + lock OS | Selama belum dikonfigurasi, tablet adalah perangkat Android biasa dengan aplikasi terbuka | **ACCEPTED (owner, 2026-12-09)** (S-06) |
| **R-10** | Security patch perangkat 2025-05-01; OS tidak terbaru | Kerentanan Android yang sudah diketahui belum ditambal | **Sedang** | Perangkat hanya untuk aplikasi ini; akses fisik terbatas; update OS bila tersedia | Tidak ada jaminan patch; risiko platform tetap | **ACCEPTED (owner, 2026-12-09)** (S-07) |
| **R-11** | Signing produksi dan kebijakan `versionCode` belum ditetapkan; masih development keystore | APK dapat di-impersonate; kehilangan keystore memutus update path; distribusi tidak dapat diaudit | **Sedang** | Prosedur signing di [`../deployment/android.md`](../deployment/android.md) §17; dev key hanya untuk tablet uji; `versionCode` monoton | Sampai keystore produksi + secret manager + policy ditetapkan, artefak tidak boleh didistribusikan | **ACCEPTED (owner, 2026-12-09)** (S-10) |
| **R-12** | Regresi cut list (route yang dipotong aktif kembali) | Customer/API publik, user management, export, mining, receipt settings terbuka di perangkat | **Rendah** | Verifikasi perangkat P7-04c: semua route cut → 404; test route cut dan probe rilis | Build berikutnya dapat regresi; wajib diuji ulang setiap rilis | **ACCEPTED (owner, 2026-12-09)** (S-12) |

**Ringkasan:** **12 risiko** (R-01 s.d. R-12), **12 ACCEPTED (owner,
2026-12-09)**, **0 pending**. Penerimaan berlaku sampai **2027-06-09** dan
tunduk pada prasyarat blocking *Preconditions before real café use* serta
pemicu review §11. Residual risk utama tidak berubah: tablet unlocked = akses
kasir/admin penuh; tidak ada kontrol aplikasi yang mengurangi ini, hanya lock
OS/DPC dan pengawasan fisik.

## 6. Status kontrol perangkat (prasyarat)

Tabel ini sengaja tidak memberikan status “lulus” tanpa bukti. Semua item wajib
diverifikasi sebelum tablet dipakai untuk data nyata.

| Kontrol | Target | Status 2026-12-09 | Cara verifikasi |
|---|---|---|---|
| Lock screen | PIN/password/biometric kuat; auto-lock ≤5 menit; lock saat boot | **BELUM DIVERIFIKASI** (tidak tercatat di evidence P7-05/P7-08) | Uji manual; kebijakan MDM |
| Find My Device / FRP | Aktif; remote locate/lock/erase; FRP aktif setelah factory reset | **BELUM DIVERIFIKASI** | Uji pada perangkat non-produksi |
| DPC / kiosk | Device owner/lock task; hanya `com.minepos.pos`; home/back/recents diblokir; idle kembali ke lock OS | **BELUM DIKONFIGURASI** | `adb shell dumpsys device_policy`; uji tombol + idle |
| USB/ADB | USB debugging dan developer options off setelah provisioning | **ADB AKTIF SELAMA PENGUKURAN**; status akhir tidak dicatat; wajib dimatikan dan diverifikasi | `adb shell settings get global adb_enabled` = 0; `development_settings_enabled` = 0 |
| FBE | `ro.crypto.state=encrypted`, `ro.crypto.type=file` | **BELUM DIUKUR** di evidence | `adb shell getprop ro.crypto.state` |
| Root/custom ROM | Tidak ada | **BELUM DIVERIFIKASI** | Pemeriksaan perangkat/MDM |
| `allowBackup` | Manifest final sesuai keputusan security; `adb backup` gagal | **BELUM DIAUDIT**; `adb backup` menolak paket release (P7-08), tetapi flag paket masih memuat `ALLOW_BACKUP` | Review manifest/APK final + uji `adb backup` |
| Remote wipe | Terdaftar dan diuji | **BELUM** | Uji perangkat (bukan produksi) |
| Pengawasan fisik | Tablet tidak ditinggal tanpa pengawasan; disimpan saat tutup | **BELUM ADA BUKTI** | Checklist shift |
| Panel admin whitelist | Hanya resource/page yang disetujui | **TERVERIFIKASI P7-04c/P7-05** (cut list 404; panel whitelist) | Review panel + uji akses |
| Route cut | Customer/API/mining/user/QR/export/receipt/login → 404 | **TERVERIFIKASI P7-04c** | Probe HTTP di APK/perangkat |

Catatan ADB: pengukuran P7-05/P7-08 memakai ADB wireless. Sebelum serah terima,
developer options dan USB debugging **wajib dimatikan** dan statusnya dicatat
di checklist. Jangan menganggap ketiadaan command sebagai bukti aman.

Catatan FBE: Android 14 umumnya memakai FBE, tetapi dokumen ini **tidak**
mengklaim FBE aktif sampai `ro.crypto.state` diverifikasi di perangkat.

## 7. Database tidak terenkripsi at rest

- v1 **tidak** memakai SQLCipher. `database.sqlite` adalah file SQLite
  plaintext; header `SQLite format 3` dapat dibaca tanpa kunci.
- FBE hanya melindungi saat perangkat terkunci. Saat unlocked, root, atau
  build debuggable, file DB dapat dibaca. FBE **bukan** enkripsi aplikasi.
- Jika tablet hilang dalam keadaan unlocked, atau attacker mendapatkan akses
  filesystem, **seluruh isi database dianggap bocor**: order, nama/telepon
  pelanggan, piutang, stok, dan riwayat kasir.
- Backup harus dienkripsi terpisah sebelum keluar perangkat; kunci backup tidak
  boleh berada di perangkat (lihat §10).
- Jangan menulis “SQLite terenkripsi” di materi rilis, UI, atau dokumen lain.
  Jika SQLCipher ditambahkan di masa depan, dokumen ini harus direvisi dan
  diuji ulang.

## 8. `APP_KEY` Android

- `APP_KEY` Android adalah **lokal/non-secret**, bukan server secret. Nilainya
  dapat diekstrak dari APK atau app storage pada perangkat root/debug.
- Dampak kebocoran bersifat lokal: session/cookie lokal dapat didekripsi; ini
  bukan akses ke database server.
- `APP_KEY` Android **wajib berbeda** dari key VPS/Vercel. Jangan menaruh token
  Turso, kredensial S3/R2, mail, `CRON_SECRET`, atau `DATAMINING_API_KEY` di
  APK.
- Sebelum rilis, buktikan: key Android berbeda dari key server; tidak ada secret
  server di APK; metode generate (per-install vs baked) tercatat; rotasi tidak
  memerlukan server.
- Jika `APP_KEY` Android bocor, perlakukan sebagai insiden perangkat dan
  lakukan rebuild/reinstall bersih.

## 9. Logout bukan security boundary

> **`/logout` di Android bukan security boundary.** Route ini hanya
> mengarahkan kembali ke dashboard tanpa menghapus sesi; request berikutnya
> akan auto-login owner lagi. Jangan pernah mengandalkan logout untuk mengakhiri
> shift, memindahkan perangkat, atau membatasi akses kasir.

Kontrol yang benar adalah **lock OS** (dan DPC/kiosk bila tersedia), bukan
logout aplikasi, bukan auto-lock aplikasi, dan bukan penutupan tab WebView.
Dokumentasi UI tidak boleh menyiratkan bahwa logout mengamankan perangkat.

## 10. Backup dan perangkat hilang

Ringkasan; prosedur operasional lengkap ada di
[`../deployment/android.md`](../deployment/android.md) §15–§16 dan playbook
insiden di [`incident-response.md`](incident-response.md).

### 10.1 Backup

- Export backup Android hanya lewat CLI dan dienkripsi **libsodium
  secretstream** (AEAD). Bundle berisi `manifest.json.enc` dan
  `data/*.jsonl.enc`; tidak ada plaintext dan tidak ada file gambar/chart.
- Kunci backup 32 byte **wajib berada di luar perangkat** (password manager,
  HSM, atau media offline). Kunci tidak boleh ada di APK, app storage,
  direktori export, repo, atau log.
- Kunci hilang = backup tidak dapat direstore. Kunci pernah ada di perangkat =
  backup tersebut dianggap bocor.
- Import hanya di VPS CLI; Android tidak punya UI import.
- `--no-encrypt` hanya untuk debugging lokal dan tidak boleh dipakai untuk
  backup nyata.

### 10.2 Jika perangkat hilang

1. Klasifikasikan SEV1 bila tablet mungkin unlocked atau berisi PII.
2. Remote lock/erase lewat Find My Device/FRP atau DPC. Jika belum ada remote
   wipe, **anggap data bocor**; tidak ada pencabutan akses server-side.
3. Catat waktu, asset ID, versi/hash APK, status lock, status MDM, dan tindakan.
4. Rotasi kunci backup; enkripsi ulang backup yang disimpan; hentikan pemakaian
   kunci lama.
5. Restore hanya dari backup terenkripsi yang terverifikasi (checksum,
   `PRAGMA integrity_check`, `PRAGMA foreign_key_check`).
6. Ganti perangkat dan **re-issue terminal identity**: instalasi bersih membuat
   `android.device_id` baru; tetapkan terminal code hanya setelah verifikasi
   tidak ada writer lain, dan catat perubahan.
7. Review `audit_events`/DB untuk perubahan setelah hilang; jika akun owner
   Android sama dengan akun server, periksa dan reset kredensial server.
8. Jangan menghapus bukti atau melepas perangkat dari MDM sebelum log diekspor.

## 11. Masa berlaku, review, dan pencabutan

- Masa berlaku: **6 bulan** dari tanggal penerimaan **2026-12-09** sampai
  **2027-06-09** (`Berlaku sampai: 2027-06-09`).
- Review wajib lebih awal jika terjadi:
  - APK dibangun ulang, versi Android berubah, atau signing key berubah;
  - metode kiosk/MDM berubah atau DPC dipasang/dilepas;
  - perangkat hilang/dicuri atau ada insiden keamanan;
  - ada tablet kedua/multi-user;
  - route pelanggan/API diaktifkan kembali di Android;
  - PIN/login/biometric atau SQLCipher ditambahkan;
  - perubahan arsitektur/auth yang memengaruhi D8.
- Penerimaan/sign-off yang kedaluwarsa berarti Android ditahan sampai review
  baru.
- Pencabutan: Pemilik produk/operator atau Security dapat mencabut kapan saja
  dengan catatan tertulis; rilis Android ditahan sampai risiko diterima ulang.
- Dokumen ini tidak mengubah plan. Keputusan D8 tetap exception sementara,
  bukan default permanen.

## 12. Status saat ini

| Item | Status 2026-12-09 |
|---|---|
| Penerimaan risiko | **ACCEPTED (owner, 2026-12-09)** — elektronik/tertulis, “terima risikonya”; berlaku s.d. **2027-06-09** |
| Blok tanda tangan §13.3 | **KOSONG — tidak ditandatangani**; elektronik bukan dokumen kertas |
| Risiko diterima | **12 dari 12** — R-01 s.d. R-12 ACCEPTED (owner, 2026-12-09) |
| Preconditions before real café use | **BELUM terpenuhi — testing only** sampai (a) lock OS + kiosk/DPC, (b) production keystore + secret manager + `versionCode`, (c) remote wipe teruji/acceptance data breach |
| Perangkat/APK | Release APK v2 terpasang di SM-T225; upgrade v2→v3 dan 10 launch diuji |
| Performance gate | Terukur: cold start median 562 ms, first content ±2,0 s, PSS 191/237 MB, 0 ANR |
| Kiosk/DPC | **BELUM dikonfigurasi** |
| Lock OS / Find My Device / FRP | **BELUM diverifikasi** |
| Production signing | **BELUM** — development keystore |
| Backup terenkripsi | Implementasi libsodium tersedia; uji restore perangkat belum tercatat |
| Review berikutnya | **2027-06-09**, atau lebih awal bila ada pemicu §11 |

## 13. Sign-off block

**Status blok ini: KOSONG dan TIDAK DITANDATANGANI.** Penerimaan risiko yang
berlaku adalah *Acceptance record* elektronik di atas (owner, 2026-12-09);
blok ini adalah template kertas dan **bukan** bukti tanda tangan. Tidak ada
tanda tangan yang dibuat dan tidak ada nama yang diisi.

**Cara mengisi (hanya jika kelak dipakai sebagai dokumen kertas):** Pemilik
menandatangani **setiap item** yang ia terima, menulis tanggal, dan menulis
versi dokumen yang ditandatangani. Kosongkan item yang tidak diterima. Agen
tidak mengisi kolom apa pun di sini.

### 13.1 Identitas penandatangan

| Field | Isi |
|---|---|
| Nama pemilik | ______________________________ |
| Peran | ______________________________ |
| Nama organisasi | ______________________________ |
| Tanggal tanda tangan | ______________________________ |
| Versi dokumen | 2.0 |

### 13.2 Checklist per item (tanda tangan pemilik)

Checklist ini **tidak diisi/tidak ditandatangani**; S-01..S-13 diterima melalui
*Acceptance record* elektronik (owner, 2026-12-09).

| ID | Item yang harus diterima secara eksplisit | Tanda tangan pemilik | Tanggal | Versi |
|---|---|---|---|---|
| **S-01** | Saya memahami tidak ada login/PIN/biometric aplikasi, dan tablet unlocked = akses owner penuh (kasir + admin whitelist). |  |  | 2.0 |
| **S-02** | Saya memahami **logout bukan security boundary**; auto-login memulihkan sesi owner dan logout tidak mengakhiri akses. |  |  | 2.0 |
| **S-03** | Saya memahami **SQLite tidak terenkripsi at rest**; jika tablet hilang atau file DB diperoleh, seluruh data bisnis dan PII dianggap bocor. |  |  | 2.0 |
| **S-04** | Saya memahami `APP_KEY` Android lokal/non-secret dan dapat diekstrak; ini bukan key server dan tidak boleh disamakan dengan key server. |  |  | 2.0 |
| **S-05** | Saya memahami aplikasi **tidak diklaim secure**; mitigasi utama adalah kontrol fisik perangkat ditambah lock OS/DPC, bukan aplikasi. |  |  | 2.0 |
| **S-06** | Saya memahami **kiosk/DPC belum dikonfigurasi** dan menerima bahwa lock OS + kiosk/DPC wajib diaktifkan sebelum tablet dipakai untuk data nyata; tanpa itu Android tidak boleh dirilis. |  |  | 2.0 |
| **S-07** | Saya memahami perangkat memakai security patch **2025-05-01** dan tidak ada jaminan patch Android terbaru di perangkat ini. |  |  | 2.0 |
| **S-08** | Saya memahami backup dienkripsi libsodium dan **kunci backup harus disimpan di luar perangkat**; kunci hilang = backup tidak dapat direstore, kunci bocor = backup dianggap bocor. |  |  | 2.0 |
| **S-09** | Saya memahami prosedur perangkat hilang: remote wipe, rotasi kunci, restore dari backup terenkripsi, dan re-issue terminal identity; tanpa remote wipe data dianggap bocor. |  |  | 2.0 |
| **S-10** | Saya memahami produksi **belum memakai keystore produksi/secret manager/kebijakan `versionCode`**; distribusi di luar tablet uji dilarang sampai prosedur signing §17 dijalankan. |  |  | 2.0 |
| **S-11** | Saya menerima cakupan hanya **satu tablet operasional** dengan akses fisik terbatas; bukan perangkat publik/multi-user/multi-tablet. |  |  | 2.0 |
| **S-12** | Saya memahami cut list (customer/API, mining run, user management, QR table, export, receipt settings, admin login/password-reset) terverifikasi **404**; jika route itu muncul kembali, rilis harus dihentikan. |  |  | 2.0 |
| **S-13** | Saya memahami sign-off berlaku **6 bulan**, dapat dicabut, dan harus direview ulang bila ada pemicu di §11. |  |  | 2.0 |

### 13.3 Tanda tangan peran

**KOSONG — tidak ditandatangani.** Tidak ada tanda tangan fisik/elektronik yang
dibuat untuk tabel ini; jangan mengisi atau mengarang nama.

| Peran | Nama | Keputusan (isi: Terima / Tolak) | Tanggal | Tanda tangan | Versi |
|---|---|---|---|---|---|
| Pemilik produk/operator |  |  |  |  | 2.0 |
| Security/Tech Lead |  |  |  |  | 2.0 |
| Technical/Android |  |  |  |  | 2.0 |

### 13.4 Pernyataan penutup

Penerimaan operasional yang berlaku adalah **Acceptance record elektronik**
(owner, 2026-12-09, “terima risikonya”) dan tunduk pada *Preconditions before
real café use* serta §11. Blok tanda tangan §13.3 tetap kosong; dokumen ini
tidak boleh diklaim sebagai dokumen kertas bertanda tangan.

Jika kelak jalur tanda tangan kertas dipakai, risiko hanya diterima jika:

1. semua item S-01 s.d. S-13 yang disetujui telah ditandatangani pemilik;
2. kolom tanggal dan versi terisi;
3. tanda tangan peran di §13.3 lengkap;
4. bukti APK/hash, perangkat, uji lock/DPC, dan backup tersedia.

Selama blok §13.3 kosong, status tanda tangan kertas tetap **BELUM
DITANDATANGANI**; namun penerimaan elektronik 2026-12-09 tetap tercatat dan
aplikasi tetap **testing only** sampai prasyarat blocking terpenuhi.
