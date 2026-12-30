# Secret dan environment MinePOS

Status: **DRAFT — KONTRAK OPERASIONAL, BUKAN BUKTI ROTASI LIVE.**
Owner: Security + Tech Lead. Last verified: 2026-12-31.

Dokumen ini adalah matriks secret, environment, rotasi, dan least privilege
untuk tiga profil MinePOS (`vps`, `vercel`, `android`). Dokumen ini melengkapi
[threat model](threat-model.md), [risk acceptance Android](risk-acceptance-android.md),
dan [incident response](incident-response.md). Tidak ada instance Vercel,
Turso, R2, atau APK Android yang dipakai untuk memverifikasi isi dokumen ini.

## 1. Aturan dasar

1. Tidak ada nilai secret asli di repo, dokumen, issue, tiket, chat, screenshot,
   atau log build. Template hanya berisi placeholder `<...>` atau nilai kosong.
2. Semua `VITE_*` bersifat publik karena ikut ke bundle browser. Jangan pernah
   memberi prefix `VITE_` pada token, password, API key, atau secret.
3. Secret yang pernah ter-commit atau terkirim ke kanal tidak aman harus
   dianggap bocor dan dirotasi, walaupun commit-nya sudah dihapus.
4. Satu secret hanya untuk satu penggunaan dan satu environment. Jangan
   memakai ulang token produksi di CI, preview, atau workstation.
5. `APP_KEY` server harus stabil antar-deploy normal. Rotasi `APP_KEY` hanya
   untuk insiden atau migrasi kunci terencana.
6. `APP_KEY` Android bersifat lokal/non-secret: di-generate per install dan
   dapat diekstrak dari APK. Jangan memperlakukannya sebagai server secret.
7. Perubahan key baru wajib masuk [Appendix A](../plan/minepos-sqlite-modernization.md)
   dan dokumen ini sebelum dipakai di environment mana pun.

## 2. Klasifikasi

| Klasifikasi | Contoh | Boleh di repo? | Catatan |
|---|---|---|---|
| Secret server | `APP_KEY` VPS/Vercel, `TURSO_AUTH_TOKEN`, `R2_SECRET_ACCESS_KEY`, `CRON_SECRET`, `DATAMINING_API_KEY`, `MAIL_PASSWORD` | Tidak | Hanya di secret store/env terenkripsi |
| Identifier/konfigurasi sensitif | `TURSO_DATABASE_URL`, `R2_ACCESS_KEY_ID`, `R2_ENDPOINT`, bucket name, `MAIL_USERNAME` | Placeholder saja | Tidak rahasia mutlak, tetapi membocorkan topologi |
| Konfigurasi publik | `APP_ENV`, `APP_DEBUG`, `SESSION_LIFETIME`, `VITE_APP_NAME`, feature flag | Ya | Tidak boleh berisi kredensial |
| Data bisnis/PII | database, backup, export, bukti QRIS | Tidak | Di luar cakupan secret; lihat threat model |

## 3. Inventaris secret

