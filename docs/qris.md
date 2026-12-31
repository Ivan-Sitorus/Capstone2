# QRIS: Bukti Opsional

## Alur order pelanggan, draft, dan submitted

- Checkout pelanggan (`POST /api/pesanan`) membuat order QR berstatus `draft`
  (`payment_method = null`) beserta item dan reservasi stok. Draft tidak
  terlihat di riwayat pelanggan, daftar kasir/aktif, dashboard, export,
  Filament, maupun piutang.
- Di halaman "Pilih Cara Bayar"
  (`GET /pelanggan/pesanan/{order}/pembayaran`, `customer.payment.choose`),
  halaman hanya dirender untuk order `Draft`; seluruh status non-draft
  (`Submitted`, `Pending`, `Processing`, `Completed`, `Cancelled`, `Unpaid`)
  dialihkan ke `order.show`. Memilih tunai (`ChooseCash` → `OrderPaymentChoice`)
  memindahkan `draft → submitted` dengan `payment_method = cash` dan menetapkan
  kode order unik. Transisi sah dari draft hanya `submitted` atau `cancelled`,
  dan dua konfirmasi bersamaan hanya menghasilkan satu pemenang. Halaman pilih
  pembayaran tidak menampilkan badge status belum dikonfirmasi maupun modal
  tunai.
- **QRIS deferred submit (Option A)**:
  - Bila `qrisProofEnabled=true` (`FEATURE_QRIS_PROOF=true`), memilih QRIS lalu
    menekan konfirmasi **tidak** memanggil `POST /api/pesanan/{order}/bayar/qris`
    (`qris-init`). Klien langsung menavigasi ke halaman unggah
    `GET /pelanggan/pesanan/{order}/pembayaran/qris` (`customer.payment.qris`)
    dan order tetap `Draft` (`payment_method = null`). Draft tidak terlihat di
    riwayat, daftar/aktif kasir, dashboard, export, Filament, maupun piutang.
  - Di halaman unggah Draft, **unggah bukti** melakukan submit atomik
    upload-and-submit QRIS: `UploadQrisProofAction` menjalankan conditional
    update dalam transaksi terproteksi (`WHERE status = draft AND
    payment_method IS NULL`) yang memindahkan `Draft → Submitted`,
    menetapkan `payment_method = qris`, `qris_status = proof_submitted`,
    `payment_proof = path`, `rejection_note = null`, `qris_note = null`,
    `qris_resubmit_attempts = 0`, dan `updated_at = now()` (mereset TTL
    penerimaan). Respons sukses `{message, order_code, proof_url}`; file
    disimpan di disk privat sebelum transaksi dan dihapus bila konflik/error.
    Perubahan state Draft bersamaan (mis. tunai submit, accepted, atau bukti
    QRIS lain) menghasilkan 409, order tidak berubah, dan file dihapus.
  - **Lewati unggah bukti** pada Draft memanggil `POST
    /api/pesanan/{order}/bayar/qris` (`qris-init` / `ChooseQrisAction` →
    `OrderPaymentChoice::chooseQris`, perilaku Draft→Submitted `qris` tidak
    berubah, `qris_status = null`, tanpa bukti, attempts 0), lalu menavigasi ke
    `/pesanan/{order}`. Pada order non-draft, **Lewati unggah bukti** langsung
    menavigasi ke `/pesanan/{order}` tanpa POST. Setelah unggah berhasil atau
    skip, klien menavigasi ke `/pesanan/{order}`; tidak ada layar sukses
    terpisah ("Bukti Dikirim!" tidak ada).
  - Bila `qrisProofEnabled=false`, memilih QRIS tetap memanggil `POST
    /api/pesanan/{order}/bayar/qris` (`qris-init`) untuk memindahkan
    `draft → submitted`, lalu langsung menavigasi ke `/pesanan/{order}` tanpa
    menyentuh route unggah; route `GET .../pembayaran/qris` tetap digate
    `feature:qris_proof` (404 saat flag mati).
  - Tombol **Kembali** di halaman unggah Draft menuju
    `customer.payment.choose` (label `Kembali ke pilihan pembayaran`); pada
    order non-draft menuju `/pesanan/{order}` (label `Kembali ke halaman
    pesanan`). Kontrol upload/skip/back nonaktif selama proses/navigasi dan
    state di-reset hanya saat error.
  - Draft yang membuka `/pesanan/{order}` sebagai pemilik diarahkan ke halaman
    pilih pembayaran, sedangkan publik mendapat 404.
