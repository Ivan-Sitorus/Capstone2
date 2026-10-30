# Arsitektur Laravel (targeted extraction)

Dokumen ini mencatat aturan singkat untuk lapisan backend. Proyek ini memakai
struktur Laravel biasa: **tidak** ada `app/Domain`, repository layer, atau DDD
penuh. Tujuannya menjaga controller/Filament tetap tipis tanpa memindahkan
semua kode.

## Alur lapisan

```text
Controller / Filament / Livewire
        ↓
Action (satu use case + batas transaksi)
        ↓
Service (kemampuan domain yang dapat dipakai ulang)
        ↓
Model / DB / queue
```

## Action vs Service

| Kebutuhan | Pakai | Aturan |
|---|---|---|
| Satu use case/command | **Action** | Satu method publik (`handle()`/`execute()`), stateless, memiliki batas transaksi, boleh memanggil Service, tidak boleh memanggil Action lain. |
| Kemampuan domain yang dipakai ulang | **Service** | Beberapa method terkait, stateless, **tidak** membuka transaksi secara default, tidak boleh memanggil Action. |
| Invariant entity | **Model / value object** | Dekat dengan data; contoh `Order::recalculatePaymentStatus()`. |
| Authorization | **Policy** | Tidak disembunyikan di Action/Service. |
| Pekerjaan async | **Job** | Idempotent, timeout dan queue eksplisit. |
| CRUD admin sederhana | **Filament Resource** | Tidak perlu dibungkus ceremony Action/Service. |

Aturan tambahan:

- Controller/Filament hanya memvalidasi input, memanggil Action/Service, lalu
  memetakan hasil ke response/props. Tidak ada penulisan order/stok langsung.
- Hindari `OrderService` yang mengerjakan place/cancel/pay/stock/struk sekaligus.
- Jika dua use case berbagi langkah, ekstrak langkah itu menjadi Service, bukan
  Action yang memanggil Action.

## Batas transaksi

| Kelas | Transaksi | Catatan |
|---|---|---|
| `PlaceCashierOrderAction`, `PlaceCustomerOrderAction` | Ya | Order, item, validasi/reservasi stok, dan pemotongan batch dalam satu transaksi. |
| `ReceivableService::recordPayment()` | Ya | `lockForUpdate()` baris order + validasi sisa + ledger. |
| `ReceivableService::voidPayment()` | Ya | Lock payment dan order, lalu rekalkulasi status. |
| `ReceivableService::createReceivable()` | Ya | Order + item + stok + pembayaran awal. |
| `OrderProcessingService::startProcessing()` | Ya | Conditional update status + potong stok + konsumsi reservation. |
| `OrderProcessingService::completeProcessing()` | Ya | Conditional update status. |
| `OrderProcessingService::cancel()` | Ya | Conditional update status + lepas reservation. |
| `InventoryService::processSaleForOrder()` | Ya | Deteksi idempotensi lalu `decreaseStockForOrder()`. |
| `StockReservationService` | Pemanggil (kecuali `releaseExpired`) | `releaseExpired()` satu UPDATE atomik dari scheduler. |
| `MenuStockService` | Tidak | Read-only; pemanggil yang bertindak harus mengunci baris di transaksinya. |
| `OrderLineBuilder` | Tidak | Read-only; menu dikunci `lockForUpdate()` di transaksi pemanggil. |
| `ActiveOrderQuery` | Tidak | Read-only. |
| `ReportExportService` | Tidak | Membuat record + dispatch job; penulisan file dilakukan Job. |
| `GenerateReportExportJob` | Tidak | Menulis file dan memperbarui status record; bukan transaksi multi-tabel. |

## Titik ekstraksi utama

- **Stok katalog:** `MenuStockService::decorateCategoriesWithAvailability()`
  dipakai grid kasir dan katalog pelanggan; model cache di-clone agar angka stok
  tidak ikut tersimpan.
- **Baris pesanan:** `Orders\OrderLineBuilder` menyatukan lock menu, validasi
  status aktif, cost snapshot, kuantitas gabungan, dan total untuk pesanan
  kasir, QR, dan piutang.
- **Pesanan aktif:** `Orders\ActiveOrderQuery` menjadi satu definisi pesanan
  aktif dan hitungan tab; `Order::scopeCashierVisible()` dipakai juga oleh badge
  pending.
- **Piutang:** `ReceivableService::paidAmountSql()` dan `applyStatusFilter()`
  menjaga definisi lunas sama antara daftar piutang dan hitungan pesanan aktif.
- **Ekspor:** `ReportExportService::temporaryDownloadUrl()` memusatkan aturan
  kapan tautan unduh boleh muncul; status record tetap di model.

## Referensi

- `docs/receivables.md` untuk ledger piutang.
- `docs/export.md` untuk format, batas, queue, dan retensi ekspor.
- `docs/testing.md` untuk perintah verifikasi.