| Key | Profil/scope | Owner | Fungsi | Penyimpanan target |
|---|---|---|---|---|
| `APP_KEY` | VPS, Vercel | Security + Tech Lead | Enkripsi cookie/session, signed URL, payload terenkripsi | Env terenkripsi Vercel; `.env` host mode 600 atau secret store VPS |
| `APP_KEY` | Android | Android owner | Enkripsi lokal per install; dapat diekstrak dari APK | App storage/Keystore per install; **bukan** server secret |
| `APP_PREVIOUS_KEYS` | VPS, Vercel | Security + Tech Lead | Menerima payload dengan key lama selama rotasi terencana | Env sementara; kosong pada rotasi insiden |
| `TURSO_AUTH_TOKEN` | Vercel | DevOps/Vercel + DB Engineer | Autentikasi ke database libSQL/Turso | Vercel Environment Variables (encrypted); token scoped satu database |
| `TURSO_DATABASE_URL` | Vercel | DevOps/Vercel | Endpoint database remote | Env terenkripsi; bukan kredensial tetapi sensitif topologi |
| `R2_ACCESS_KEY_ID` | Vercel | DevOps/Vercel | Identifier token R2/S3 | Env terenkripsi; beda per environment |
| `R2_SECRET_ACCESS_KEY` | Vercel | DevOps/Vercel | Secret token R2/S3 | Vercel Environment Variables (encrypted) |
| `R2_MEDIA_BUCKET`, `R2_PRIVATE_BUCKET`, `R2_EXPORTS_BUCKET` | Vercel | DevOps/Vercel | Bucket media publik, bukti privat, export privat | Konfigurasi, bukan secret; bucket private/export tidak boleh publik |
| `CRON_SECRET` | VPS, Vercel | DevOps + Security | Autentikasi endpoint cron internal (`VerifyCronSecret`) | Env proses; nilai acak panjang |
| `DATAMINING_API_KEY` | VPS, Vercel | Security + Data Mining | Shared secret web/worker ke service Python | Env terenkripsi; hanya service mining yang menerima |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | VPS, Vercel (bila SMTP) | DevOps | Autentikasi SMTP | Env/secret store; gunakan app password, bukan password akun utama |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | VPS fallback | DevOps | Fallback S3 generik worker lama | Env/secret store; jangan dipakai bila R2 aktif |
| `DEMO_PASSWORD` | Local/testing saja (seed demo) | Backend/QA | Override password akun demo saat seeding; kosong = password konstan default `password` | `.env` lokal/testing atau env proses; **bukan** secret produksi; jangan dipakai di produksi |
| Backup encryption key (`age`/`gpg`) | VPS, Vercel | Ops + Security | Enkripsi backup/export offsite | Offline secret store, terpisah dari host backup |
| CI secret (Turso CI token, registry, dll.) | CI | DevOps | Build/migrasi CI | CI secret store; token terpisah dari produksi |

Catatan: `R2_ACCESS_KEY_ID` dan `MAIL_USERNAME` bukan secret murni, tetapi
tetap diperlakukan sebagai konfigurasi sensitif dan tidak boleh diberi prefix
`VITE_`.

## 4. Rotasi