- **Tunai** → klien menavigasi ke halaman pesanan/struk terpadu
  `GET /pesanan/{order}` (`order.show`); alur tunai tidak berubah.
- `CustomerPaymentController::showChoose()` mengirim `order`/`items` dari cache
  dan menambahkan top-level `qrisProofEnabled` = `Feature::enabled('qris_proof')`
  di luar `Cache::remember` (tidak ikut stale), serta `table_number` bertipe
  integer atau null; payload cache/flag dipertahankan untuk Draft.
- Halaman unggah QRIS (`QrisUpload`, route `GET
  /pelanggan/pesanan/{order}/pembayaran/qris` dengan middleware
  `feature:qris_proof`, 404 saat `FEATURE_QRIS_PROOF=false`) dirender untuk
  Draft milik pemilik (tanpa redirect Draft→pilih pembayaran) dan untuk status
  `submitted`/`pending` yang belum diterima atau `rejected`. Status `pending`
  dengan `qris_status = accepted`, `processing`, `completed`, dan `cancelled`
  dialihkan ke `/pesanan/{order}`. Payload `order` menyertakan `status`
  terserialisasi sebagai string (`draft|submitted|pending|...`) bersama
  `id`/`public_id`/`order_code`/`total_amount`. Unggah ulang pada
  Submitted/Pending yang sudah ada mempertahankan perilaku lama: TTL tidak
  diperpanjang, attempts bertambah dan dibatasi 3, serta accepted/terminal/
  non-QRIS ditolak 409.
- Pesanan `submitted` menunggu penerimaan kasir dalam batas
  `limits.customer_acceptance_ttl_minutes` (default 15 menit,
  `LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES`). Penerimaan tunai lewat
  `acceptSubmitted` (`submitted → pending`, hanya untuk tunai; QRIS ditolak);
  penerimaan QRIS lewat endpoint `acceptQris` memindahkan `submitted`/`pending`
  ke `pending` dengan `qris_status = accepted`. `startProcessing` memindahkan
  `pending → processing` dan untuk QRIS mensyaratkan `qris_status = accepted`.
  Submitted yang melewati TTL tidak dapat diterima meski reaper belum berjalan;
  `SubmittedOrderReaper` membatalkannya dengan catatan
  `Tidak diterima kasir (kedaluwarsa)` dan melepas reservasi. Reaper berjalan
  oportunistik saat order dibuat, pembacaan menu, sekali per GET terautentikasi
  kasir lewat middleware `TrackCashierHistory` (`1af814f9`; `kasir.order.create`
  dikecualikan karena sudah lewat jalur menu), serta lewat command
  `stock:release-expired-reservations`.
- Checkout ulang oleh sesi yang sama melepas reservasi dan mengganti draft
  sebelumnya. Draft yang ditinggalkan dihapus `DraftOrderReaper` setelah TTL
  reservasi + 5 menit dan reservasinya dilepas; reaper berjalan oportunistik
  di request path serta lewat command `stock:release-expired-reservations`.

State machine QRIS di bawah berlaku sejak Draft (upload bukti/skip) dan setelah
pelanggan memilih QRIS (`payment_method = qris`, status `submitted` atau
`pending`):

## State machine

```
draft --(upload bukti qris-proof)--> submitted/qris/proof_submitted --(kasir terima)--> accepted (pending) --> processing
  |                                             |
  |                                             +--(kasir tolak)--> rejected --(upload ulang, max 3)--> proof_submitted
  |
  +--(lewati bukti / qris-init)--> submitted/qris (tanpa bukti) --(kasir terima)--> accepted (tanpa bukti, pending) --> processing
```

- Draft yang diunggah buktinya langsung menjadi `submitted` dengan
  `payment_method = qris`, `qris_status = proof_submitted`, dan `payment_proof`
  terisi; Draft yang dilewati menjadi `submitted` dengan `payment_method = qris`
  dan `qris_status = null`. `showChoose` dan `showQrisUpload` mengalihkan status
  yang tidak lagi valid ke `order.show` (kecuali Draft pada QrisUpload yang
  dirender untuk pemilik).

