# QRIS: Bukti Opsional

## State machine

```
pending --(upload bukti)--> proof_submitted --(kasir terima)--> accepted --> paid (processing)
   |                                  |
   |                                  +--(kasir tolak)--> rejected --(upload ulang, max 3)--> proof_submitted
   |
   +--(pelanggan lewati bukti)--> accepted (tanpa bukti) --> paid (processing)
```

- `orders.qris_status`: `null` (pending), `proof_submitted`, `accepted`,
  `rejected`.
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
