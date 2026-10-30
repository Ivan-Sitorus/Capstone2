# Arsitektur MinePOS (targeted extraction)

Dokumen ini mencatat aturan final per stack setelah T20, T21, dan T22. Backend
memakai struktur Laravel biasa: **tidak** ada `app/Domain`, repository layer,
atau DDD penuh. Tujuannya menjaga controller/Filament tetap tipis tanpa
memindahkan semua kode. React memakai feature folder terbatas, dan Python
memakai paket `src`.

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

Transaksi dimiliki oleh Action untuk satu use case, atau oleh method Service
yang memang menulis beberapa tabel. Service read-only tidak membuka transaksi
sendiri; pemanggil yang mengunci baris dan menentukan batasnya.

| Kelas | Transaksi | Catatan |
|---|---|---|
| `PlaceCashierOrderAction`, `PlaceCustomerOrderAction` | Ya | Order, item, validasi/reservasi stok, dan pemotongan batch dalam satu transaksi. |
| `ChooseCashAction` | Ya | Update order dan kode di dalam `retryOnCodeCollision()`; retry hanya untuk tabrakan kode. |
| `ChooseQrisAction` | Tidak | Satu update order; gambar QR dibaca dari cache setting. |
| `UploadQrisProofAction` | Ya | Update order di transaksi; penulisan dan penghapusan file disk dilakukan di luar transaksi. |
| `ReceivableService::recordPayment()` | Ya | `lockForUpdate()` baris order + validasi sisa + ledger. |
| `ReceivableService::voidPayment()` | Ya | Lock payment dan order, lalu rekalkulasi status. |
| `ReceivableService::createReceivable()` | Ya | Order + item + stok + pembayaran awal. |
| `InventoryService::processSaleForOrder()` | Ya | Deteksi idempotensi lalu `decreaseStockForOrder()` yang membuka transaksi. |
| `InventoryService::decreaseStockForOrder()`, `decreaseStockForIngredient()` | Ya | Lock bahan dan batch, lalu tulis movement. |
| `OrderProcessingService::startProcessing()` | Ya | Conditional update status + potong stok + konsumsi reservation. |
| `OrderProcessingService::completeProcessing()` | Ya | Conditional update status. |
| `OrderProcessingService::cancel()` | Ya | Conditional update status + lepas reservation. |
| `OrderProcessingService::rejectQrisProof()`, `acceptQrisProof()`, `acceptQrisWithoutProof()` | Ya | Conditional update status/bukti + konsumsi reservation; file bukti dihapus setelah commit. |
| `StockReconciliationService::createManualAdjustment()` | Ya | Adjustment + batch + movement dalam satu transaksi. |
| `Auth\RecoveryCodeService::generate()` | Ya | Hapus kode lama dan insert kode baru; `redeem()` memakai conditional update. |
| `StockReservationService` | Pemanggil (kecuali `releaseExpired`) | `releaseExpired()` satu UPDATE atomik dari scheduler. |
| `MenuStockService` | Tidak | Read-only; pemanggil yang bertindak harus mengunci baris di transaksinya. |
| `OrderLineBuilder` | Tidak | Read-only; menu dikunci `lockForUpdate()` di transaksi pemanggil. |
| `ActiveOrderQuery` | Tidak | Read-only. |
| `DashboardService`, `DataMiningFingerprint`, `ReportExportHistory` | Tidak | Read-only. |
| `AboutService`, `CafeProfileService` | Tidak | Setting, cache, dan file disk; bukan transaksi multi-tabel. |
| `CashierHistoryService`, `Auth\AuthSessionInvalidator` | Tidak | Penulisan satu tabel per operasi. |
| `Auth\PasswordResetService` | Tidak | Setiap langkah menulis tabelnya sendiri; tidak ada transaksi lintas tabel. |
| `MenuImageService` | Tidak | Hanya disk publik; tidak menyentuh database. |
| `ReportExportService` | Tidak | Membuat record + dispatch job; penulisan file dilakukan Job. |
| `GenerateReportExportJob` | Tidak | Menulis file dan memperbarui status record; bukan transaksi multi-tabel. |
| `DataMiningRunner`, `RunDataMiningJob` | Tidak | Record run, cache, HTTP ke service Python, dan status job ditangani terpisah. |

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

