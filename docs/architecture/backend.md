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
- `OrderProcessingService` masih menjadi batas use case untuk transisi status
  order kasir dan mendelegasikan domain ke `OrderStateMachine`. Use case
  pembuatan dan konfirmasi order pelanggan/kasir ada di `app/Services/Orders`
  (lihat §4).

## 3. Struktur kode saat ini

| Area | Lokasi | Isi |
|---|---|---|
| HTTP | `app/Http/Controllers` | 17 controller; mayoritas tipis, beberapa masih memanggil Service langsung |
| Validasi | `app/Http/Requests` | 4 FormRequest (`StoreOrderRequest` + 3 request katalog pelanggan); sisanya validasi inline |
| Use case | `app/Actions` | 5 action HTTP order/QRIS + 3 action piutang dan helper ledger |
| Domain | `app/Services` | service order (termasuk `app/Services/Orders`), stok, piutang, auth, export, mining |
| Entity | `app/Models` | 20 model; `Order` menyimpan invariant pembayaran |
| Admin | `app/Filament` | 116 file resource/page/widget |
| Async | `app/Jobs` | job export dan mining |
| CLI | `app/Console/Commands` | 15 command operasional dan data fix |

Refactor A2 yang sudah mendarat:

- Public ID memakai satu kontrak UUID v4 36 karakter (`App\Support\PublicId`,
  `generate()` = `Str::uuid()`, `isValid()` = `Str::isUuid()`) untuk 14 tabel
  bisnis, menggantikan ULID. `HasPublicId` mengisi `public_id` saat `creating`
  dan memakainya sebagai route key. `receipt_token` sudah dihapus dari schema,
  model/fillable/retry, route, seed, factory, test, offline, dan operasi;
  `Order::receipt_url` = `/pesanan/{public_id}`. Seeder demo memakai UUID v4
  deterministik lewat `Str::createUuidsUsing(fn () => $this->nextUuid())`;
  `public_ids:backfill`/`public_ids:verify` serta Manifest/offline export/import
  memakai UUID. Create-only `create_orders_table` tidak lagi membuat
  `receipt_token` dan additive `2026_12_07_000002` memakai `public_id` length
  36; database existing perlu reset penuh `migrate:fresh --seed` (tanpa data
  migration/legacy).
- `OrderStateMachine` menjadi pemilik transisi status order; controller tidak
  lagi menduplikasi peta transisi.
- Use case order request-free diekstrak ke `app/Services/Orders`:
  `CustomerOrderPlacement`, `CashierOrderPlacement`, `OrderPaymentChoice`,
  `DraftOrderReaper`, dan `SubmittedOrderReaper`; `PlaceCustomerOrderAction`,
  `PlaceCashierOrderAction`, `ChooseCashAction`, dan `ChooseQrisAction` kini
  adapter JSON tipis (lihat §4).
- `BatchLifecycleService` menjadi satu pintu tulis lifecycle batch dari
  Filament.
- Ledger piutang dikonsolidasikan ke `CreateReceivableAction`,
  `RecordReceivablePaymentAction`, `VoidReceivablePaymentAction`, dan helper
  ledger.
- Payload mining dipecah ke parser/validator/cache/chart accessor dan service
  dataset/client/recorder.

### Katalog menu pelanggan

- `CustomerMenuController` (`index`, `data`, `snapshot`) mendelegasikan baca
  katalog ke read service `app/Services/Customer/CustomerMenuCatalog.php`;
  request divalidasi `CustomerMenuIndexRequest`, `CustomerMenuDataRequest`,
  dan `CustomerMenuSnapshotRequest`.
- `CustomerMenuController::resolveRequestTable()` dipakai `index` dan `data`:
  query `meja`/`table` valid me-resolve/mengikat meja (query tidak valid tetap
  404), sedangkan bila query tidak dikirim dipakai fallback meja yang sudah
  terikat di sesi (`CustomerSession::table()`); `snapshot` tidak menerima
  parameter meja (`fd2c4a67`).
- Cache `customer_menu_meta_v2` (300 detik) hanya menyimpan metadata kategori
  ringan `{id, name, menu_count}` lewat `withCount` menu aktif; kunci legacy
  `customer_menu` tetap dihapus saat invalidasi agar entri lama tidak dilayani.
  Katalog menu penuh tidak pernah di-cache atau dikirim ke Inertia; invalidasi
  lewat `CategoryObserver`, `MenuObserver`, dan `CreateMenu` untuk cache baru,
  legacy `customer_menu`, dan `menu_categories_cashier`.
