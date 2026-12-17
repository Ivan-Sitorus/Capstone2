# QRIS: Bukti Opsional

## Alur order pelanggan, draft, dan submitted

- Checkout pelanggan (`POST /api/pesanan`) membuat order QR berstatus `draft`
  (`payment_method = null`) beserta item dan reservasi stok. Draft tidak
  terlihat di riwayat pelanggan, daftar kasir/aktif, dashboard, export,
  Filament, maupun piutang.
- Di halaman "Pilih Cara Bayar"
  (`GET /pelanggan/pesanan/{order}/pembayaran`, `customer.payment.choose`),
  memilih QRIS (`ChooseQris` → `OrderPaymentChoice`) atau tunai (`ChooseCash`)
  memindahkan `draft → submitted` dengan `payment_method = qris`/`cash`;
  memilih tunai juga menetapkan kode order unik. Transisi sah dari draft hanya
  `submitted` atau `cancelled`, dan dua konfirmasi bersamaan hanya menghasilkan
  satu pemenang. Halaman pilih pembayaran tidak menampilkan badge status belum
  dikonfirmasi maupun modal tunai.
- Setelah memilih:
  - **QRIS** → klien menavigasi ke halaman unggah
    `GET /pelanggan/pesanan/{order}/pembayaran/qris` (`customer.payment.qris`)
    terlebih dahulu, bukan langsung ke halaman pesanan.
  - **Tunai** → klien menavigasi ke halaman pesanan/struk terpadu
    `GET /pesanan/{order}` (`order.show`).
  - Draft yang membuka halaman pilih pembayaran tetap di halaman tersebut;
    draft yang membuka halaman unggah QRIS diarahkan ke halaman pilih
    pembayaran; draft yang dibuka pemilik pada `/pesanan/{order}` diarahkan ke
    halaman pilih pembayaran, sedangkan publik mendapat 404.
- Halaman unggah QRIS (`QrisUpload`) hanya dirender untuk status
  `submitted`/`pending` yang belum diterima atau `rejected`. Status `pending`
  dengan `qris_status = accepted`, `processing`, `completed`, dan `cancelled`
  dialihkan ke `/pesanan/{order}`. Setelah unggah berhasil atau memilih
  **Lewati unggah bukti**, klien menavigasi ke `/pesanan/{order}`; tidak ada
  layar sukses terpisah ("Bukti Dikirim!" tidak ada).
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

State machine QRIS di bawah berlaku setelah pelanggan memilih QRIS
(`payment_method = qris`, status `submitted` atau `pending`):

## State machine

```
submitted/pending --(upload bukti)--> proof_submitted --(kasir terima)--> accepted (pending) --> processing
        |                                     |
        |                                     +--(kasir tolak)--> rejected --(upload ulang, max 3)--> proof_submitted
        |
        +--(pelanggan lewati bukti)--> accepted (tanpa bukti, pending) --> processing
```

- `orders.qris_status`: `null` (order QRIS `submitted`/`pending` yang belum
  mengirim bukti), `proof_submitted`, `accepted`, `rejected`.
- Penerimaan tanpa bukti menyimpan `orders.qris_note = 'diterima tanpa bukti'`
  sebagai catatan audit.
- Penerimaan kasir mengubah status order ke `pending` dengan
  `qris_status = accepted`; `processing` baru dicapai lewat `startProcessing`
  dari `pending` (QRIS wajib `accepted`). `OrderCard` kasir menonaktifkan menu
  `Diproses` (`processing`) selama QRIS `pending` belum diterima (`c9bed1de`).
- Bukti hanya boleh diunggah untuk `payment_method = qris` pada status
  `submitted`/`pending`; unggahan ditolak 409 bila bukti sudah diterima, dan
  pengunggahan ulang dibatasi maksimal 3 kali. Unggah/tolak bukti tidak
  memperpanjang TTL penerimaan kasir.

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
  `items`, `table_number`, `payments`; tanpa `receipt_token`.
- `cafe`: profil cafe + `receipt_title`, `receipt_header`; tanpa
  `receipt_footer`.
- `receiptUrl`: `/pesanan/{public_id}`.
- `isOwner`: `CustomerSession::owns($order)`.

Perilaku halaman:

- **Publik (`isOwner=false`)**: read-only, tanpa tautan kembali, tombol aksi,
  polling, teks polling, atau navigasi pelanggan. Banner/notice status tampil
  sebagai informasi.
- **Pemilik (`isOwner=true`)**: tautan **Kembali** ke `/pelanggan/riwayat`;
  `submitted` (tunai maupun QRIS belum diterima) dan `pending` QRIS belum
  diterima menampilkan "Menunggu Konfirmasi Kasir" dengan tombol utama
  **Oke** ke `/pelanggan/riwayat` dan tombol sekunder opsional **Upload Bukti
  Pembayaran (opsional)** ke
  `/pelanggan/pesanan/{order}/pembayaran/qris` (bila bukti belum dikirim);
  `proof_submitted` menampilkan "Bukti pembayaran sudah dikirim. Menunggu
  verifikasi kasir."; `rejected` menampilkan "Bukti Pembayaran Ditolak" +
  **Upload Ulang Bukti** ke halaman unggah QRIS; `pending` accepted →
  "Menunggu Diproses"; `processing` → "Pembayaran Dikonfirmasi!"; `completed`
  → **Pesan Lagi** (menu); `cancelled` → "Pesanan Dibatalkan" +
  **Kembali ke Riwayat**. Notice **Alasan** (`rejection_note`) tampil untuk
  bukti ditolak atau pembatalan.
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
| Pilih QRIS | `POST /api/pesanan/{order}/bayar/qris` | `customer.payment.qris-init` |
| Form unggah bukti QRIS pelanggan | `GET /pelanggan/pesanan/{order}/pembayaran/qris` | `customer.payment.qris` |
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
