# Arsitektur backend

Dokumen ini menjelaskan layering backend, kepemilikan Action/Service, dan gap
yang masih terbuka. Keputusan profil ada di
[ADR-0001](../adr/0001-one-codebase-three-profiles.md); database di
[ADR-0002](../adr/0002-sqlite-turso-family.md).

## 1. Alur kanonis

```text
HTTP request
  → Controller
  → FormRequest (validasi + otorisasi input)
  → Action (satu use case, batas transaksi)
  → Service (kemampuan domain reusable)
  → Model / value object / DB / queue
```

Controller juga boleh memanggil Service langsung untuk operasi baca atau
use case yang belum diekstrak ke Action. Yang dilarang adalah controller
menulis order/stok/pembayaran langsung atau menyembunyikan aturan domain di
closure Filament.

## 2. Kepemilikan per lapisan

| Lapisan | Pemilik | Boleh | Tidak boleh |
|---|---|---|---|
| Controller | HTTP | Validasi input, panggil Action/Service, petakan response/Inertia | Menulis model bisnis langsung, transaksi domain, SQL mentah |
| FormRequest | HTTP | Aturan validasi, `authorize()` bila ada | Logika bisnis, query tulis |
| Action | Use case | Satu method publik, transaksi, idempotensi, panggil Service | Memanggil Action lain, mengembalikan response HTTP, menyimpan state request |
| Service | Domain | Beberapa method terkait, query/command reusable, transaksi terdokumentasi | Membaca `Request`/`Session`, menangani response, otorisasi UI |
| Model | Entity | Cast, relasi, scope, invariant dekat data | Presentasi HTTP, orkestrasi lintas aggregate |
| Policy | Authorization | Aturan akses per entity/aksi | Query data atau efek samping |
| Job | Async | Pekerjaan idempotent, timeout/queue eksplisit | Logika HTTP, transaksi panjang |
| Filament Resource/Page | Admin UI | Form/table, panggil Action/Service | Ledger write di closure tanpa transaksi |

Aturan transaksi:

- Action pemilik transaksi untuk satu use case tulis.
- Service yang menulis beberapa tabel harus mendokumentasikan batas
  transaksinya; service read-only tidak membuka transaksi.
- Action tidak memanggil Action lain. Langkah bersama diekstrak ke Service.
- SQLite tidak punya row lock. Gunakan transaksi pendek, conditional update,
  unique index, dan `App\Support\Database\SqliteRetry` untuk `SQLITE_BUSY`.
- Authorization tidak boleh disembunyikan di Action/Service; gunakan policy,
  middleware, atau gate panel.

Pengecualian yang masih ada:

- `ReceivableService` adalah facade entry point yang mendelegasikan write ke
  Action piutang. Arah ini adalah pola transisi agar Filament dan kasir
  memakai bentuk data yang sama; arah default tetap Controller → Action →
  Service.
- `OrderProcessingService` masih menjadi batas use case untuk transisi order
  dan mendelegasikan domain ke `OrderStateMachine`. Target jangka panjang
  adalah Action untuk use case tulis baru, bukan memindahkan seluruh service
  yang sudah stabil.

## 3. Struktur kode saat ini

| Area | Lokasi | Isi |
|---|---|---|
| HTTP | `app/Http/Controllers` | 17 controller; mayoritas tipis, beberapa masih memanggil Service langsung |
| Validasi | `app/Http/Requests` | 1 FormRequest (`StoreOrderRequest`); sisanya validasi inline |
| Use case | `app/Actions` | 8 handler Action + helper ledger piutang |
| Domain | `app/Services` | 20 service: order, stok, piutang, auth, export, mining |
| Entity | `app/Models` | 20 model; `Order` menyimpan invariant pembayaran |
| Admin | `app/Filament` | 116 file resource/page/widget |
| Async | `app/Jobs` | job export dan mining |
| CLI | `app/Console/Commands` | 15 command operasional dan data fix |

Refactor A2 yang sudah mendarat:

- Public ID dipakai konsisten pada route dan tautan backend/frontend.
- `OrderStateMachine` menjadi pemilik transisi status order; controller tidak
  lagi menduplikasi peta transisi.
- `BatchLifecycleService` menjadi satu pintu tulis lifecycle batch dari
  Filament.
- Ledger piutang dikonsolidasikan ke `CreateReceivableAction`,
  `RecordReceivablePaymentAction`, `VoidReceivablePaymentAction`, dan helper
  ledger.
- Payload mining dipecah ke parser/validator/cache/chart accessor dan service
  dataset/client/recorder.

## 4. Contoh use case

`PlaceCashierOrderAction`:

- Menerima `StoreOrderRequest`.
- Membuka satu transaksi.
- Membuat order, membangun baris, memvalidasi stok agregat, menyimpan item,
  memperbarui total, lalu memanggil `InventoryService`.
- Mengembalikan array data untuk response; tidak mengembalikan
  `JsonResponse`.

`RecordReceivablePaymentAction`:

- Membungkus satu `DB::transaction(..., 1)` dengan `SqliteRetry`.
- Memakai conditional update ledger untuk guard saldo.
- Tidak memanggil observer secara manual; `OrderPaymentObserver` menghitung
  ulang status pembayaran sekali.

## 5. Gap yang diketahui

Gap berikut adalah kondisi per 2026-12-08, bukan janji bahwa semuanya sudah
diperbaiki:

- **FormRequest belum menyeluruh.** Hanya satu FormRequest; 15 controller
  masih memakai `$request->validate()` inline. Validasi tetap berjalan, tetapi
  aturan tidak terpusat dan sulit dipakai ulang.
- **Sebagian Action masih HTTP-coupled.** Beberapa Action menerima `Request`
  atau mengembalikan `JsonResponse`, sehingga belum ideal untuk CLI/queue.
- **Service locator.** Beberapa controller customer memakai `app(Action::class)`
  alih-alih dependency injection.
- **Belum ada policy layer.** Direktori app/Policies belum ada; authorization
  mengandalkan gate panel, middleware role, dan pengecekan ad-hoc. Ini gap
  struktural yang perlu ditutup sebelum permukaan admin meluas.
- **`Order` masih besar** (sekitar 311 baris) dan memuat pembuatan kode,
  retry unique constraint, scope, serta rekalkulasi status pembayaran.
  Invariant dekat data dipertahankan, tetapi presentasi/URL harus tetap keluar
  dari model.
- **Filament bukan domain layer.** Beberapa resource/page masih memuat query
  atau aturan yang seharusnya ada di Service/Action. `ManageBatches` sudah
  dipindah ke `BatchLifecycleService`, tetapi resource lain belum diaudit
  ulang.
- **`ProfileCheck` besar** (sekitar 956 baris) dan melakukan banyak probe
  proses; ini command operasional, bukan contoh layering aplikasi.
- **Architecture test belum menjadi gate CI.** Tidak ada job/test yang menolak
  controller menulis model atau Action memanggil Action; review manual masih
  diperlukan.
- **Backend coverage belum terukur.** Tidak ada PCOV/Xdebug di lingkungan
  audit, sehingga target coverage backend tidak dapat diklaim.

## 6. Verifikasi

```bash
php artisan test --filter=Order
php artisan test --filter=Receivable
php artisan test --filter=Stock
vendor/bin/pint --test
vendor/bin/phpstan analyse app/Support app/Services app/Profiles app/Console --level=0
```

PHPStan saat ini baru level 0 pada subset modernisasi; level target penuh
belum diklaim. Detail test ada di [`docs/testing.md`](../testing.md).

## 7. Referensi

- [ADR-0003: B-clean 23 create-only](../adr/0003-b-clean-23-create-only.md)
- [ADR-0004: payload mining v2](../adr/0004-datamining-payload-v2.md)
- [ADR-0010: VPS single-writer](../adr/0010-vps-single-writer.md)
- [`docs/architecture/database.md`](database.md)
- [`docs/architecture/testing.md`](testing.md)