- `GET /pelanggan/menu` dan `GET /pelanggan/menu/data` mengembalikan satu
  halaman menu aktif berukuran `limits.customer_menu_per_page` (default 50,
  env `LIMIT_CUSTOMER_MENU_PER_PAGE`; nilai eksplisit non-positif dijepit ke 1;
  env E2E meng-override ke 30 agar seed 44 menu menguji load-more) dengan query
  hitung + query halaman LIMIT/OFFSET, filter `category`/`search` server-side
  (wildcard LIKE `%`, `_`, `\` di-escape), urutan deterministik `name, id`.
  Hanya menu halaman itu yang didekorasi ketersediaannya (satu query agregat +
  reaper oportunistik) dan hanya kolom aman yang keluar. Field `image` untuk
  path storage relatif di-resolve ke URL publik disk logis `media` lewat
  `StorageUrl::public()`; path/URL absolut dipertahankan apa adanya
  (`7e7420b0`).
- `GET /pelanggan/menu/snapshot` menerima `ids` array/daftar koma maksimal 200
  ID unik per request, hanya mengembalikan menu aktif yang diminta beserta
  ketersediaan segar, tanpa query kategori. Klien memecah daftar lebih panjang
  menjadi beberapa request dan memvalidasi field payload secara ketat (melempar
  error pada entri rusak).
- Query Inertia yang rusak disanitasi ke fallback aman (bukan redirect
  validasi); endpoint JSON mengembalikan 422 untuk filter/snapshot tidak valid.
  `MenuStockService::decorateMenusWithAvailability()` berbagi jalur reaper dan
  query agregat yang sama dengan `decorateCategoriesWithAvailability()`.

### Identitas sesi pelanggan (server canonical)

- `CustomerSession` menyimpan identitas di Laravel session: nama/phone,
  `isValidPhone(?string): bool` (trim lalu `^[0-9]{10,15}$`), `hasIdentity()`
  mensyaratkan nama + phone valid, `DISCOUNT_KEY = 'customer_discount_access'`,
  `bindDiscountAccess(bool)`, dan `discountAccess(): ?bool` yang membedakan
  unset (`null`) dari eksplisit `false`; nilai non-bool tidak dianggap false.
  Sesi legacy nama + phone invalid tidak dianggap beridentitas: `showIdentity`
  merender Identity (tanpa redirect loop) dan POST valid dapat memperbaikinya;
  shared prop `customer.has_identity` false.
- `GET /pelanggan?meja=...` (`showIdentity`, route `customer.identity`)
  me-resolve/mengikat meja seperti sebelumnya; bila tabel ter-resolve dan
  `CustomerSession::hasIdentity()` true, server redirect ke `customer.menu`
  dengan `meja`, selain itu merender Inertia `Customer/Identity`.
- `POST /pelanggan/identitas` (`customer.identity.submit`) memvalidasi
  `customer_name` required string maks 255, `phone` required string regex
  `^[0-9]{10,15}$` via `CustomerSession::isValidPhone()` (trim),
  `has_discount_access` boolean opsional, serta `meja`/`table_code`; mengikat
  nama/phone, discount (`$request->boolean(...)`), dan meja ke session. Klien
  JSON (`expectsJson()`, axios) menerima 200
  `{"message":"Identitas tersimpan."}`; form browser tetap redirect ke
  `customer.menu` (dengan `meja` bila ada).
- `HandleInertiaRequests` membagikan prop lazy `customer` hanya pada route
  `customer.*`: `{name, phone, has_discount_access, has_identity, table_code,
  table_number}`; phone sesi invalid membuat `has_identity=false`. Prop tidak
  pernah dikirim ke `/pesanan/{order}` (publik) maupun route non-customer;
  payload publik tetap tanpa `customer` dan `order.phone`.
- `PlaceCustomerOrderAction` aturan fallback persis: bila
  `CustomerSession::hasIdentity()` true, `customer_name`/`phone` **selalu**
  diambil dari server (payload diabaikan) dan `has_discount_access` payload
  ditimpa hanya bila `discountAccess() !== null` (eksplisit `false`
  dipertahankan); bila identity server ada tetapi `discountAccess()` null,
  `has_discount_access` payload menjadi fallback dan di-bind; bila identity
  server tidak ada, payload `customer_name`/`phone` dan `has_discount_access`
  dipakai dan di-bind (API/test/backward compatibility).
  `CustomerOrderPlacement` membungkus effective discount serta mengikat
  nama/phone/discount/order setelah placement.
- `CustomerOrderController::history()` memakai phone server yang valid (phone
  sesi invalid diperlakukan `null`) **plus** `rememberedOrderIds()` fallback
  dalam grouped `where` (`where phone` + `orWhereIn id`; bila phone
  null/invalid hanya remembered IDs); draft exclusion, filter status/tanggal,
  pagination, dan payload tetap; query `?phone=` tetap diabaikan.

## 4. Contoh use case

`PlaceCashierOrderAction`:

- Adapter HTTP tipis: membaca `StoreOrderRequest` dan `Auth::id()`, lalu
  mendelegasikan ke `CashierOrderPlacement::place()`.
- Service membuka satu transaksi dan membuat order kasir `pending` (atau
  `unpaid` untuk `pay_later`), membangun baris, memvalidasi stok agregat,
  menyimpan item, memperbarui total, lalu memanggil `InventoryService`.
- Action hanya mengembalikan array data untuk response; tidak ada logika
  domain di action.

Alur order pelanggan, draft, dan submitted:

- `PlaceCustomerOrderAction` (adapter JSON tipis) memanggil
  `CustomerOrderPlacement::place()`. Service membuat order QR berstatus `draft`
  beserta item dan reservasi stok dalam satu transaksi; checkout ulang oleh
  sesi yang sama melepas reservasi dan menghapus draft sebelumnya, sedangkan
  order non-draft tidak disentuh.
- `ChooseCashAction`/`ChooseQrisAction` (adapter JSON tipis) memanggil
  `OrderPaymentChoice::chooseCash()`/`chooseQris()`. Transisi `draft → submitted`
  dan `payment_method` ditulis lewat conditional update `WHERE status = draft`,
  sehingga konfirmasi bersamaan hanya menghasilkan satu pemenang; memilih tunai
  menetapkan kode order unik. Untuk QRIS dengan `qrisProofEnabled=true`,
  `Payment/Choose` tidak memanggil `qris-init`; klien langsung menuju halaman
  unggah dan order tetap `Draft` (`payment_method = null`). `qris-init` tetap
  dipakai untuk QRIS saat flag false dan untuk **Lewati unggah bukti** Draft.
- `UploadQrisProofAction` untuk Draft melakukan upload-and-submit QRIS atomik
  dalam transaksi terproteksi (`WHERE id AND status = draft AND payment_method
  IS NULL`): `Draft → Submitted`, `payment_method = qris`, `qris_status =
  proof_submitted`, `payment_proof = path`, `rejection_note = null`, `qris_note
  = null`, `qris_resubmit_attempts = 0`, `updated_at = now()` (mereset TTL
  penerimaan). Respons `{message, order_code, proof_url}`; file di disk privat
  dihapus saat konflik/error. Submitted/Pending upload/resubmit lama tetap:
  TTL tidak diperpanjang, attempts naik dibatasi 3, accepted/terminal/non-QRIS
  409; konflik Draft bersamaan 409 dan order tidak berubah.
- Penerimaan kasir: `acceptSubmitted` memindahkan `submitted → pending` hanya
  untuk tunai (QRIS ditolak); endpoint terima QRIS (`POST
  /kasir/pesanan/{order}/qris/terima`) memanggil `OrderStateMachine::acceptQris`
  dan memindahkan `submitted`/`pending` → `pending` dengan
  `qris_status = accepted`. `startProcessing` memindahkan `pending → processing`
  dan untuk QRIS mensyaratkan `qris_status = accepted`.
- Submitted yang melewati TTL `limits.customer_acceptance_ttl_minutes`
  (default 15 menit) tidak dapat diterima meski reaper belum berjalan.
  `SubmittedOrderReaper` membatalkannya dengan catatan
  `Tidak diterima kasir (kedaluwarsa)` dan melepas reservasi aktifnya. Reaper
  berjalan oportunistik dari pembuatan order, pembacaan ketersediaan menu,
  serta sekali per GET terautentikasi kasir lewat middleware
  `TrackCashierHistory` (`1af814f9`; `kasir.order.create` dikecualikan karena
  sudah lewat jalur menu), dan command terjadwal
  `stock:release-expired-reservations`.
- `DraftOrderReaper` menghapus draft yang melewati TTL reservasi + 5 menit dan
  melepas reservasi aktifnya lebih dulu. Reaper berjalan oportunistik dari
  pembuatan order dan pembacaan ketersediaan menu, serta dari command
  terjadwal `stock:release-expired-reservations`.
- Transisi sah dari draft hanya `submitted` atau `cancelled`
  (`OrderStateMachine`). Draft tidak terlihat di riwayat pelanggan, daftar
  kasir/aktif, dashboard, export, resource Filament, maupun piutang.

Halaman pesanan/struk terpadu, riwayat, dan route Indonesia (`4f782c77`,
`07b120c3`, `a71cceb6`, `c92ff373`):

- `GET /pesanan/{order}` (`order.show`, middleware `profile.capability:receipt`,
  tanpa `feature:receipt_whatsapp`) memanggil `ReceiptController::show(Order
  $order)` dan merender Inertia `Receipt/Show` untuk publik maupun pemilik.
  Payload: `order` (field struk/status termasuk `qris_status`, `rejection_note`,
  `items`, `table_number` integer|null, `payments` termasuk `payment_method`;
  **tanpa** `receipt_token` dan **tanpa** `phone` pelanggan), `cafe`
  (`receipt_title`, `receipt_header`; tanpa `receipt_footer`), `receiptUrl`
  (`/pesanan/{public_id}`), `isOwner` dari `CustomerSession::owns($order)`, dan
  dua prop top-level `qrisProofEnabled` = `Feature::enabled('qris_proof')` serta
  `whatsappShareEnabled` = `Feature::enabled('receipt_whatsapp')`; **tanpa**
  shared prop `customer` maupun `phone` pelanggan (shared prop `customer`
  hanya ada di route `customer.*`). Draft pemilik
  diarahkan ke `customer.payment.choose`; publik mendapat 404. Tampilan publik
  read-only: tanpa tautan kembali, aksi pemilik, polling, atau navigasi
  pelanggan; satu-satunya aksi opsional di publik adalah tombol share WhatsApp
  bila `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur. Navigasi
  pemilik bottom-only di `.receipt-page__actions` (top back dihapus): awaiting
  primary **Kembali ke Riwayat**, rejected proof-enabled primary **Upload Ulang
  Bukti** + secondary **Kembali ke Riwayat**, `completed` primary **Pesan
  Lagi** + secondary **Kembali ke Riwayat**, `cancelled` **Kembali ke
  Riwayat**, accepted `pending`/`processing`/`unpaid`/default **Lihat
  Riwayat**. Aksi pemilik/polling hanya untuk pemilik di frontend; tombol
  upload bukti opsional/unggah ulang mengikuti `qrisProofEnabled`, dan rejected
  owner mendapat fallback **Kembali ke Riwayat** dengan copy `Hubungi kasir
  untuk bantuan lebih lanjut.` saat flag QRIS mati; heading/notice penolakan
  tetap tampil untuk semua. `cancelled` tidak menampilkan banner "Pesanan
  Dibatalkan" (hanya baris Status + notice `Alasan` opsional).
- Backend tests (`PublicReceiptTest`, `ReceiptWhatsAppGateTest`,
  `CustomerQrisPaymentPageTest`, `QrisProofUploadTest`, `OrderPublicIdContractTest`,
  `DraftOrderFlowTest`, `SubmittedOrderLifecycleTest`, `CustomerIdentitySessionTest`,
  `CustomerEntryTest`, `CustomerTableBindingTest`, `CustomerOrderAuthorizationTest`)
  mencakup default props flag `true`, missing `order.phone` dan
  `missing('customer')`, perilaku flag low `receipt_whatsapp=false`/
  `qris_proof=false`, Draft QRIS upload-and-submit vs skip, konflik Draft
  bersamaan 409, `showChoose` non-draft redirect, `showQrisUpload`
  Draft/non-draft dan `order.status`, identity JSON/redirect, validasi phone
  kanonik + sesi legacy invalid (13 test baru), aturan fallback discount/identity
  checkout, history phone valid + remembered IDs, serta regresi order lama
  muncul setelah sync identity tanpa membuat order baru.
- Route lama `/struk-pesanan/{order:receipt_token}` (`receipt.show-by-token`),
  `/pelanggan/pesanan/{order}/status` (`customer.order.status`),
  `CustomerOrderController::showStatus()`, dan `Customer/Order/Status` sudah
  dihapus tanpa alias. `ReceiptSettingsPage`, `SettingSeeder`,
  `RebrandPersistedData`, dan partial Blade tidak lagi memuat `receipt_footer`.
- `CustomerOrderController::history()` memvalidasi `status`
  (`all|pending|processing|completed`; default `all`), selalu mengecualikan
  draft, memetakan `pending` ke `submitted` + `pending`, memfilter
  `processing`/`completed`, memakai `paginate()` 10 baris/halaman
  (`limits.customer_history_per_page`) dengan `withQueryString()`, dan
  mengirim props `orders` + `filters.status`. Total/pagination mengikuti hasil
  filter. Setiap baris membawa `receipt_url` dari `Order::receipt_url`
  (`/pesanan/{public_id}`).
- `CustomerPaymentController::showChoose()` hanya merender Draft; semua status
  non-draft (`Submitted`, `Pending`, `Processing`, `Completed`, `Cancelled`,
  `Unpaid`) dialihkan ke `order.show`. Payload `order`/`items` dari cache
  ditambah top-level `qrisProofEnabled` = `Feature::enabled('qris_proof')` di
  luar cache (tidak stale) dan `table_number` integer|null (dipertahankan untuk
  Draft). `showQrisUpload()` (route digate `feature:qris_proof`, 404 saat flag
  mati) merender `QrisUpload` untuk Draft milik pemilik (tanpa redirect
  Draft→choose) serta `submitted`/`pending` belum diterima atau `rejected`;
  `pending` accepted/`processing`/`completed`/`cancelled` dialihkan ke
  `order.show`. Payload `order` menyertakan `status` string
  (`draft|submitted|pending|...`). Saat `FEATURE_QRIS_PROOF=false`, Choose QRIS
  tetap memanggil `POST /api/pesanan/{order}/bayar/qris` (`qris-init`) lalu
  menavigasi langsung ke `/pesanan/{order}` tanpa memanggil/menavigasi ke route
  unggah; alur tunai tidak berubah.
- Path Indonesia tanpa alias: `GET /pelanggan/pesanan/{order}/pembayaran`,
  `GET /pelanggan/pesanan/{order}/pembayaran/qris`,
  `POST /api/pesanan/{order}/bayar/tunai`, `POST /api/pesanan/{order}/bayar/qris`,
  `POST /api/pesanan/{order}/bukti-qris`, `GET /kasir/dasbor`,
  `GET /kasir/pesanan/{order}/qris/bukti`,
  `POST /kasir/pesanan/{order}/qris/terima`,
  `POST /kasir/pesanan/{order}/qris/tolak`,
  `PATCH /kasir/pesanan/{order}/batal`, dan
  `GET /kasir/autentikasi-tidak-tersedia`. Nama route internal sebagian besar
  dipertahankan (`customer.payment.*`, `customer.order.store`, `kasir.*`);
  `order.show` baru menggantikan `receipt.show-by-token`.

`RecordReceivablePaymentAction`:

- Membungkus satu `DB::transaction(..., 1)` dengan `SqliteRetry`.
- Memakai conditional update ledger untuk guard saldo.
- Tidak memanggil observer secara manual; `OrderPaymentObserver` menghitung
  ulang status pembayaran sekali.

## 5. Gap yang diketahui

Gap berikut adalah kondisi per 2026-12-15, bukan janji bahwa semuanya sudah
diperbaiki:

- **FormRequest belum menyeluruh.** FormRequest baru empat (`StoreOrderRequest`
  dan tiga request katalog pelanggan); sebagian besar controller lain masih
  memakai `$request->validate()` inline. Validasi tetap berjalan, tetapi aturan
  tidak terpusat dan sulit dipakai ulang.
- **Action order sudah tipis, sisanya belum seragam.** Action order/QRIS hanya
  adapter HTTP tipis di atas `app/Services/Orders`; `UploadQrisProofAction`
  masih menerima `Request`/`UploadedFile` dan menulis storage, sehingga belum
  bebas request.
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