| Key | Cadence normal | Trigger tambahan | Efek rotasi |
|---|---|---|---|
| `TURSO_AUTH_TOKEN` | **90 hari** | Insiden, staff keluar, token terlihat di log | Token lama invalid; deploy ulang web/worker. CLI Turso saat ini membatalkan semua token database, jadi siapkan downtime/rollout |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` | **90 hari** | Insiden, perubahan vendor/IAM | Signed URL/upload lama dapat gagal sampai deploy selesai |
| `DATAMINING_API_KEY` | **90 hari** | Insiden, perubahan service | Web/worker dan service Python harus memakai nilai baru bersamaan |
| `CRON_SECRET` | Saat insiden/bocor | Perubahan platform cron | Endpoint cron menolak secret lama; update Vercel Cron/host cron |
| Kredensial SMTP | Saat insiden atau pergantian provider | Staff keluar, provider mewajibkan | Email keluar berhenti sampai env baru |
| `APP_KEY` VPS/Vercel | **Hanya insiden** atau migrasi terencana | Key bocor, dugaan forgery, kompromi host | Semua cookie/session lama invalid; signed URL/payload terenkripsi lama tidak dapat dibaca |
| `APP_PREVIOUS_KEYS` | Hapus setelah transisi | Insiden | Key lama berhenti diterima |
| Backup encryption key | Tahunan atau insiden | Key bocor, perubahan prosedur | Backup lama tetap perlu key lama untuk restore; simpan terpisah |

Prosedur umum rotasi:

1. Buat nilai baru di sumbernya (Turso/R2/SMTP/provider).
2. Simpan di secret store/env terenkripsi; jangan tulis di tiket atau chat.
3. Deploy ke satu environment (preview/staging lebih dulu bila tersedia).
4. Verifikasi login, upload/download signed URL, cron, dan job mining.
5. Cabut nilai lama setelah verifikasi.
6. Catat waktu, aktor, alasan, dan hasil di tiket insiden/perubahan tanpa
   menyalin nilai secret.

### 4.1 Rotasi `APP_KEY`

Urutan insiden mengikuti [incident response](incident-response.md):

1. Cabut akses yang masih aktif lebih dulu (token Turso/R2/cron/mail sesuai
   dugaan paparan).
2. Generate key baru: `php artisan key:generate --show`.
3. Set `APP_KEY` baru di VPS atau Vercel Environment Variables.
4. Kosongkan `APP_PREVIOUS_KEYS`; jangan mempertahankan key lama untuk
   mempertahankan session.
5. Deploy ulang dan verifikasi login staff/admin.
6. Semua session lama otomatis tidak valid karena payload tidak dapat
   didekripsi. Signed URL dan payload terenkripsi lain yang memakai key lama
   juga tidak dapat dibaca.
7. Rotasi `APP_KEY` Android tidak dilakukan dari server; aplikasi Android
   memakai key lokal per install.

## 5. Revocation

| Key | Cara mencabut | Catatan |
|---|---|---|
| `TURSO_AUTH_TOKEN` | `turso db tokens invalidate <database>` | Saat ini membatalkan semua token database; tidak ada revoke per token |
| R2/S3 token | Hapus/rotate token di dashboard Cloudflare; deploy env baru | Cek akses bucket private/export |
| `CRON_SECRET` | Ganti env, deploy ulang, update pemanggil cron | Endpoint fail-closed bila secret kosong |
| `DATAMINING_API_KEY` | Ganti di web/worker dan service Python | Pastikan tidak ada worker lama yang masih memakai key lama |
| SMTP | Cabut app password di provider | Jangan hanya mengganti env lokal |
| `APP_KEY` | Ganti key dan redeploy | Session lama invalid; jangan pakai key lama untuk "menyelamatkan" session |
| `APP_PREVIOUS_KEYS` | Kosongkan dan redeploy | Hapus setelah rotasi terencana selesai |
| Backup key | Revoke akses key lama; simpan untuk restore | Jangan hapus key lama sebelum backup lama kedaluwarsa |

## 6. Least privilege

- **Turso:** satu token hanya untuk satu database. Token CI dan produksi
  dipisahkan; jangan memakai token organization/group di aplikasi.
- **R2/S3:** satu set kredensial per environment. Bucket `private` dan
  `exports` tidak boleh publik; akses hanya lewat signed URL 5–15 menit.
  Jangan memberi izin `*` pada bucket produksi.
- **Cron:** `CRON_SECRET` hanya diberikan ke Vercel Cron/host cron, bukan ke
  browser atau bundle frontend.
- **Data mining:** `DATAMINING_API_KEY` hanya untuk web/worker dan service
  Python; service tidak menerima kredensial database Turso.
- **Mail:** gunakan akun/app password khusus notifikasi, bukan akun admin.
- **Vercel:** aktifkan Environment Variables terenkripsi, Deployment
  Protection/SSO untuk preview, dan batasi akses project ke tim yang perlu.
- **VPS:** `.env` mode 600 milik user deploy; jangan menaruh secret di image
  Docker, compose yang di-commit, atau shell history. Backup terenkripsi dan
  disimpan terpisah.
- **Android:** `APP_KEY` lokal bukan pengganti device lock/MDM; lihat
  [risk acceptance Android](risk-acceptance-android.md).

## 7. Environment dan cookie/session

Matriks lengkap per profil ada di [Appendix A](../plan/minepos-sqlite-modernization.md).
Ringkasan nilai keamanan:

| Properti | `vps` | `vercel` | `android` | `testing` |
|---|---|---|---|---|
| `APP_PROFILE` | `vps` | `vercel` | `android` | `vps` |
| `SESSION_DRIVER` | `database` | `cookie` | `database` | `array` |
| `SESSION_LIFETIME` (menit) | **30** | **30** | **720** | **120** |
| `SESSION_ENCRYPT` | **true** | **true** | **true** | false |
| `SESSION_SECURE_COOKIE` | **true** | **true** | false | false |
| `SESSION_HTTP_ONLY` | true | true | true | true |
| `SESSION_SAME_SITE` | `lax` | `lax` | `lax` | `lax` |
| `CACHE_STORE` | `database` | `array` | `database` | `array` |
| `RATE_LIMIT_STORE` / table | `database` / `cache` | `database` / `rate_limits` | `database` / `cache` | `array` |
| `QUEUE_CONNECTION` | `database` | `database` | `sync` | `sync` |
| `FILESYSTEM_DISK` / `EXPORT_DISK` | `local` / `exports` | `s3` / `s3` | `local` / `exports` | `local` / `exports` |
| `TRUSTED_PROXIES` | IP/CIDR proxy host | CIDR platform setelah verifikasi G6 | kosong | kosong |

Catatan:

- `vps` dan `vercel` wajib secure + encrypted cookie. `android` memakai HTTP
  lokal sehingga `SESSION_SECURE_COOKIE=false`, tetapi payload session tetap
  dienkripsi (`SESSION_ENCRYPT=true`); ini risiko yang diterima di D8.
- `testing` hanya untuk PHPUnit; `SESSION_ENCRYPT=false` agar payload test
  mudah dibaca. Jangan memakai profil testing di produksi.
- `TRUSTED_PROXIES` dibaca oleh `bootstrap/app.php`, bukan `config/session.php`.
  Isi hanya IP/CIDR proxy nyata; wildcard `*` dilarang. Nilai kosong berarti
  tidak ada proxy yang dipercaya.
- Cookie Vercel harus kecil (Filament/Livewire) dan `APP_KEY` harus stabil.
- Session database VPS/Android dihapus saat password direset melalui
  `AuthSessionInvalidator`; pada cookie Vercel tidak ada session server-side,
  sehingga rotasi `APP_KEY` adalah kontrol invalidasi utama.

## 8. Larangan `VITE_`

Semua variabel `VITE_*` di-inline ke JavaScript publik saat build. Aturan:

1. Hanya `VITE_APP_NAME` yang diizinkan di template.
2. Jangan membuat `VITE_APP_KEY`, `VITE_TURSO_*`, `VITE_R2_*`,
   `VITE_CRON_*`, `VITE_MAIL_*`, atau `VITE_DATAMINING_*`.
3. Jangan menaruh secret di `resources/js`, HTML, meta tag, atau source map.
4. Test `tests/Feature/Vercel/SecretsEnvMatrixTest.php` menolak key `VITE_*`
   yang mengandung kata secret/token/password/key/credential.

## 9. Repo, CI, dan bukti

- `.env` dan `.env.*` di luar template diabaikan `.gitignore`; `.env.testing`
  hanya berisi key test-scoped dan tidak boleh dipakai di produksi.
- `.env.example` dan `.env.vercel.example` hanya placeholder; tidak ada
  `APP_KEY`, token Turso, kredensial R2, `CRON_SECRET`, atau password SMTP
  asli.
- `gitleaks`, `composer audit`, `npm audit`, dan `pip-audit` adalah kontrol
  CI, tetapi hasil run live bukan klaim dokumen ini. Temuan scanner harus
  ditindaklanjuti dengan rotasi, bukan sekadar menghapus file.
- Jangan melampirkan secret ke evidence/tiket. Evidence hanya boleh memuat
  nama key, status placeholder, dan hasil test.

## 10. Status dan non-claims

- **Tidak ada rotasi secret live yang dijalankan** untuk dokumen ini.
- **Tidak ada rotasi secret live** yang dijalankan; Vercel Hobby smoke
  memakai Turso, tetapi bucket/kredensial S3/R2 belum diverifikasi dan
  produksi belum disetujui. Status Vercel **WAIVED — Hobby smoke only**.
- **Tidak ada klaim `gitleaks`/scanner PASS**; pemindaian repo tetap tugas
  gate keamanan.
- **Tidak ada klaim Android aman**; `APP_KEY` Android dapat diekstrak dan
  device lock/MDM tetap diperlukan.
- Dokumen ini adalah kontrak target. Setiap drill atau rotasi nyata harus
  dicatat dengan tanggal dan hasil aktual.
