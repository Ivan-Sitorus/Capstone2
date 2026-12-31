# Profil deployment

MinePOS memakai **satu codebase dan tiga profil**: `vps`, `vercel`, dan
`android`. Profil adalah komposisi konfigurasi, route, storage, queue, session,
dan registrasi panel; bukan fork controller/service/model. Keputusan ini
dicatat di [ADR-0001](../adr/0001-one-codebase-three-profiles.md).

Status deployment tidak sama dengan status dokumen:

| Profil | Runtime | Database | Status |
|---|---|---|---|
| `vps` | NGINX + PHP-FPM 8.5.12 | SQLite file | **UNVERIFIED LIVE** |
| `vercel` | FrankenPHP container + mining service | Turso/libSQL remote | **WAIVED — Hobby smoke only** |
| `android` | NativePHP 4.9.0 + PHP 8.4.28 | SQLite app storage | **WAIVED — testing only** |

Detail gate dan runbook ada di
[`docs/deployment/README.md`](../deployment/README.md). Jangan menulis
"live", "production-ready", atau "PASS" untuk profil yang belum memiliki
bukti deploy/uji.

## 1. Sumber kebenaran

| Komponen | Lokasi | Peran |
|---|---|---|
| `APP_PROFILE` | environment | Satu-satunya pemilih profil |
| `config/profiles.php` | config | Matriks 13 capability + identitas terminal |
| `config/features.php` | config | Enam kill switch server |
| `App\Profiles\Profile` | kode | Enum profil |
| `App\Profiles\ProfileManager` | kode | Validasi dan lookup capability immutable |
| `ProfileServiceProvider` | provider | Validasi saat boot; fail closed |
| `EnsureProfileCapability` | middleware | Gate route per capability |
| `EnsureFeatureEnabled` | middleware | Gate route per flag |
| `EnsureSystemWritable` | middleware | Tolak tulis saat READ_ONLY/MAINTENANCE |

`APP_PROFILE` dibaca hanya saat config dimuat. Nilai kosong hanya boleh jatuh
ke `vps` ketika `APP_ENV` adalah `local` atau `testing`. Di produksi nilai
kosong, nilai tidak dikenal, capability hilang, key asing, atau nilai
non-boolean menghentikan boot.

## 2. Matriks capability

Setiap profil wajib memuat seluruh 13 key di bawah secara eksplisit.

| Capability | `vps` | `vercel` | `android` | Catatan |
|---|---:|---:|---:|---|
| `customer_web` | true | true | false | Halaman pelanggan |
| `customer_api` | true | true | false | API pesanan pelanggan |
| `receipt` | true | true | false | Halaman pesanan/struk publik `/pesanan/{order}` (UUID `public_id`) |
| `qris_proof` | true | true | false | Unggah bukti QRIS |
| `image_upload` | true | true | false | Upload gambar menu/cafe |
| `exports` | true | true | false | Export streaming sinkron; tanpa worker/S3 |
| `datamining_run` | true | true | false | Mining sinkron lewat HTTP ke service mining |
| `datamining_snapshot` | true | true | true | Snapshot read-only |
| `filament` | true | true | true | Panel admin |
| `queue` | true | false | false | Vercel tanpa queue worker (`vercel.queue=false`) |
| `scheduler` | true | false | false | Vercel tanpa scheduler (`vercel.scheduler=false`) |
| `auth` | true | true | false | Login server |
| `admin_lite` | false | false | false | Fallback belum diimplementasikan |

`filament` dan `admin_lite` saling eksklusif. Nilai `true` untuk keduanya
menggagalkan validasi. Profil `vercel` memakai `queue=false` dan
`scheduler=false`; export dan mining berjalan sinkron di request path.

## 3. Enam kill switch

`config/features.php` hanya memuat flag berikut:

| Flag | Capability yang dimatikan |
|---|---|
| `customer_web` | `customer_web` |
| `customer_api` | `customer_api` |
| `qris_proof` | `qris_proof` (route unggah 404; prop `qrisProofEnabled` menyembunyikan aksi upload/unggah ulang dan Choose QRIS langsung ke halaman pesanan) |
| `receipt_whatsapp` | hanya share/link WhatsApp (prop `whatsappShareEnabled`); route `/pesanan/{order}` tetap capability `receipt` |
| `datamining` | `datamining_run` |
| `exports` | `exports` |

Aturan:

1. Flag hanya boleh **mematikan** fitur yang capability-nya `true`.
2. Flag tidak boleh menyalakan fitur yang dipotong profil.
3. Jangan membaca `env('FEATURE_*')` langsung di controller/service; gunakan
   `App\Support\Feature`.
4. Default flag `true` adalah fail-safe server; Android tetap terpotong karena
   capability-nya `false`.

## 4. Gate per lapisan

```text
Request
  → profile.capability:<key>     # profil mengizinkan?
  → feature:<flag>               # kill switch server?
  → system.writable              # READ_ONLY/MAINTENANCE?
  → controller/action/service
```

