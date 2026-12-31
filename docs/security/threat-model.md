# Threat model MinePOS per profil

Status: **DRAFT — REVIEW REPO, UNVERIFIED LIVE.**
Owner: Security + Tech Lead. Last verified: 2026-12-31.

Dokumen ini adalah threat model berbasis kode, config, dan dokumen repo pada
`modernization/integration`. Ini **bukan** hasil pentest, bukan audit keamanan
live, dan bukan klaim bahwa MinePOS “secure”. Temuan yang belum diuji live
ditandai `[PERLU VERIFIKASI]`; profil yang belum bisa dipakai ditandai
**WAIVED** dengan alasan (lihat [`../acceptance.md`](../acceptance.md)).

Basis commit dan perintah pemeriksaan awal dicatat di
`.omo/evidence/P9-04/summary.md`; status deployment diperbarui 2026-12-15
mengikuti [`../acceptance.md`](../acceptance.md).

## 1. Ruang lingkup, metode, dan non-klaim

Yang diperiksa:

- tiga profil: tablet `android`, `vps`, dan `vercel`;
- aset data bisnis/finansial, PII pelanggan, kredensial staff, secret, backup,
  bukti QRIS, export, audit, dan kapabilitas halaman pesanan (`public_id`
  UUID v4);
- kontrol yang benar-benar ada di repo: middleware, route, config, command,
  scheduler, dan script operasional;
- status fitur yang sebelumnya menjadi gap: driver Turso (terpasang + patch),
  auth Android (teknis), APK Android (release terverifikasi), dan smoke Vercel
  (berjalan dengan Turso); sisa gap produksi dicatat di acceptance.

Yang **tidak** diklaim:

- tidak ada pengujian live, pentest, ZAP baseline, atau review APK;
- tidak ada klaim HTTPS/TLS live, WAF, backup drill, atau restore live;
- tidak ada klaim enkripsi SQLite;
- tidak ada klaim bahwa kontrol di repo sudah cukup untuk produksi.

### 1.1 Batas kepercayaan

```text
[Tablet Android] --(tanpa API pelanggan)--> [SQLite lokal + panel admin lokal]
        |
        | kunci OS/DPC = kontrol utama (bukan login aplikasi)

[Browser staff] --HTTPS--> [Reverse proxy/TLS] --> [Laravel app]
                                                      |--> [SQLite file VPS]
                                                      |--> [private/media storage lokal]
                                                      |--> [backup host/offsite]

[Browser staff] --HTTPS--> [Vercel router/WAF] --> [container web] --> [Turso/libSQL]
                                                      |--> [S3/R2 private]
                                                      |--> (queue/scheduler false)

[Laravel] --shared secret--> [FastAPI data mining stateless]
```

Tidak ada layanan database jaringan di VPS. Vercel memakai database remote.
Android tidak memakai sinkronisasi dua arah dan tidak memanggil API pelanggan.

### 1.2 Status profil

| Profil | Status | Sumber |
|---|---|---|
| `vps` | **UNVERIFIED LIVE** — runbook ada, host/TLS/restore drill belum | [`../deployment/vps.md`](../deployment/vps.md) |
| `vercel` | **WAIVED — Hobby smoke only** — smoke dengan Turso berjalan; driver+patch terpasang, export/mining sinkron; S3/R2 belum diverifikasi, `queue=false`/`scheduler=false`, tanpa failover/PITR | [`../deployment/vercel.md`](../deployment/vercel.md) |
| `android` | **WAIVED — testing only** — release APK terverifikasi di SM-T225; kiosk/DPC, production keystore, dan lost-device procedure belum; risk acceptance accepted-with-conditions | [`../deployment/android.md`](../deployment/android.md), [`risk-acceptance-android.md`](risk-acceptance-android.md) |

## 2. Aset

