# QRIS: Bukti Opsional

## Alur order pelanggan, draft, dan submitted

- Checkout pelanggan (`POST /api/pesanan`) membuat order QR berstatus `draft`
  (`payment_method = null`) beserta item dan reservasi stok. Draft tidak
  terlihat di riwayat pelanggan, daftar kasir/aktif, dashboard, export,
  Filament, maupun piutang; halaman status/QRIS untuk draft diarahkan kembali
  ke halaman "Pilih Cara Bayar".
- Di halaman "Pilih Cara Bayar", memilih QRIS (`ChooseQris` →
  `OrderPaymentChoice`) atau tunai (`ChooseCash`) memindahkan `draft → submitted`
  dengan `payment_method = qris`/`cash`; memilih tunai juga menetapkan kode
  order unik. Transisi sah dari draft hanya `submitted` atau `cancelled`, dan
  dua konfirmasi bersamaan hanya menghasilkan satu pemenang. Halaman pilih
  pembayaran tidak lagi menampilkan badge status belum dikonfirmasi maupun modal
  tunai; setelah memilih tunai atau QRIS, pelanggan diarahkan ke halaman status
  kanonik `/pelanggan/pesanan/{public_id}/status`.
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

## Halaman pelanggan

Semua metode pembayaran memakai satu halaman status kanonik
`GET /pelanggan/pesanan/{order}/status` (`customer.order.status`, halaman
`Customer/Order/Status`, komponen
`resources/js/features/customer/pages/Order/Status.tsx`). Halaman `QrisStatus`
(entrypoint `resources/js/Pages/Customer/Payment/QrisStatus.tsx`, halaman
fitur, dan tipe `CustomerQrisStatusPageProps`) sudah dihapus; state-nya
digabung ke halaman status kanonik:

- `submitted` (tunai maupun QRIS yang belum diterima): label "Menunggu
  Konfirmasi Kasir" dengan tombol utama **Oke** menuju `/pelanggan/riwayat`.
  Untuk QRIS yang belum diterima tersedia tombol sekunder opsional **Upload
  Bukti Pembayaran (opsional)** menuju `/pelanggan/pesanan/{order}/payment/qris`.
- `proof_submitted`: menampilkan "Bukti pembayaran sudah dikirim. Menunggu
  verifikasi kasir." dan tidak menawarkan unggah lagi.
- `rejected`: label "Bukti Pembayaran Ditolak" dengan tombol **Upload Ulang
  Bukti** menuju halaman unggah QRIS.
- `pending` yang sudah diterima: "Menunggu Diproses"; `processing`:
  "Pembayaran Dikonfirmasi!"; `completed`: "Pesanan Selesai!"; `cancelled`:
  "Pesanan Dibatalkan".
- Payload `CustomerOrderController::showStatus()` memuat `items`,
  `table_number`, `qris_status`, dan `rejection_note`; daftar item, meja, dan
  metode pembayaran ditampilkan di halaman. Method lama `status(string $code)`
  sudah dihapus.
- Polling berjalan tiap 15 detik dengan teks "Halaman ini otomatis update setiap
  15 detik" dan dihentikan saat status terminal (`completed`/`cancelled`) atau
  bukti ditolak. Draft tetap diarahkan ke halaman "Pilih Cara Bayar".

Halaman `GET /pelanggan/pesanan/{order}/payment/qris` hanya merender form
unggah (`QrisUpload`) untuk status `submitted`/`pending` yang belum diterima
atau `rejected`; status `pending` dengan `qris_status = accepted`, `processing`,
`completed`, dan `cancelled` dialihkan ke `customer.order.status`
(`orderData()` dihapus). Setelah unggah berhasil, `QrisUpload` langsung
menavigasi ke halaman status kanonik tanpa layar sukses terpisah ("Bukti
Dikirim!" tidak ada).

## Route

| Aksi | Route |
|---|---|
| Pilih QRIS | `POST /api/pesanan/{order}/pay/qris` |
| Unggah bukti | `POST /api/pesanan/{order}/qris-proof` |
| Halaman status pelanggan (tunai & QRIS) | `GET /pelanggan/pesanan/{order}/status` |
| Form unggah bukti QRIS pelanggan | `GET /pelanggan/pesanan/{order}/payment/qris` |
| Lihat bukti (signed) | `GET /kasir/pesanan/{order}/qris/proof` |
| Terima QRIS (dengan/tanpa bukti) | `POST /kasir/pesanan/{order}/qris/accept` |
| Tolak bukti | `POST /kasir/pesanan/{order}/qris/reject` |
| Terima pesanan tunai submitted | `PATCH /kasir/pesanan/{order}/status` (`status=pending`) |

Route legacy `konfirmasi-qris`, `tolak-qris`, dan `qris/resubmit` sudah dihapus.

## Penyimpanan

- Disk logis privat `private`, direktori `qris-proofs` (disk lokal `private`
  di vps/android, `private-s3` di vercel).
- URL publik tidak pernah dibuat; akses hanya lewat URL bertanda tangan 5 menit.
- Maksimal 3 unggahan ulang; file lama dihapus saat diganti atau saat bukti
  diterima/ditolak.
