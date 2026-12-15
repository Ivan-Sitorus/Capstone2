# Piutang (Receivable) — Ledger dan Hak Akses

Dokumen ini menjelaskan model data, aturan status, dan hak akses modul piutang
dengan kolom ledger yang dibuat langsung oleh baseline
`2026_06_28_000011_create_order_payments_table` (lihat
`docs/migrations-baseline.md`).

## Model data

Piutang adalah `orders` dengan `payment_method = pay_later` dan
`order_type = cashier`. Pembayaran disimpan sebagai baris `order_payments`
(ledger), bukan kolom agregat di `orders`.

| Kolom `order_payments` | Fungsi |
|---|---|
| `order_id` | Order pemilik pembayaran |
| `amount` | Nominal pembayaran (integer rupiah) |
| `payment_date` | Tanggal pembayaran |
| `payment_method` | `cash`, `qris`, atau `transfer` |
| `cashier_id` | User yang mencatat pembayaran (nullable, `nullOnDelete`) |
| `note` | Catatan bebas; saat void diisi `Void: <alasan>` |
| `voided_at` | Null = aktif; terisi = pembayaran dibatalkan (tidak dihapus) |

## Sumber kebenaran status

`Order::recalculatePaymentStatus()` adalah satu-satunya tempat status piutang
ditentukan:

- `paid_amount` = jumlah `amount` pada baris `order_payments` yang `voided_at IS NULL`.
- `remaining_amount` = `max(0, total_amount - paid_amount)`.
- `is_paid` = `remaining_amount === 0`.
- `pay_later` dengan pembayaran < total → status `unpaid`.
- `pay_later` dengan pembayaran >= total → status `completed`.
- Pesanan non-`pay_later` dianggap sudah dibayar di kasir (`paid_amount = total_amount`).

Order yang berstatus `cancelled` tidak diubah oleh rekalkulasi. Order berstatus
`draft` (checkout pelanggan QR yang belum memilih metode bayar) bukan piutang:
`payment_method` masih `null`, tidak dihitung rekalkulasi ini, dan dikecualikan
dari daftar piutang kasir/admin serta lampiran pembayaran piutang pada export.

## Alur tulis

Semua penulisan pembayaran melewati `App\Services\ReceivableService`:

- `recordPayment(Order $order, array $data, User $actor)`
  - Transaksi database + `lockForUpdate()` pada baris order.
  - Validasi: order harus `pay_later`, `0 < amount <= remaining_amount`,
    metode harus `cash`/`qris`/`transfer`.
  - Membuat baris ledger lalu memanggil `recalculatePaymentStatus()`.
- `voidPayment(OrderPayment $payment, User $actor, string $reason)`
  - Hanya `UserRole::Admin`; kasir mendapat `AuthorizationException`.
  - Mengisi `voided_at` dan menambahkan alasan ke `note`; baris tidak dihapus.
- `createReceivable(array $data, User $actor)`
  - Dipakai halaman admin "Buat Piutang".
  - Mengisi `order_type`, `cost_price` item, memotong stok lewat
    `InventoryService::processSaleForOrder()`, dan mencatat pembayaran awal
    lewat `recordPayment()`.

## Titik masuk UI

| Area | Route / komponen | Izin |
|---|---|---|
| Kasir — daftar & bayar | `GET /kasir/piutang` (`kasir.receivables.index`) | role `cashier` |
| Kasir — catat pembayaran | `POST /kasir/piutang/{order}/pembayaran` (`kasir.receivables.pay`) | role `cashier` |
| Kasir — Pesanan Aktif | `GET /kasir/pesanan-aktif` | role `cashier`; memuat `is_paid`, `paid_amount`, `remaining_amount` |
| Admin — daftar | Filament resource `Piutang` (`/admin/piutang`) | role `admin` |
| Admin — buat piutang | Create action di halaman Piutang | role `admin` |
| Admin — catat pembayaran | `RiwayatBayar` → "Catat Pembayaran" | role `admin` |
| Admin — void pembayaran | `RiwayatBayar` → aksi "Void" | role `admin` |

Kasir **tidak** memiliki aksi void atau hapus. Pembatalan order yang sudah
memiliki pembayaran ditolak untuk kasir agar uang tidak hilang tanpa jejak;
admin melakukan void lebih dulu.

## Catatan migrasi data lama

Baris `order_payments` lama tetap valid: `cashier_id`, `note`, dan `voided_at`
nullable. Pembayaran lama otomatis dihitung selama `voided_at` masih null.