| ID | Aset | Lokasi utama | Klasifikasi | Catatan |
|---|---|---|---|---|
| A1 | Pesanan, item, pembayaran, piutang | tabel bisnis | Rahasia bisnis | Tidak boleh dipangkas pruning operasional |
| A2 | Stok, batch, pergerakan stok | tabel bisnis | Rahasia bisnis | Dampak langsung ke operasi kafe |
| A3 | Nama/telepon pelanggan | order | PII | Ikut retensi order; masking setelah 12 bulan (Q11) belum diimplementasikan |
| A4 | Kredensial staff | `users` | Kredensial | Password hash; recovery code hanya hash |
| A5 | Sesi staff/owner | session store | Kredensial sesi | Cookie atau tabel `sessions` tergantung profil |
| A6 | Panel admin | Filament | Kontrol administratif | Android memakai whitelist eksplisit |
| A7 | Bukti QRIS | disk `private` | PII/finansial | Signed URL; retensi 90 hari setelah order selesai |
| A8 | Export laporan | streaming ke browser (`path=null`) | Rahasia bisnis + PII | Tidak ada file tersimpan; audit 7 hari; legacy file dihapus `exports:cleanup` |
| A9 | Backup database/file | host/offsite | Rahasia bisnis + PII | Wajib terenkripsi dan diuji restore |
| A10 | `audit_events` | database | Audit | Append-only; retensi 365 hari |
| A11 | Log aplikasi | file/stream | Operasional | 30 hari; tidak boleh memuat PII/secret |
| A12 | `APP_KEY`, token Turso, kredensial S3/R2, mail, `CRON_SECRET`, `DATAMINING_API_KEY` | env/secret store | Secret | Android hanya `APP_KEY` lokal/non-secret |
| A13 | `public_id` order | URL `/pesanan/{uuid}` | Kapabilitas publik | UUID v4 36 karakter sebagai bearer capability tanpa expiry/signed URL; bukan PII, tetapi siapa pun yang memegang tautan dapat membaca data pesanan (nama pelanggan, item, pembayaran); payload publik tidak memuat nomor telepon pelanggan maupun shared prop `customer`; tombol share WhatsApp dan aksi QRIS mengikuti flag `receipt_whatsapp`/`qris_proof`; perlakukan tautan sebagai rahasia kapabilitas dan jangan taruh PII di URL/query |
| A14 | Database SQLite | file/volume | Rahasia bisnis + PII | Plaintext kecuali ada SQLCipher; v1 tidak mengklaim SQLCipher |

## 3. Aktor dan kemampuan

| Aktor | Kemampuan | Profil yang relevan |
|---|---|---|
| Pengguna anonim internet | login/credential stuffing, enumerasi, scan, upload | VPS, Vercel |
| Pelanggan | akses route pelanggan/API dengan token/meja | VPS, Vercel |
| Staff kasir | akses kasir sesuai role | VPS, Vercel |
| Insider/admin | akses panel, ubah data, ekspor | VPS, Vercel, Android |
| Pencuri/pemegang tablet | akses fisik, layar terbuka, ADB/backup bila tidak dikunci | Android |
| Penyerang host/container | baca file, env, backup, database | VPS |
| Penyerang platform/tenant | akses env, log, deployment, token | Vercel |
| Supply chain | dependency/artifact berbahaya | Semua |
| Operator platform | akses administratif ke Turso/Vercel/S3 | Vercel |

## 4. Threat model per profil

### 4.1 Tablet (`android`) — **WAIVED — testing only**

Asumsi: satu tablet Android 13+ (API 33+), satu writer SQLite, panel admin
whitelist, tanpa login/PIN aplikasi (D8). Release APK sudah terverifikasi di
SM-T225 (16 KB aligned, performance gate terukur), tetapi kiosk/DPC,
production keystore, dan tested lost-device procedure belum ada; aplikasi
**testing only**.

| ID | Ancaman | Dampak | Kontrol yang ada/target | Gap / status |
|---|---|---|---|---|
| T-AND-01 | Tablet hilang/dicuri | Data lokal, sesi owner, panel admin | Lock OS, MDM remote wipe, FBE, backup terenkripsi | MDM/DPC belum ada; remote wipe belum diuji; **WAIVED — testing only** |
| T-AND-02 | Tablet ditemukan dalam keadaan unlocked | Akses penuh kasir + admin sebagai owner | Lock OS timeout ≤5 menit, kiosk/DPC, pengawasan fisik | Tanpa login aplikasi; logout bukan boundary; sign-off belum ada |
| T-AND-03 | ADB/backup/root menyalin SQLite | Baca/ubah pesanan, PII, piutang | USB debugging off, `allowBackup=false`, no root, FBE | Belum diuji di perangkat; SQLite plaintext; `[PERLU VERIFIKASI]` |
| T-AND-04 | Ekstraksi `APP_KEY` dari APK | Dekripsi session/cookie lokal; tidak memberi akses server | Key lokal/non-secret; generate per-install bila feasible; jangan pakai key server | Key dapat diekstrak; per-install belum dibuktikan; risiko diterima bersama D8 |
| T-AND-05 | Backup lokal bocor | PII/finansial historis | Backup manual terenkripsi, key offline, checksum, restore drill | Implementasi/tes ada; export/restore di perangkat belum diuji; `[PERLU VERIFIKASI]` |
| T-AND-06 | Repackaging/malware/overlay | Pencurian input, data lokal | APK signing, instalasi terkontrol, kiosk | Release APK terverifikasi dengan development keystore; production keystore belum; `[PERLU VERIFIKASI]` |
| T-AND-07 | Penyalahgunaan panel admin auto-login | Ubah stok/piutang, lihat PII | Whitelist 7 resource/2 read-only, `AndroidOwnerLogin`, audit `device.auto_login` | Siapa pun yang memegang tablet unlocked = owner; sign-off wajib |
| T-AND-08 | Route pelanggan/API bocor ke perangkat | Akses data pelanggan dari tablet | Capability Android mematikan customer web/API; route tidak didaftarkan | Cut list 404 terverifikasi di perangkat SM-T225 |