## Pohon target final

Pohon di bawah adalah hasil akhir setelah T20 (Python `src`), T21 (React
feature folder), dan T22 (dokumen ini). T23 menangani Filament dan T24
menangani migrasi, jadi T26 tidak mengubah kedua area tersebut.

### Laravel

```text
app/
├── Actions/
│   ├── Orders/{PlaceCashierOrderAction.php, PlaceCustomerOrderAction.php}
│   └── Payments/{ChooseCashAction.php, ChooseQrisAction.php, UploadQrisProofAction.php}
├── Exports/{...}
├── Filament/{Pages,Resources,Widgets,Tables,Support}
├── Http/{Controllers/{Admin,Auth,Cashier,Customer},Middleware,Requests}
├── Jobs/{GenerateReportExportJob.php, RunDataMiningJob.php}
├── Models/
├── Services/
│   ├── Stock/{MenuStockService.php, StockReservationService.php}
│   ├── Orders/{OrderLineBuilder.php, ActiveOrderQuery.php}
│   ├── Reports/{...}
│   ├── Auth/{PasswordResetService.php, RecoveryCodeService.php, ...}
│   └── InventoryService.php, ReceivableService.php, OrderProcessingService.php, ...
├── Support/{DbDialect,LimitGuard,QueryGuard}
├── Enums, Observers, Policies, Providers
└── (tidak ada app/Domain atau repository layer)
```

Folder `Actions` saat ini masih datar. Subfolder di atas adalah target saat
action bertambah; pemindahan tidak wajib selama satu action tetap satu file
dengan satu method publik.

### React

```text
resources/js/
├── Pages/                         # shell Inertia tipis, re-export feature page
│   ├── Cashier/*.jsx
│   ├── Customer/...
│   └── Receipt/Show.jsx
├── features/
│   ├── cashier/{components,hooks,store,pages}
│   ├── customer/{components,hooks,store,pages}
│   └── receipt/{components,pages}
├── components/{ui,shared}
├── layouts/, hooks/, lib/, stores/
```

Tidak ada migrasi massal 21 layar dan tidak ada migrasi TypeScript pada tahap
ini.

### Python data mining

```text
datamining/
├── pyproject.toml
├── requirements.in
├── requirements.txt               # lock untuk image
├── src/minepos_mining/
│   ├── api/{main.py, dependencies.py, routers/*}
│   ├── pipelines/{prediction.py, ...}
│   ├── repositories/{orders.py, ingredients.py, runs.py}
│   ├── schemas/{requests.py, responses.py}
│   ├── services/{runner.py, selection.py, cache_key.py}
│   ├── db/{adapters.py, queries.py}
│   └── config.py
└── tests/ + parity fixtures
```

Entrypoint image tetap `uvicorn minepos_mining.api:app`; `requirements.txt`
tetap menjadi lock yang dipasang ke image.

## Konvensi header file

Aturan lengkap ada di `docs/comment-style.md`. Ringkasnya:

- Header wajib untuk `app/Actions`, `app/Services`, `app/Jobs`, modul Python
  di `datamining/src`, serta halaman/hook React yang mengambil data atau
  melakukan side effect.
- Header Filament dimiliki T23; header migrasi dimiliki T24.
- Header memuat tanggung jawab, batas transaksi, `Side effects`, dan pemanggil.
- Baris `Side effects` selalu ditulis dalam bahasa Inggris; penjelasan lain
  memakai bahasa Indonesia.
- Tidak ada `@author`, `@since`, atau changelog di header; riwayat ada di git.

## Referensi

- `docs/comment-style.md` untuk tier header dan contoh per stack.
- `docs/receivables.md` untuk ledger piutang.
- `docs/export.md` untuk format, batas, queue, dan retensi ekspor.
- `docs/testing.md` untuk perintah verifikasi.