- `orders.qris_status`: `null` (order QRIS `submitted`/`pending` yang belum
  mengirim bukti), `proof_submitted`, `accepted`, `rejected`.
- Penerimaan tanpa bukti menyimpan `orders.qris_note = 'diterima tanpa bukti'`
  sebagai catatan audit.
- Penerimaan kasir mengubah status order ke `pending` dengan
  `qris_status = accepted`; `processing` baru dicapai lewat `startProcessing`
  dari `pending` (QRIS wajib `accepted`). `OrderCard` kasir menonaktifkan menu
  `Diproses` (`processing`) selama QRIS `pending` belum diterima (`c9bed1de`).
- Draft (`payment_method = null`) boleh mengunggah bukti sebagai
  upload-and-submit atomik: `Draft → Submitted` dengan `payment_method = qris`,
  `qris_status = proof_submitted`, dan `updated_at = now()` sehingga TTL
  penerimaan kasir dimulai atau direset. Pada status `submitted`/`pending`
  QRIS yang belum diterima (`qris_status != accepted`), unggah atau unggah
  ulang bukti (termasuk penggantian bukti dan setelah ditolak) diizinkan
  dengan batas maksimal 3 kali unggah ulang; `updated_at`/TTL penerimaan kasir
  dipertahankan (tidak diperpanjang). Pesanan accepted/terminal atau non-QRIS
  ditolak 409. Perilaku penolakan dan unggah ulang bukti tidak berubah.

## Halaman pelanggan terpadu

Semua metode pembayaran memakai satu halaman pesanan/struk terpadu:

```
GET /pesanan/{order}   name: order.show
```

Route publik tanpa login dengan middleware `profile.capability:receipt`;
`ReceiptController::show(Order $order)` merender Inertia `Receipt/Show`
(`resources/js/features/receipt/pages/Show.tsx`). `order` di-resolve dari
`public_id` UUID v4 36 karakter. Halaman ini menggantikan halaman status
pelanggan lama `/pelanggan/pesanan/{order}/status` (`customer.order.status`,
`CustomerOrderController::showStatus`, halaman `Customer/Order/Status`) dan
halaman `QrisStatus`; keduanya sudah dihapus beserta entrypoint, komponen,
tipe, dan test-nya.

Payload `ReceiptController::show()`:

- `order`: data struk/status termasuk `qris_status` dan `rejection_note`,
  `items`, `table_number` (`number | null`), `payments` (termasuk
  `payment_method: PaymentMethod | null`); tanpa `receipt_token` dan tanpa
  `phone` (PII pelanggan tidak diekspos di payload publik).
- `cafe`: profil cafe + `receipt_title`, `receipt_header`; tanpa
  `receipt_footer`.
- `receiptUrl`: `/pesanan/{public_id}`.
- `isOwner`: `CustomerSession::owns($order)`.
- `qrisProofEnabled`: `Feature::enabled('qris_proof')` (top-level).
- `whatsappShareEnabled`: `Feature::enabled('receipt_whatsapp')` (top-level).

`CustomerPaymentController::showChoose()` hanya merender Draft; status
non-draft dialihkan ke `order.show`. Untuk Draft, ia mengirim `order`/`items`
dan `table_number` (integer|null) dari cache, ditambah top-level
`qrisProofEnabled` = `Feature::enabled('qris_proof')` yang dihitung di luar
cache.

Perilaku halaman:

- **Publik (`isOwner=false`)**: read-only, tanpa tautan kembali, tombol aksi
  pemilik, polling, teks polling, atau navigasi pelanggan. Banner/notice status
  tampil sebagai informasi. Satu-satunya aksi opsional yang dapat tampil di
  publik adalah tombol/bagian share WhatsApp (`wa.me`) bila
  `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur; tanpa
  pengecualian WhatsApp tersebut tidak ada tombol aksi di tampilan publik.
- **Pemilik (`isOwner=true`)**: seluruh navigasi hanya ada di bottom action
  `.receipt-page__actions` (tidak ada blok/tombol back di atas;
  `.receipt-page__top`/`.receipt-page__back` sudah dihapus). `submitted` (tunai
  maupun QRIS belum diterima) dan `pending` QRIS belum diterima menampilkan
  "Menunggu Konfirmasi Kasir" dengan tombol utama **Kembali ke Riwayat** ke
  `/pelanggan/riwayat` dan tombol sekunder opsional
  **Upload Bukti Pembayaran (opsional)** ke
  `/pelanggan/pesanan/{order}/pembayaran/qris` hanya bila `qrisProofEnabled`
  true dan bukti belum dikirim (bila flag false tombol opsional disembunyikan);
  `proof_submitted` menampilkan "Bukti pembayaran sudah dikirim. Menunggu
  verifikasi kasir."; `rejected` menampilkan "Bukti Pembayaran Ditolak" +
  primary **Upload Ulang Bukti** ke halaman unggah QRIS lalu secondary
  **Kembali ke Riwayat** bila `qrisProofEnabled` true, atau fallback primary
  **Kembali ke Riwayat** dengan deskripsi banner `Hubungi kasir untuk bantuan
  lebih lanjut.` bila flag false; heading penolakan dan notice **Alasan** tetap
  tampil untuk publik maupun pemilik; `pending` accepted → "Menunggu
  Diproses"; `processing` → "Pembayaran Dikonfirmasi!"; `completed` →
  primary **Pesan Lagi** (menu) lalu secondary **Kembali ke Riwayat**;
  `cancelled` hanya menampilkan baris Status + notice **Alasan** opsional bila
  ada `rejection_note` (tanpa banner "Pesanan Dibatalkan") dan tombol pemilik
  **Kembali ke Riwayat**; accepted `pending`/`processing`/`unpaid`/default →
  **Lihat Riwayat**. Publik tetap tanpa aksi/back/polling.
- `whatsappShareEnabled=false` (`FEATURE_RECEIPT_WHATSAPP=false`) tidak
  mematikan halaman publik `/pesanan/{order}` (route tetap hanya capability
  `receipt`); tombol/bagian share WhatsApp disembunyikan. Saat flag true dan
  `cafe.whatsapp_number` diisi, tombol share tampil untuk publik maupun
  pemilik.
- Polling berjalan tiap 15 detik dengan teks "Halaman ini otomatis update
  setiap 15 detik" hanya untuk pemilik pada status aktif dan bukan bukti
  ditolak; polling berhenti untuk `completed`/`cancelled`/bukti ditolak.
  `completed`/`cancelled` tidak menampilkan banner menunggu; baris **Status**
  pada struk selalu ada.
- Footer struk tidak lagi dirender (`receipt_footer` dihapus end-to-end); teks
  luar "Struk digital ini dapat dibuka kapan saja melalui tautan yang sama."
  tetap ada. Detail lengkap ada di [`receipt.md`](receipt.md).

## Route

Semua URL pelanggan dan kasir memakai path Indonesia; tidak ada alias/redirect
path lama. Nama route internal sebagian besar dipertahankan.

| Aksi | Method + Path | Nama route |
|---|---|---|
| Simpan order pelanggan | `POST /api/pesanan` | `customer.order.store` |
| Halaman pilih pembayaran | `GET /pelanggan/pesanan/{order}/pembayaran` | `customer.payment.choose` |
| Pilih tunai | `POST /api/pesanan/{order}/bayar/tunai` | `customer.payment.cash` |
| Pilih QRIS (flag `qris_proof` off) / lewati unggah bukti Draft | `POST /api/pesanan/{order}/bayar/qris` | `customer.payment.qris-init` |
| Form unggah bukti QRIS pelanggan (404 saat `FEATURE_QRIS_PROOF=false`) | `GET /pelanggan/pesanan/{order}/pembayaran/qris` | `customer.payment.qris` |
| Unggah bukti | `POST /api/pesanan/{order}/bukti-qris` | `customer.payment.qris-proof` |
| Halaman pesanan/struk terpadu (tunai & QRIS, pemilik & publik) | `GET /pesanan/{order}` | `order.show` |
| Lihat bukti (signed, 5 menit) | `GET /kasir/pesanan/{order}/qris/bukti` | `kasir.order.qris.proof` |
| Terima QRIS (dengan/tanpa bukti) | `POST /kasir/pesanan/{order}/qris/terima` | `kasir.order.qris.accept` |
| Tolak bukti | `POST /kasir/pesanan/{order}/qris/tolak` | `kasir.order.qris.reject` |
| Terima pesanan tunai submitted | `PATCH /kasir/pesanan/{order}/status` (`status=pending`) | `kasir.order.update-status` |
| Batalkan pesanan | `PATCH /kasir/pesanan/{order}/batal` | `kasir.order.cancel` |
| Dashboard kasir | `GET /kasir/dasbor` | `kasir.dashboard` |
| Status auth tidak tersedia (Android) | `GET /kasir/autentikasi-tidak-tersedia` | `kasir.auth-unavailable` |

Route tetap yang tidak diubah: `/kasir/login`, `/logout`,
`/pelanggan/login`, `/kasir/pesanan/{order}/whatsapp-link`,
`/kasir/pesanan/{order}/status`, `/pelanggan/menu*`, `/admin`, `/up`. Route
legacy `konfirmasi-qris`, `tolak-qris`, `qris/resubmit`, `/struk-pesanan/*`,
`receipt.show-by-token`, `/pelanggan/pesanan/{order}/status`, dan
`customer.order.status` sudah dihapus tanpa alias.

## Penyimpanan

- Disk logis privat `private`, direktori `qris-proofs` (disk lokal `private`
  di vps/android, `private-s3` di vercel).
- URL publik tidak pernah dibuat; akses hanya lewat URL bertanda tangan 5 menit
  (relatif, `signed:relative`, agar cocok dengan profil Vercel tanpa trusted
  proxy).
- Maksimal 3 unggahan ulang; file lama dihapus saat diganti atau saat bukti
  diterima/ditolak.

## Test

Test backend (`CustomerQrisPaymentPageTest`, `QrisProofUploadTest`,
`DraftOrderFlowTest`, `PublicReceiptTest`) mencakup default flag true dan flag
low `features.qris_proof=false`: Choose QRIS proof-enabled tidak POST
`qris-init` dan tetap Draft; QrisUpload Draft mengunggah bukti sebagai
upload-and-submit atomik (`Draft → Submitted`, `qris_status =
proof_submitted`, TTL reset) atau skip via `qris-init`; `showChoose` non-draft
dialihkan ke `order.show`; `showQrisUpload` merender Draft pemilik dan
mengalihkan status accepted/terminal; konflik Draft bersamaan 409; flag low
`qrisProofEnabled=false` tetap 200 untuk Choose, route unggah QRIS 404,
`qris-init` berhasil (`draft → submitted` QRIS), `/pesanan/{order}` 200, tombol
upload opsional/unggah ulang tersembunyi, fallback rejected, payload tanpa
`order.phone` (dan `missing('customer')` pada publik). Verifikasi lokal terbaru
2026-12-31: PHPUnit **1728/21345** (memory 06:27.829, 232.50 MB, `4c2486fd`;
final file-DB clean rerun 05:17.365, 232.50 MB, `4c2486fd`; targeted
`QrisProofUploadTest` 11/78, QRIS/Owner 280/3044, customer 69/741 sebelumnya;
sebelumnya 1715/21207 di `490eea64` memory 06:15.446/final file-DB 06:19.664
historis; 1697/20990 di `af876b6e`, 1697/20989 di `4d566515`/`70b0f382`,
1690/20832 di `3dad9df7`, dan 1688/20784 di `54499965` historis; file-DB
`c92ff373` 07:28.716 historis), Vitest **390/34** (`4c2486fd`, 58.87s;
parallel final run 81.08s historical; typecheck pass; previous `367/34` di
`490eea64` 50.42s historis, `333/32` di `af876b6e` 67.66s historis; `328/32`
di `452ba01e` historis), Playwright **116/116** (`4c2486fd`, 8.3m final rerun
clean; run paralel pertama 115/116 timeout screenshot visual 5000ms baseline
byte-identical; targeted subset 9 passed; no spec/baseline changes; CSS budget
20,540 B gzip; tidak ada baseline berubah; regresi draft-sebelum-upload/back
ke Choose, bottom-only receipt nav, dan identity session; sebelumnya 116/116 di
`4391f76e` 5.7m historis, 114/114 di `67f3921a` historis).