Kontrol Android yang sudah terlihat di repo:

- `config/profiles.php`: `customer_web=false`, `customer_api=false`,
  `receipt=false`, `qris_proof=false`, `image_upload=false`, `queue=false`,
  `scheduler=false`, `auth=false`.
- `app/Providers/Filament/AdminPanelProvider.php`: registrasi Android eksplisit
  (`androidComponents`) tanpa auto-discovery, `AndroidOwnerLogin`,
  `AuthenticateSession`, `EnsurePasswordChanged`.
- `app/Http/Middleware/AndroidOwnerLogin.php`: auto-login owner web+admin,
  audit `device.auto_login`, dan skip eksplisit untuk `api/*`, health, cron.
- `routes/web.php`: pada Android, route login/reset/recovery tidak didaftarkan;
  `/logout` adalah route aman yang tidak menghapus sesi.
- `config/session.php`: Android `database`, lifetime 720 menit, `encrypt=true`,
  `secure=false`.

Kontrol yang **belum** bisa diklaim: lock OS, kiosk/DPC, FBE,
`allowBackup=false`, remote wipe, dan production signing. Status tetap
**WAIVED — testing only** sampai prasyarat waiver Android terpenuhi.

### 4.2 VPS (`vps`) — **UNVERIFIED LIVE**

Asumsi: satu host Linux, container app + worker/scheduler, SQLite di volume,
TLS di reverse proxy host. Tidak ada replika atau database jaringan.

| ID | Ancaman | Dampak | Kontrol yang ada/target | Gap / status |
|---|---|---|---|---|
| T-VPS-01 | Credential stuffing/brute force login | Ambil alih akun staff/admin | Rate limit login/reset/recovery, pesan generik, `DatabaseRateLimiter`, `Retry-After` | Belum diuji live; tidak ada 2FA v1; WAF/IDS belum ada bukti |
| T-VPS-02 | Enumerasi akun | Menemukan email/role valid | Pesan generik, dummy hash, hit pada semua kegagalan | Perlu uji status/pesan/waktu; `[PERLU VERIFIKASI]` |
| T-VPS-03 | Session hijack/cookie theft | Akses sebagai staff/admin | Cookie `secure`, `httpOnly`, `SameSite=lax`, `SESSION_ENCRYPT=true`, session DB, invalidasi saat reset/role/status | TLS live belum ada; cookie `secure` hanya efektif di HTTPS; uji live belum |
| T-VPS-04 | IDOR pesanan/piutang | Baca/ubah data pelanggan lain | `EnsureCustomerOrderOwnership`, policy/role, `customer.origin` | Uji IDOR web+API ada di test; bukan bukti live |
| T-VPS-05 | Upload/QRIS abuse | File berbahaya, path traversal, PII bocor | MIME/size validation, disk `private`, signed URL 5 menit untuk bukti QRIS, `qris:prune` | Signed URL/route perlu uji live; storage permission belum diaudit |
| T-VPS-06 | Akses panel admin publik | Ambil alih admin, ubah data | Login admin, `RoleMiddleware`, `AuthenticateSession`, `EnsurePasswordChanged`, `UserLockGuard` | 2FA tidak ada di v1; panel publik belum diuji ZAP |
| T-VPS-07 | Host/container compromise | Baca DB, env, backup, `APP_KEY` | Container non-root target, secret env, backup terenkripsi, firewall host | Tidak ada hardening host live; secret store/rotation belum diuji |
| T-VPS-08 | Pencurian backup | PII/finansial historis | `VACUUM INTO`, checksum/manifest, `backup:verify`, age/gpg, offsite | Drill restore belum; kunci enkripsi belum dikelola sebagai secret formal |
| T-VPS-09 | Dependency/supply chain | RCE/data theft | `composer audit`, `npm audit`, `pip-audit`, Semgrep, Gitleaks di CI | Hasil run CI tidak diverifikasi P9-04; P10-04 pemilik audit |
| T-VPS-10 | Insider/operator | Ubah data, ekspor, hapus audit | Role, audit `audit_events`, `LocalConsoleGuard`, review PR keamanan | Tidak ada pemisahan duty live; audit DB bisa dihapus operator DB |
| T-VPS-11 | DoS/disk penuh | Layanan berhenti, DB korup | Limit/rate limit, `system.writable`, monitoring target | Belum ada alert live; disk/backup alert belum diuji |
| T-VPS-12 | Log/PII leakage | PII di log atau tiket | Redaksi key sensitif di `AuthAuditLogger`, larangan log PII | Audit log aplikasi belum diperiksa menyeluruh; log 30 hari |

