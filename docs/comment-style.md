# Comment and file header conventions

Dokumen ini menetapkan kapan file butuh header, apa isinya, dan bahasa yang
dipakai. Aturannya sengaja bertingkat: file yang memegang use case, transaksi,
atau side effect mendapat header singkat; file presentasional dan konfigurasi
tidak dibebani boilerplate.

## Tier header

### Wajib

- `app/Actions/**/*.php` (satu use case per file).
- `app/Services/**/*.php` (kemampuan domain yang dipakai ulang).
- `app/Jobs/**/*.php` (pekerjaan async).
- Modul Python di `datamining/src/**/*.py`, termasuk `__init__.py`.
- Halaman, hook, dan file feature React yang mengambil data atau melakukan
  side effect (`resources/js/features/**`, `resources/js/Hooks/**`).
- Halaman Filament: dimiliki T23, bukan T26.
- Migrasi: satu baris deskripsi perubahan, dimiliki T24, bukan T26.

### Tidak wajib

- `config/**`, `routes/**`, dan file environment.
- Token CSS, theme, dan file style.
- Barrel atau file `index` yang hanya me-re-export.
- Komponen presentasional murni tanpa data fetching, listener, timer, atau
  request.
- File generated dan vendor.
- Shell Inertia di `resources/js/Pages/**` yang hanya re-export feature page.
  Shell tersebut cukup satu komentar tujuan, seperti yang sudah dipakai T21.

## Isi header

Header harus menjawab empat hal tanpa mengulang isi method:

1. Tanggung jawab: satu kalimat tentang apa yang dimiliki file.
2. Batas transaksi: `yes`, `no`, `caller`, atau `none` untuk komponen klien.
3. `Side effects`: tabel, disk, cache, queue, HTTP, log, atau `none`.
4. Pemanggil utama: controller, halaman, job, scheduler, atau command.

Aturan bahasa:

- `Side effects` selalu ditulis dalam bahasa Inggris, termasuk daftar nilainya.
- Penjelasan lain memakai bahasa Indonesia yang singkat.
- Identifier kode tetap bahasa Inggris.
- Jangan menambahkan `@author`, `@since`, `@created`, atau changelog di header.
  Git sudah menyimpan riwayat; header yang menua lebih berbahaya daripada
  tidak ada header.
- Header yang sudah ada dalam bahasa Inggris tidak perlu diterjemahkan hanya
  demi keseragaman. Saat file diubah dan header disentuh, tulis ulang bagian
  prosa ke bahasa Indonesia dan pertahankan baris `Side effects` dalam bahasa
  Inggris.

## Template

### PHP Action

```php
/**
 * Use case: membuat pesanan kasir dan langsung memotong stok.
 *
 * Transaction: yes (order, item, validasi stok, dan pemotongan batch).
 * Side effects: orders, order_items, stock_movements, ingredient_batches.
 * Caller: CashierOrderCreateController.
 */
final class PlaceCashierOrderAction
{
    public function handle(StoreOrderRequest $request): array { /* ... */ }
}
```

### PHP Service

```php
/**
 * Satu-satunya jalur pencatatan piutang dan pembayaran order.
 *
 * Transaction: yes (recordPayment, voidPayment, createReceivable).
 * Side effects: orders, order_items, order_payments, stock_movements.
 * Caller: Filament receivable pages, CashierReceivableController.
 */
class ReceivableService
{
    // ...
}
```

### PHP Job

```php
/**
 * Menjalankan pipeline Python stateless untuk satu datamining run.
 *
 * Transaction: no.
 * Side effects: HTTP POST ke service Python, datamining_runs, cache payload.
 * Caller: legacy drain only; run baru dieksekusi sinkron oleh DataMiningRunner.
 */
class RunDataMiningJob implements ShouldBeUnique, ShouldQueue
{
    // ...
}
```

### Python module

```python
"""Pemilihan jumlah cluster K-Means untuk pipeline clustering.

Side effects: none (pure computation; scikit-learn imported on demand).
"""
```

### React feature page

```jsx
/**
 * Halaman pesanan aktif kasir dengan polling dan aksi status.
 *
 * Data: props Inertia + poll 30 detik (orders, counts).
 * Side effects: PATCH order status, POST cancel, POST QRIS decision.
 */
export default function ActiveOrders({ orders, counts }) {
    // ...
}
```

Untuk React, `Transaction` tidak berlaku karena state hidup di klien. Tulis
sumber data dan side effect jaringan atau browser secara eksplisit.

## File yang dikecualikan

- `app/Filament/**`: dimiliki T23. Jangan menambah header di sini selama T23
  berjalan.
- `database/migrations/**`: dimiliki T24. Jangan menyentuh file migrasi dari
  T26.
- File yang dihasilkan build, vendor, dan `node_modules`.
- `resources/js/Pages/**` yang sudah menjadi shell re-export.

## Penegakan

Header dinilai lewat review, bukan regex rapuh. Yang dijalankan di CI:

```bash
vendor/bin/pint --test
pydocstyle --select=D100 datamining/src
bash tools/check-legacy-names.sh
bash tools/check-tests.sh
npm run lint
```

`pydocstyle` D100 memastikan setiap modul Python punya docstring. Guard lama
tidak boleh dilemahkan atau dilewati untuk membuat perubahan ini lolos.

Checklist review:

- File wajib sudah punya header yang menyebut tanggung jawab, transaksi,
  `Side effects`, dan pemanggil.
- Baris `Side effects` berbahasa Inggris; prosa lain berbahasa Indonesia.
- Tidak ada `@author`, `@since`, atau changelog.
- Header cocok dengan perilaku kode saat ini, bukan perilaku lama.
