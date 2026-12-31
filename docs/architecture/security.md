# Arsitektur keamanan

Dokumen ini merangkum batas kepercayaan, kontrol yang ada, dan gap keamanan
yang masih terbuka. Ini bukan laporan audit dan bukan klaim bahwa deployment
sudah aman. Status deployment tetap: `vps` **UNVERIFIED LIVE**, `vercel`
**WAIVED — Hobby smoke only**, `android` **WAIVED — testing only** (lihat
[`docs/acceptance.md`](../acceptance.md)).

## 1. Batas kepercayaan

| Profil | Batas kepercayaan | Catatan |
|---|---|---|
| `vps` | Internet → host/NGINX → container PHP → SQLite lokal | TLS di host; backup terpisah |
| `vercel` | Internet → Vercel router/WAF → container → Turso/S3 | Filesystem ephemeral; secret di env terenkripsi |
| `android` | Perangkat fisik → WebView NativePHP → SQLite app storage | Tanpa login; device lock/MDM adalah kontrol utama |

Fitur pelanggan hanya boleh berada di `vps`/`vercel`. Android memblokir route
customer dan API sebagai pertahanan kedua, bukan hanya menyembunyikan UI
(lihat [ADR-0008](../adr/0008-customer-server-only.md)).

## 2. Autentikasi dan session

| Properti | `vps` | `vercel` | `android` |
|---|---|---|---|
| Auth | session login | session login | auto-login owner |
| Session driver | database | cookie terenkripsi | database |
| `SESSION_ENCRYPT` | true | true | true |
| `SESSION_SECURE_COOKIE` | true | true | false (HTTP lokal) |
| `SESSION_SAME_SITE` | lax | lax | lax |
| Login rate limit | ya | ya | tidak ada login server |

- Cookie memakai `HttpOnly`, `Secure` di server, dan `SameSite=Lax`.
- `APP_KEY` server harus stabil antar-deploy. Rotasi hanya untuk insiden atau
  migrasi terencana; rotasi membatalkan seluruh session terenkripsi.
- Android tidak memiliki session server; `APP_KEY` lokal dapat diekstrak dari
  APK dan bukan secret server.
- Logout bukan security boundary di Android.

## 3. Otorisasi