Kontrol VPS yang sudah terlihat di repo:

- `app/Http/Middleware/SecurityHeaders.php` + error responder di
  `bootstrap/app.php`;
- CSRF global Laravel, `RoleMiddleware`, `EnsureCustomerOrderOwnership`,
  `EnsureCustomerRequestOrigin`, `EnsurePasswordChanged`, `LocalConsoleGuard`;
- `config/session.php` untuk `vps`: database, lifetime 30, secure+encrypt;
- `app/Http/Controllers/Auth/AuthController.php` + `DatabaseRateLimiter`;
- `audit_events` (migrasi P2-04) dan `AuthAuditLogger`;
- signed route bukti QRIS (`routes/web.php`, 5 menit) dan disk `private`;
- `scripts/backup-sqlite.sh`, `scripts/restore-sqlite.sh`, `backup:verify`;
- `routes/console.php` menjadwalkan `exports:cleanup`, `datamining:prune`,
  `ops:prune`, `qris:prune`, `backup:verify`.

Gap VPS yang eksplisit:

- tidak ada host/TLS/restore drill live, jadi seluruh status **UNVERIFIED LIVE**;
- 2FA admin tidak ada di v1; ADR wajib sebelum panel publik;
- CSP masih memakai `'unsafe-inline'` dan `'unsafe-eval'` karena Filament/
  Livewire/Alpine (lihat [`../security-hardening.md`](../security-hardening.md));
- PII masking (Q11) belum punya command/implementasi;
- baris recovery legacy tanpa `expires_at` masih dapat dipakai sampai backfill;
  belum ada command backfill di repo;
- `CRON_SECRET` dipakai `VerifyCronSecret`; konsistensi template/env harus
  diselesaikan P9-06/P6-09;
- secret matrix dan rotasi operasional dimiliki P9-06
  (`docs/security/secrets.md`), belum dibuat oleh P9-04.

### 4.3 Vercel (`vercel`) — **WAIVED — Hobby smoke only**

Smoke Hobby berjalan dengan container web + service mining + Turso/libSQL,
tanpa worker/scheduler daemon (`queue=false`, `scheduler=false`), cookie
session, cache array, dan rate limit database. Export dan mining berjalan
sinkron. Bucket S3/R2/kredensial belum diverifikasi; target produksi tetap
memerlukan Pro, cron/worker, storage, dan drill failover/PITR.

