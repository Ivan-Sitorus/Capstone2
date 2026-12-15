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
  dua konfirmasi bersamaan hanya menghasilkan satu pemenang.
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

Route `GET /pelanggan/pesanan/{order}/payment/qris` merender `QrisStatus` untuk
status `processing`/`completed`/`cancelled` dan `pending` dengan
`qris_status = accepted`; status lain (`submitted`, `pending` belum diterima,
`rejected`) merender `QrisUpload`. `QrisStatus` memiliki cabang `cancelled`
dan menghentikan polling saat selesai/dibatalkan/ditolak; polling berjalan tiap
15 detik dan teks copy menyebut pembaruan otomatis setiap 15 detik (`c9bed1de`).

## Route

| Aksi | Route |
|---|---|
| Pilih QRIS | `POST /api/pesanan/{order}/pay/qris` |
| Unggah bukti | `POST /api/pesanan/{order}/qris-proof` |
| Halaman QRIS pelanggan | `GET /pelanggan/pesanan/{order}/payment/qris` |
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
