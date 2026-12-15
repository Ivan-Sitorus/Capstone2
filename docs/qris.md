# QRIS: Bukti Opsional

## Alur order pelanggan dan draft

- Checkout pelanggan (`POST /api/pesanan`) membuat order QR berstatus `draft`
  (`payment_method = null`) beserta item dan reservasi stok. Draft tidak
  terlihat di riwayat pelanggan, daftar kasir/aktif, dashboard, export,
  Filament, maupun piutang; halaman status/QRIS untuk draft diarahkan kembali
  ke halaman "Pilih Cara Bayar".
- Di halaman "Pilih Cara Bayar", memilih QRIS (`ChooseQris` →
  `OrderPaymentChoice`) memindahkan `draft → pending` dengan
  `payment_method = qris`; memilih tunai (`ChooseCash`) juga `draft → pending`.
  Transisi sah dari draft hanya `pending` atau `cancelled`, dan dua konfirmasi
  bersamaan hanya menghasilkan satu pemenang.
- Checkout ulang oleh sesi yang sama melepas reservasi dan mengganti draft
  sebelumnya. Draft yang ditinggalkan dihapus `DraftOrderReaper` setelah TTL
  reservasi + 5 menit dan reservasinya dilepas; reaper berjalan oportunistik
  di request path serta lewat command `stock:release-expired-reservations`.

State machine QRIS di bawah berlaku setelah order terkonfirmasi (`pending`
dengan `payment_method = qris`):

## State machine

```
pending --(upload bukti)--> proof_submitted --(kasir terima)--> accepted --> paid (processing)
   |                                  |
   |                                  +--(kasir tolak)--> rejected --(upload ulang, max 3)--> proof_submitted
   |
   +--(pelanggan lewati bukti)--> accepted (tanpa bukti) --> paid (processing)
```

- `orders.qris_status`: `null` (order QRIS `pending` yang sudah dikonfirmasi),
  `proof_submitted`, `accepted`, `rejected`.
- Penerimaan tanpa bukti menyimpan `orders.qris_note = 'diterima tanpa bukti'`
  sebagai catatan audit.
- `paid` direpresentasikan oleh `orders.status = processing` setelah kasir
  menerima pembayaran.

## Route

| Aksi | Route |
|---|---|
| Pilih QRIS | `POST /api/pesanan/{order}/pay/qris` |
| Unggah bukti | `POST /api/pesanan/{order}/qris-proof` |
| Lihat bukti (signed) | `GET /kasir/pesanan/{order}/qris/proof` |
| Terima (dengan/tanpa bukti) | `POST /kasir/pesanan/{order}/qris/accept` |
| Tolak bukti | `POST /kasir/pesanan/{order}/qris/reject` |

Route legacy `konfirmasi-qris`, `tolak-qris`, dan `qris/resubmit` sudah dihapus.

## Penyimpanan

- Disk privat `local`, direktori `qris-proofs`.
- URL publik tidak pernah dibuat; akses hanya lewat URL bertanda tangan 5 menit.
- Maksimal 3 unggahan ulang; file lama dihapus saat diganti atau saat bukti
  diterima/ditolak.