| ID | Ancaman | Dampak | Kontrol yang ada/target | Gap / status |
|---|---|---|---|---|
| T-VER-01 | Token Turso bocor/over-scope | Akses penuh database remote | Token scoped satu database, env terenkripsi, rotasi 90 hari, audit | Smoke Hobby memakai Turso; rotasi token live belum diuji; rotasi per-token tidak tersedia di CLI Turso (invalidate semua token database) |
| T-VER-02 | Env salah/kurang | Session/cache/disk salah, data tidak persisten | Template env P6-09; config profile-aware | Env smoke berjalan (`APP_URL` tervalidasi); paritas env produksi belum diverifikasi penuh |
| T-VER-03 | Cookie session dicuri/dipalsukan | Akses staff/admin | HTTPS Vercel, cookie `secure`+`httpOnly`+`SameSite`, `SESSION_ENCRYPT=true`, `APP_KEY` stabil | Smoke login admin/kasir berhasil; produksi/beban tulis belum diuji |
| T-VER-04 | Bucket S3/R2 publik/salah IAM | Baca bukti QRIS/export/PII | Disk `private`/`exports` privat, signed URL, IAM terpisah per environment | Disk logis dipetakan ke S3/R2, tetapi kredensial bucket belum ada/diverifikasi (RK-08) |
| T-VER-05 | Filesystem ephemeral | Kehilangan file bisnis | S3/R2 untuk media/private (export streaming tanpa file) | Tanpa kredensial upload gagal; dengan kredensial objek persist; bucket belum diverifikasi (RK-08) |
| T-VER-06 | Daemon beta/kuota habis | Queue/scheduler berhenti, job hilang | Pro default; monitor kuota; cron/worker eksternal | Tidak ada daemon; `queue=false`/`scheduler=false`; job retensi tidak berjalan (RK-07) |
| T-VER-07 | Preview deployment terekspos | Akses data/admin dari preview | Deployment Protection/SSO preview target | Belum diaktifkan/diuji |
| T-VER-08 | Log platform memuat PII | Kebocoran PII ke vendor | Larangan log PII; redaksi; retensi log | Kebijakan retensi Vercel belum diverifikasi |
| T-VER-09 | Supply chain image/package | RCE/data theft | Pin dependency, audit CI, image rebuild | Driver Turso vendor + patch terpasang; scan image belum |
| T-VER-10 | Platform lock-in/vendor outage | Downtime, data tidak dapat diakses | Backup/PITR + dump terenkripsi + restore ke branch baru | Smoke punya Turso DB; PITR/branch restore **BELUM** diuji |

Kontrol target yang belum bisa dinilai: enkripsi env Vercel, scoped token,
Deployment Protection, WAF/rate limit platform, PITR, signed URL S3, dan
isolasi bucket. Status **WAIVED — Hobby smoke only**; jangan gunakan profil ini
untuk produksi sampai syarat waiver 5 di acceptance terpenuhi.

### 4.4 Ancaman lintas profil

| ID | Ancaman | Dampak | Kontrol | Gap |
|---|---|---|---|---|
| T-X-01 | Credential reuse staff | Satu kebocoran membuka beberapa profil | Password hash, rate limit, reset/recovery | Tidak ada 2FA; tidak ada deteksi credential leak |
| T-X-02 | Secret di repo/CI | Akses DB/storage | Gitleaks CI, `.gitignore`, env terpisah | Belum ada hasil scan P9-04; riwayat secret harus dianggap bocor jika pernah commit |
| T-X-03 | Backup tidak terenkripsi | PII/finansial bocor | age/gpg, key offline, checksum | Android/Vercel belum ada; VPS drill belum |
| T-X-04 | Retensi PII tidak dijalankan | Data pelanggan tersimpan terlalu lama | `ops:prune` untuk audit/operasional; Q11 mask 12 bulan | `ops:mask-pii` belum ada; Android tanpa scheduler; Vercel `scheduler=false` (RK-07) |
| T-X-05 | Audit dimanipulasi/dihapus | Tidak ada bukti insiden | `audit_events`, retensi 365 hari, log fallback | Operator DB bisa hapus; belum ada WORM/offsite audit |
| T-X-06 | Data mining memuat PII | PII keluar ke layanan Python/log | Payload bounded, tanpa kredensial DB, larangan log PII | Belum ada review PII payload live |
| T-X-07 | Dependency high/critical | RCE/data theft | `composer audit`, `npm audit`, `pip-audit`, Semgrep | Hasil audit belum diverifikasi; P10-04 pemilik |
| T-X-08 | Impersonasi riwayat via nomor telepon | Lihat order lama pelanggan lain | Identitas server session dengan phone valid 10–15 digit (`isValidPhone`, trim); phone invalid dianggap tanpa identitas (`has_identity=false`, history null); history phone valid + `rememberedOrderIds`; `?phone=` diabaikan; checkout server-canonical (nama/phone selalu server saat identity ada; discount payload hanya ditimpa bila `discountAccess()` non-null, fallback payload saat discount null/tanpa identity); cache invalid/table mismatch ditolak klien | Nomor telepon bukan rahasia/verifikasi; belum ada rate limit sesuai risiko diterima pemilik |

## 5. Secret dan least privilege

Matrix final adalah milik **P9-06** di `docs/security/secrets.md`. P9-04 tidak
membuat file itu agar tidak menduplikasi kepemilikan. Ringkasan yang relevan
untuk threat model:

| Secret | Profil | Penyimpanan target | Rotasi | Status |
|---|---|---|---|---|
| `APP_KEY` | VPS, Vercel | env/secret store | Saat insiden; key lama tidak dipertahankan untuk sesi | Target; P9-03/P9-06 |
| `APP_KEY` | Android | dibangun/di-generate per install | Regenerate/reinstall | Lokal/non-secret, dapat diekstrak dari APK; risiko D8 |
| `TURSO_AUTH_TOKEN` | Vercel | env terenkripsi | 90 hari atau insiden; invalidate semua token database | Dipakai smoke Hobby; rotasi live belum diuji |
| Kredensial S3/R2 | Vercel | env/secret store | 90 hari atau insiden; per environment | Belum dikonfigurasi/diverifikasi (RK-08) |
| `CRON_SECRET` | VPS, Vercel | env proses | Insiden; jangan commit | Dipakai `VerifyCronSecret`; konsistensi template P9-06 |
| `DATAMINING_API_KEY` | VPS, Vercel | env/secret store | 90 hari atau insiden | Target; service Python stateless |
| Kredensial mail | VPS, Vercel | env/secret store | Insiden/provider | Tidak ada nilai di repo |
| `APP_PREVIOUS_KEYS` | VPS, Vercel | env sementara | Hapus setelah transisi | Jangan dipakai untuk mempertahankan sesi saat insiden |

Aturan yang berlaku:

1. Tidak ada nilai secret asli di repo, dokumen, issue, atau screenshot.
2. Jangan memberi prefix `VITE_` pada secret; semua `VITE_*` publik.
3. Token Turso harus scoped satu database dan dipisahkan dari CI/produksi.
4. Secret yang pernah ter-commit dianggap bocor dan wajib dirotasi.
5. `gitleaks`, `composer audit`, `npm audit`, `pip-audit`, dan Semgrep sudah
   dikonfigurasi di `.github/workflows/ci.yml`; hasil run-nya **bukan** klaim
   P9-04 dan harus dibuktikan P10-04.

## 6. PII, retensi, dan masking

### 6.1 Inventaris PII

| Data | Lokasi | Tujuan | Akses | Catatan |
|---|---|---|---|---|
| Nama pelanggan | order | Pesanan/struk | kasir/admin; pemilik via sesi; publik via tautan UUID | Tampil di halaman `/pesanan/{uuid}`; perlakukan tautan UUID sebagai kapabilitas, belum ada masking publik |
| Nomor telepon pelanggan | order; Laravel session (`customer_phone`) | Konfirmasi/struk; identitas sesi kanonik | kasir/admin; pemilik via sesi server; **tidak** dikirim di payload publik `/pesanan/{uuid}` maupun shared prop `customer` (prop hanya route `customer.*`) | Jangan di log; hanya phone valid 10–15 digit yang dianggap identity (invalid diabaikan/di-null, `has_identity=false`); `sessionStorage.minepos_customer` hanya cache/prefill dan cache invalid ditolak; `?phone=` di riwayat diabaikan; nomor bukan rahasia/verifikasi |
| Email/nama staff | `users` | Login/audit | admin | Kredensial; bukan data pelanggan |
| IP/user agent | `audit_events` | Audit keamanan | admin/security | Retensi 365 hari |
| Bukti QRIS | disk `private` | Verifikasi pembayaran | kasir/admin | Bisa memuat nama/akun; 90 hari |
| Export laporan | disk `exports`/S3 | Operasional | admin | Bisa memuat PII; file 7 hari |
| Backup | host/offsite | Recovery | operator | Wajib terenkripsi; retensi terpisah |

### 6.2 Tabel retensi (plan §3.3)

| Kategori | Data | Retensi | Pruning | Catatan |
|---|---|---|---|---|
| Bisnis/finansial | `orders`, `order_items`, `order_payments`, `batch_payments`, `stock_movements`, `stock_adjustments`, `ingredient_batches` | Tanpa batas | Tidak pernah | Tidak boleh dihapus pruning operasional |
| Pelanggan/PII | nama/telepon pada order | Ikut order | Masking setelah 12 bulan (Q11) | Total/item tetap; implementasi belum ada |
| Operasional | `sessions`, `cache`, `jobs`, `failed_jobs` | 30 hari | `ops:prune` harian | Bukan data bisnis |
| Riwayat kasir | `cashier_histories` | 24 bulan | `ops:prune` | Audit operasional |
| Export | metadata `report_exports` + file `exports` | Metadata 30 hari; file 7 hari | `exports:cleanup` harian | File dapat dihapus |
| Mining | `datamining_runs` (payload v2) | 90 hari atau 3 run/tipe | `datamining:prune` harian | Tanpa file gambar chart |
| Audit | `audit_events` | 365 hari | `ops:prune` | Append-only |
| Recovery | `password_recovery_codes` | 180 hari | `ops:prune` | Sekali pakai + expiry |
| Reset token | `password_reset_tokens` | 60 menit | `ops:prune` | — |
| Bukti QRIS | file di disk `private` | 90 hari setelah order selesai | `qris:prune` | Record pembayaran tetap |
| Backup | snapshot SQLite/Turso/Android | 7 harian + 4 mingguan + 12 bulanan | Rotasi | Wajib uji restore |
| Halaman pesanan/struk | `public_id` UUID v4 order | Selamanya | Tidak pernah | Kapabilitas publik `/pesanan/{uuid}`, bukan PII; tautan membuka data pesanan |