- Route customer dimuat dengan `profile.capability` dan `feature:*`; Android
  tidak merender UI dan route-nya 404.
- Route API pelanggan `/api/pesanan*` memakai guard yang sama, bukan hanya
  disembunyikan dari UI.
- Android tidak memuat route `/pelanggan/*`, `/api/pesanan*`, maupun halaman
  pesanan publik `/pesanan/{order}` (`order.show`, capability `receipt`):
  semuanya 404. Tidak ada `receipt_token`; identitas publik memakai `public_id`
  UUID v4 36 karakter.
- Filament server memakai auto-discovery; Android memakai whitelist eksplisit
  (lihat [ADR-0009](../adr/0009-filament-whitelist-admin-lite.md)).
- Storage/queue/session mengikuti profil: VPS database/local disk, Vercel
  Turso/S3, Android SQLite/local storage/sync queue.
- `system.writable` dipasang pada route tulis; auth/logout dikecualikan.
- Halaman pesanan publik `/pesanan/{order}` hanya memakai capability `receipt`
  (bukan flag `receipt_whatsapp`); prop top-level `qrisProofEnabled` dan
  `whatsappShareEnabled` mengatur aksi UI/berbagi di halaman tanpa mematikan
  halaman publik.

## 5. Perbedaan profil

| Area | `vps` | `vercel` | `android` |
|---|---|---|---|
| Web server | NGINX + PHP-FPM | FrankenPHP container | NativePHP WebView |
| Database | SQLite file | Turso/libSQL | SQLite app storage |
| Session | database | cookie | database |
| Cache | database | array | database |
| Queue | database | tidak ada (`queue=false`; sync) | sync |
| Scheduler | cron/worker | tidak ada (`scheduler=false`) | tidak ada |
| Storage | local | S3/R2 (butuh kredensial bucket) | local |
| Filament | auto-discovery | auto-discovery | whitelist 7/4/5 |
| Customer | aktif | aktif | 404 |
| Data mining | run + snapshot | run sinkron + snapshot | snapshot |
| Auth | login | login | auto-login owner |

### Order pelanggan: draft dan submitted

- Draft hanya dibuat oleh checkout pelanggan (`customer_web`/`customer_api`),
  jadi hanya ada di `vps` dan `vercel`. Di `android` route customer 404 dan
  tidak ada draft yang dibuat.
- Identitas pelanggan di `vps`/`vercel` memakai Laravel session kanonik
  (`CustomerSession`: nama/phone, `customer_discount_access`, table); phone
  valid wajib 10–15 digit (`isValidPhone`, trim), `hasIdentity()` mensyaratkan
  nama + phone valid, dan sesi legacy phone invalid dirender Identity (tanpa
  redirect loop) serta dapat diperbaiki lewat POST valid. Shared prop `customer`
  hanya dikirim di route `customer.*`. `POST /pelanggan/identitas`
  (`customer.identity.submit`) memvalidasi phone 10–15 digit, mengikat
  identity/discount/meja, dan mengembalikan JSON 200 untuk axios atau redirect
  menu untuk form browser; `GET /pelanggan?meja=...` redirect ke menu bila
  identity valid + table sudah ada. `sessionStorage.minepos_customer` hanya
  cache/prefill. Checkout: bila identity server ada, nama/phone selalu dari
  server dan discount payload ditimpa hanya bila `discountAccess() !== null`
  (eksplisit false dipertahankan); identity ada tetapi discount null → payload
  discount fallback dan di-bind; tanpa identity server → payload
  identity/discount dipakai dan di-bind. History memakai phone server valid +
  `rememberedOrderIds` fallback (`?phone=` diabaikan; phone invalid/null hanya
  remembered IDs). Klien menolak cache invalid/corrupt/empty-phone dan guard
  table mismatch clear cache+cart redirect entry tanpa POST/reload. Di `android`
  seluruh route `/pelanggan/*` termasuk `customer.identity.submit` 404 sehingga
  tidak ada identity pelanggan.