- Panel admin memakai guard Filament dan middleware `EnsurePasswordChanged`.
- Route web memakai middleware role/panel dan `profile.capability`.
- Customer order memakai `EnsureCustomerOrderOwnership`.
- Halaman pesanan/struk publik `GET /pesanan/{order}` memakai `public_id`
  UUID v4 36 karakter sebagai bearer capability tanpa expiry/signed URL;
  tampilan publik read-only dan `isOwner` dihitung dari sesi server
  (`CustomerSession::owns()`). Payload `order` publik tidak memuat `phone`
  pelanggan dan halaman publik tidak menerima shared prop `customer` (shared
  prop `customer` hanya ada di route `customer.*`); aksi pemilik (upload
  bukti/unggah ulang QRIS) mengikuti `qrisProofEnabled`, dan tombol share
  WhatsApp opsional untuk publik/pemilik hanya muncul bila
  `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur. Tidak ada
  `receipt_token`.
- Identitas pelanggan kanonik ada di Laravel session (`CustomerSession`):
  name/phone, `DISCOUNT_KEY = 'customer_discount_access'`, dan table; phone
  valid wajib 10–15 digit (`isValidPhone`, trim) dan `hasIdentity()`
  mensyaratkan nama + phone valid. Sesi legacy dengan phone invalid tidak
  dianggap beridentitas: Identity dirender (tanpa redirect loop) dan dapat
  diperbaiki lewat POST valid; shared `customer.has_identity=false`; history
  memperlakukan phone sesi invalid sebagai `null`; query `?phone=` pada riwayat
  diabaikan. Saat checkout: bila `hasIdentity()` true, `customer_name`/`phone`
  **selalu** dari server (payload diabaikan) dan `has_discount_access` payload
  ditimpa hanya bila `discountAccess() !== null` (eksplisit false
  dipertahankan); bila identity server ada tetapi `discountAccess()` null,
  `has_discount_access` payload menjadi fallback dan di-bind; bila identity
  server tidak ada, payload identity/discount dipakai dan di-bind.
  `sessionStorage.minepos_customer` hanya cache/prefill; klien menolak cache
  invalid/corrupt/empty-phone dan pada table mismatch (`hasCachedTableMismatch`)
  tidak POST/reload, clear cache+cart, lalu redirect sekali ke Identity dengan
  meja server. Riwayat memakai phone server valid plus `rememberedOrderIds`
  fallback; nomor telepon bukan rahasia/verifikasi (lihat risiko diterima).
- QRIS/export download memakai signed URL.
- `system.writable` menolak request tulis saat mode READ_ONLY/MAINTENANCE.

Gap: belum ada policy layer; direktori app/Policies belum ada. Authorization
masih berupa gate panel, middleware role, dan pengecekan ad-hoc di
controller/service. Ini harus ditutup sebelum menambah permukaan admin atau
API baru. Jangan menganggap setiap Action sudah memiliki policy.

## 4. Input, output, dan header

- Validasi input berada di FormRequest atau `$request->validate()`; tipe
  frontend tidak menggantikan validasi server.
- CSRF aktif pada route web; route API memakai session/origin/throttle atau
  secret internal sesuai konteks.
- `SecurityHeaders` memasang CSP, `X-Frame-Options`, `X-Content-Type-Options`,
  `Referrer-Policy`, dan `Permissions-Policy` pada response web/error.
- Error produksi tidak menampilkan stack trace; `APP_DEBUG=false`.
- Inertia props hanya memuat data yang dibutuhkan halaman; data sensitif
  (token, secret, path internal) tidak dikirim ke browser. Shared prop
  `customer` (identity pelanggan) dibatasi hanya pada route `customer.*`.
  Payload publik `/pesanan/{order}` tidak menyertakan nomor telepon pelanggan
  maupun `customer`; flag `qris_proof`/`receipt_whatsapp` mengatur aksi UI dan
  share WhatsApp yang boleh tampil.
- Nama/telepon pelanggan adalah PII; masking 12–24 bulan masih menunggu
  keputusan produk Q11 (lihat [ADR-0012](../adr/0012-retention.md)).

## 5. Secret dan environment

- Secret hanya dari env/secret store: `APP_KEY`, `TURSO_AUTH_TOKEN`,
  `DATAMINING_API_KEY`, kredensial S3/R2, `CRON_SECRET`, dan password SMTP.
- `.env.example`/`.env.vercel.example` hanya placeholder; tidak ada nilai
  secret asli.
- `VITE_*` bersifat publik. Hanya `VITE_APP_NAME` yang diizinkan di template.
- `.env` host harus mode 600; secret tidak boleh masuk image Docker, compose
  yang di-commit, log build, atau evidence.
- Rotasi dan pencabutan mengikuti
  [`docs/security/secrets.md`](../security/secrets.md).
- Android `APP_KEY` lokal/non-secret; jangan memperlakukannya sebagai secret
  server.

## 6. Data dan privasi

- Data bisnis/finansial disimpan tanpa batas; data operasional dipangkas
  sesuai [ADR-0012](../adr/0012-retention.md).
- SQLite tidak terenkripsi. Enkripsi volume/host, FBE Android, dan backup
  terenkripsi adalah kontrol yang harus diverifikasi, bukan diasumsikan.
- Bukti QRIS disimpan di disk privat dan dihapus setelah 90 hari; record
  pembayaran tetap. Unggah bukti Draft adalah upload-and-submit QRIS atomik
  (`WHERE status = draft AND payment_method IS NULL`; `Draft → Submitted`,
  `payment_method = qris`, `qris_status = proof_submitted`, `updated_at =
  now()` mereset TTL); Submitted/Pending yang sudah ada mempertahankan TTL dan
  dibatasi maksimal 3 resubmit. Bukti yang sudah diterima/terminal/non-QRIS
  ditolak 409; file konflik dihapus.
- Pesanan `submitted` dibatalkan otomatis oleh `SubmittedOrderReaper` setelah
  TTL penerimaan kasir (`limits.customer_acceptance_ttl_minutes`, default 15
  menit) dan reservasi stok aktifnya dilepas.
- Identitas pelanggan (nama/phone/discount/meja) disimpan di session server;
  `POST /pelanggan/identitas` memvalidasi phone 10–15 digit (`isValidPhone`,
  trim) dan CSRF/session web berlaku; phone invalid pada sesi legacy tidak
  dianggap identitas (`has_identity=false`, Identity dirender dan dapat
  diperbaiki). Nomor telepon tetap PII; masking 12–24 bulan masih menunggu Q11.
  Android memotong seluruh route `/pelanggan/*` termasuk `customer.identity.submit`.
- Audit kredensial disimpan di `audit_events`, bukan hanya file log.
- Backup berisi data bisnis/PII; backup harus terenkripsi dan aksesnya dibatasi.

## 7. Android

Android v1 tanpa login/PIN aplikasi. Siapa pun yang memegang tablet terbuka
mendapat akses kasir dan admin. Mitigasi yang wajib:

- kunci perangkat/OS dan MDM aktif serta diuji;
- full-disk/file-based encryption;
- remote wipe tersedia dan diuji;
- akses fisik dibatasi;
- review berkala dan risk acceptance tertulis.

Lihat [ADR-0007](../adr/0007-android-13-no-login-risk.md) dan
[`docs/security/risk-acceptance-android.md`](../security/risk-acceptance-android.md).
Risk acceptance berstatus accepted-with-conditions (owner, 2026-12-09;
§13.3 belum ditandatangani) dan Android tetap **testing only**.

## 8. Operasional dan insiden

- Health check, log, alert, backup, WAL, disk, queue, dan insiden ada di
  [`docs/operations/runbook.md`](../operations/runbook.md); status draft,
  **UNVERIFIED LIVE**.
- Incident response ada di
  [`docs/security/incident-response.md`](../security/incident-response.md);
  drill belum dijalankan.
- Scanner CI (audit dependency, Gitleaks, Semgrep, Trivy) adalah kontrol, bukan
  bukti bahwa hasil terbaru PASS. Jangan mengklaim scan PASS tanpa artefak.

## 9. Gap dan non-claims

- Tidak ada deployment live yang diverifikasi untuk dokumen ini.
- Tidak ada audit keamanan eksternal atau penetration test.
- Belum ada 2FA admin; keputusan ADR diperlukan sebelum panel publik luas.
- Belum ada policy layer terpusat.
- Release APK Android sudah terverifikasi di SM-T225 (16 KB aligned), tetapi
  kiosk/DPC, production keystore, dan lost-device procedure belum ada.
- Vercel Hobby smoke berjalan dengan Turso, tetapi kredensial S3/R2 belum
  diverifikasi dan produksi belum disetujui; status **WAIVED — Hobby smoke
  only**.
- SQLite tidak terenkripsi; jangan menulis "database terenkripsi".
- Temuan scanner, rotasi secret, dan drill insiden harus dicatat dengan
  tanggal dan hasil aktual.

## 10. Referensi

- [`docs/security/secrets.md`](../security/secrets.md)
- [`docs/security/threat-model.md`](../security/threat-model.md)
- [`docs/security/incident-response.md`](../security/incident-response.md)
- [`docs/security-hardening.md`](../security-hardening.md)
- [`docs/customer-security.md`](../customer-security.md)