Catatan: plan §3.3 masih menulis opsi “12–24 bulan” untuk PII, sedangkan
keputusan Q11 adalah **mask setelah 12 bulan**. Dokumen ini memakai Q11 dan
menandai implementasinya sebagai gap.

### 6.3 Penegakan retensi dan gap

- `app/Console/Commands/OpsPrune.php` hanya menyentuh allowlist tabel
  operasional; tabel bisnis tidak dirujuk. Ini batas penting agar retensi tidak
  menghapus data bisnis.
- `routes/console.php` menjadwalkan prune harian dan `backup:verify` pada
  server. Jadwal ini baru berlaku di profil dengan capability `scheduler=true`
  (VPS, Vercel target). Android `scheduler=false`, jadi retensi otomatis
  **tidak berjalan di tablet**; prosedur prune manual Android belum ada.
- Vercel `scheduler=false` dan tidak ada cron/daemon; command retensi
  (`exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`,
  `backup:verify`) tidak berjalan di Vercel (RK-07).
- Q11 (mask PII setelah 12 bulan) belum punya command `ops:mask-pii` di repo.
  Sampai command itu ada dan dijadwalkan, retensi PII jangka panjang **belum
  dapat ditegakkan**; ini gap terbuka, bukan risiko yang diterima permanen.
- Baris `password_recovery_codes` legacy tanpa `expires_at` masih dapat dipakai
  sampai backfill; belum ada command backfill di repo. Ini harus ditutup
  sebelum go-live.
- Audit `audit_events` 365 hari; log file 30 hari. Jangan menulis PII, password,
  token, recovery code, cookie, atau header Authorization ke log.
- Backup/export yang memuat PII wajib terenkripsi dan memiliki retensi
  terpisah. Pengujian restore belum dilakukan.
- Penilaian kepatuhan formal (mis. UU PDP) dan alur permintaan data subjek
  belum dilakukan; jangan mengklaim kepatuhan.

## 7. Register risiko: diterima, ditolak, terbuka

### 7.1 Risiko yang diterima (dengan kondisi)

| ID | Risiko | Profil | Keputusan | Kondisi/kedaluwarsa | Owner |
|---|---|---|---|---|---|
| R-A-01 | Tanpa login/PIN aplikasi; auto-login owner | Android | **DITERIMA bersyarat** (D8) | Risk acceptance 2026-12-09; lock OS/DPC dan production keystore wajib; review ≤6 bulan; Android **WAIVED — testing only** sampai itu ada | Security + Tech Lead |
| R-A-02 | SQLite plaintext; `APP_KEY` dapat diekstrak dari APK | Android | **DITERIMA bersyarat** (D8/Q12) | Hanya bersama R-A-01; FBE aktif; backup terenkripsi; tidak ada klaim enkripsi aplikasi; review ≤6 bulan | Security + Tech Lead |
| R-A-03 | 2FA admin belum ada di v1 | VPS, Vercel | **DITERIMA untuk v1** (Q14) | ADR sebelum panel publik; review sebelum go-live; rate limit/audit wajib lulus | Security + Product |
| R-A-04 | Log retensi 30 hari, audit 365 hari | Semua | **DITERIMA** (D9) | Audit kredensial di `audit_events`, bukan file log; compliance review belum | Security |

### 7.2 Risiko yang ditolak