- Checkout membuat order QR `draft` beserta reservasi stok. Tunai
  (`ChooseCash`/`chooseCash`) memindahkan `draft → submitted` dan langsung ke
  `/pesanan/{order}`. QRIS memakai deferred submit: bila
  `FEATURE_QRIS_PROOF=true` (`qrisProofEnabled=true`), konfirmasi QRIS tidak
  memanggil `qris-init` dan klien langsung menuju halaman unggah
  `/pelanggan/pesanan/{order}/pembayaran/qris` dengan order tetap `Draft`
  (`payment_method = null`); unggah bukti melakukan upload-and-submit QRIS
  atomik (`Draft → Submitted`, `payment_method = qris`, `qris_status =
  proof_submitted`, TTL acceptance di-reset), sedangkan **Lewati unggah bukti**
  memanggil `qris-init` (`Draft → Submitted`, `qris_status = null`) lalu
  `/pesanan/{order}`. Bila `FEATURE_QRIS_PROOF=false`, Choose QRIS memanggil
  `qris-init` lalu langsung ke `/pesanan/{order}` (route unggah tetap 404).
  `showChoose` hanya merender Draft dan mengalihkan non-draft ke
  `order.show`; `showQrisUpload` merender Draft pemilik serta
  submitted/pending belum diterima atau rejected, dan mengalihkan status
  accepted/terminal ke `order.show`. Halaman `/pesanan/{order}` dipakai publik
  dan pemilik; payload publik tidak memuat `phone` pelanggan maupun shared prop
  `customer`; tampilan publik
  read-only tanpa back/aksi pemilik/polling tetapi dapat menampilkan tombol
  share WhatsApp bila `FEATURE_RECEIPT_WHATSAPP=true` dan
  `cafe.whatsapp_number` diatur (`FEATURE_RECEIPT_WHATSAPP=false` tidak
  mematikan halaman). Navigasi pemilik bottom-only di
  `.receipt-page__actions`: awaiting primary **Kembali ke Riwayat**, rejected
  proof-enabled primary **Upload Ulang Bukti** + secondary **Kembali ke
  Riwayat**, `completed` primary **Pesan Lagi** + secondary **Kembali ke
  Riwayat**, `cancelled` **Kembali ke Riwayat**, accepted
  pending/processing/unpaid/default **Lihat Riwayat**; rejected flag QRIS mati
  memakai fallback **Kembali ke Riwayat**. `receipt_token` dan `receipt_footer`
  sudah dihapus. Submitted yang melewati
  `limits.customer_acceptance_ttl_minutes` (default 15 menit) tidak dapat
  diterima dan dibatalkan `SubmittedOrderReaper` dengan catatan
  `Tidak diterima kasir (kedaluwarsa)`; reservasi aktifnya dilepas. Draft
  dikecualikan dari riwayat pelanggan, daftar/query kasir dan aktif, dashboard,
  export, Filament, serta piutang di semua profil. Submitted tampil di riwayat
  pelanggan serta daftar/hitungan pending kasir, tetapi dikecualikan dari
  penjualan dashboard dan export Penjualan/Pendapatan & Laba sampai diterima.
- Reaping berjalan di request path: kedua reaper dipanggil saat order dibuat
  dan saat ketersediaan menu dibaca; `SubmittedOrderReaper` juga dipanggil
  sekali per GET terautentikasi kasir lewat middleware `TrackCashierHistory`
  (`1af814f9`, kecuali `kasir.order.create` yang sudah lewat jalur menu). Profil
  tanpa scheduler (mis. `vercel` Hobby) tetap menghapus draft kedaluwarsa (TTL
  reservasi + 5 menit) dan submitted kedaluwarsa serta melepas reservasinya.
  `vps` juga menjalankan keduanya lewat command terjadwal
  `stock:release-expired-reservations`.

## 6. Test dan verifikasi

```bash
php artisan profile:check
php artisan profile:check --profile=vps
php artisan profile:check --profile=vercel
php artisan profile:check --profile=android
php artisan test --filter=Profile
```

Test profil mencakup matriks capability, route gate, cut Android, scheduler,
terminal identity, runtime database, dan registry Filament. Test proses
terpisah diperlukan karena `APP_PROFILE` tidak boleh berubah di tengah request.

## 7. Gap yang diketahui

- `vercel` berjalan sebagai Hobby smoke dengan Turso/libSQL; driver vendor +
  patch sudah terpasang, tetapi kredensial S3/R2 belum dikonfigurasi/diverifikasi,
  `queue=false`, `scheduler=false`, dan tidak ada failover/PITR drill. Status
  **WAIVED — Hobby smoke only**, bukan production-ready.
- `android` sudah memiliki release APK yang terverifikasi di SM-T225 (16 KB
  aligned), tetapi kiosk/DPC, production keystore, dan lost-device procedure
  belum ada. Status **WAIVED — testing only**.
- `vps` belum diprovision; statusnya **UNVERIFIED LIVE**.
- `admin-lite` baru berupa capability/rencana, belum ada implementasi.
- Profil `vercel` tidak menjalankan queue worker/scheduler; command retensi
  (`exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`,
  `backup:verify`) tidak berjalan di Vercel (RK-07). Export dan mining tetap
  sinkron.
- Tidak ada klaim bahwa ketiga profil sudah diuji end-to-end di lingkungan
  nyata; verdict dan waiver ada di [`docs/acceptance.md`](../acceptance.md).

## 8. Referensi

- [ADR-0001: satu codebase, tiga profil](../adr/0001-one-codebase-three-profiles.md)
- [ADR-0008: fitur pelanggan server-only](../adr/0008-customer-server-only.md)
- [ADR-0009: Filament whitelist/admin-lite](../adr/0009-filament-whitelist-admin-lite.md)
- [ADR-0011: Vercel Daemons + Turso (status kini WAIVED)](../adr/0011-vercel-daemons-turso-blocked.md)
- [`docs/deployment/README.md`](../deployment/README.md)