| ID | Risiko/klaim | Keputusan |
|---|---|---|
| R-R-01 | No-login/auto-login untuk VPS/Vercel | **DITOLAK**; server tetap memakai login staff/admin |
| R-R-02 | Menyimpan secret asli di repo/dokumen/issue | **DITOLAK**; secret yang pernah commit dianggap bocor |
| R-R-03 | Satu token Turso tanpa scope untuk CI + produksi | **DITOLAK**; scope satu database, pisahkan CI/produksi |
| R-R-04 | Logout sebagai security boundary di Android | **DITOLAK**; auto-login langsung membuka sesi kembali |
| R-R-05 | Klaim SQLite terenkripsi atau FBE = enkripsi aplikasi | **DITOLAK**; SQLite v1 plaintext, FBE hanya saat perangkat terkunci |
| R-R-06 | Go-live Vercel sebelum storage/cron/PITR siap | **DITOLAK**; profil tetap **WAIVED — Hobby smoke only** |
| R-R-07 | Pruning operasional menghapus data bisnis | **DITOLAK**; `OpsPrune` hanya allowlist operasional |
| R-R-08 | Bucket/private disk publik tanpa signed URL | **DITOLAK**; `private`/`exports` hanya signed URL |
| R-R-09 | Menyebut Android “secure” tanpa sign-off dan uji perangkat | **DITOLAK**; dokumentasi harus menyebut risiko dan status **testing only** |

### 7.3 Risiko terbuka / terblokir

| ID | Risiko | Status | Pemilik tindakan |
|---|---|---|---|
| R-O-01 | Android no-login risk acceptance elektronik 2026-12-09 (§13.3 unsigned); release APK ada; kiosk/DPC, production keystore, lost-device procedure belum | **WAIVED — testing only** | P7-09/G7 |
| R-O-02 | SQLite plaintext dan `APP_KEY` Android dapat diekstrak | **DITERIMA bersyarat**; bukti perangkat terbatas | P7-09/P10-04 |
| R-O-03 | Kontrak Turso remote belum punya bukti PASS (driver terpasang + patch, G1 PASS) | **BELUM** | P1-10/P1-14/G1 |
| R-O-04 | Vercel storage S3/R2, scheduler jobs, dan produksi belum | **WAIVED — Hobby smoke only** | P6/G6 |
| R-O-05 | Backup/restore VPS belum drill; Turso PITR belum diuji | **UNVERIFIED** | P5/P6 |
| R-O-06 | PII masking 12 bulan belum diimplementasikan | **OPEN** | Product/Legal + Backend |
| R-O-07 | Retensi otomatis tidak berjalan di Android | **OPEN** | Android + Ops |
| R-O-08 | Baris recovery legacy tanpa expiry | **OPEN** | Auth/Security |
| R-O-09 | Rotasi secret live belum diuji; matriks ada di `docs/security/secrets.md` | **OPEN** | Security Engineer |
| R-O-10 | Audit/semgrep/gitleaks hasil run belum diverifikasi | **OPEN** (P10-04) | QA/Security |
| R-O-11 | 2FA admin belum ada; ADR belum | **OPEN** (Q14) | Security + Product |
| R-O-12 | VPS live/TLS/ZAP belum ada | **UNVERIFIED LIVE** | DevOps + Security |
| R-O-13 | CSP masih `unsafe-inline`/`unsafe-eval` | **OPEN** — mitigasi sementara, review saat framework mendukung nonce | Security + Frontend |

## 8. Kontrol yang tidak boleh diklaim

Jangan menulis atau menyiratkan:

- “MinePOS secure” atau “audit PASS” tanpa bukti gate;
- “SQLite terenkripsi” untuk v1;
- “Android aman karena ada lock aplikasi” — tidak ada lock aplikasi;
- “Logout Android mengakhiri akses” — auto-login owner membuka lagi;
- “Vercel live” atau “Turso backup berjalan” — belum ada instance;
- “Semua secret sudah dirotasi” — P9-06 belum selesai;
- “PII sudah dimasking” — command belum ada;
- “Restore sudah diuji” — drill belum dijalankan.

## 9. Review dan bukti

- Review berikutnya: setiap 6 bulan, setelah insiden, atau saat arsitektur/
  profil berubah.
- Sign-off Android: lihat [`risk-acceptance-android.md`](risk-acceptance-android.md).
- Insiden: lihat [`incident-response.md`](incident-response.md).
- Backup/restore: [`../backup-restore.md`](../backup-restore.md).
- Hardening header/env/container: [`../security-hardening.md`](../security-hardening.md).
- Status deployment: [`../deployment/README.md`](../deployment/README.md).

Bukti pemeriksaan P9-04 (link/path, grep istilah lama, bukti SQLite plaintext)
ada di `.omo/evidence/P9-04/summary.md`. Dokumen ini tidak mengklaim live
security audit PASS.
