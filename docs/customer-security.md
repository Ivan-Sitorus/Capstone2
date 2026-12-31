# Keamanan Pelanggan & URL Meja

Dokumen ini menjelaskan kontrol keamanan Wave 2b untuk alur pelanggan: URL meja,
pembuatan pesanan, API pelanggan, cookie sesi, bukti QRIS, dan diskon.

## 1. URL meja: short code 8 karakter

- Kolom `cafe_tables.qr_token` (UUID) dihapus dan diganti `cafe_tables.short_code`
  (`string(8)`, unik, base62 `0-9A-Za-z`).
- Kode dibuat otomatis oleh `CafeTable::create()`; bila bentrok unik, pembuatan
  diulang maksimal 5 kali. Kolom dibuat langsung oleh baseline
  `2026_06_28_000004_create_cafe_tables_table` (lihat
  `docs/migrations-baseline.md`).
- Hanya short code yang valid. UUID, id numerik, dan URL `/order?table=...`
  sengaja tidak didukung lagi. QR yang sudah tercetak menjadi tidak valid dan
  harus dicetak ulang.
- `short_code` hanya dikirim ke props halaman yang membutuhkannya untuk
  navigasi (identitas, menu, keranjang). Halaman kasir tidak menerima short code.

## 2. Binding meja di server

- Saat halaman identitas/menu dibuka dengan short code valid, server menyimpan
  id meja di sesi (`CustomerSession::TABLE_KEY`).
- `POST /api/pesanan` mengambil meja dari sesi. `table_id` numerik dari klien
  ditolak (`prohibited`). `table_code` hanya dipakai sebagai fallback bila sesi
  belum punya meja, dan nilainya diverifikasi ke tabel `cafe_tables`.
- Jika sesi sudah terikat ke meja lain, `table_code` kiriman klien tidak
  mengganti meja tersebut.

## 3. Identitas sesi pelanggan dan API

- Identitas pelanggan kanonik disimpan di Laravel session (`CustomerSession`):
  nama/phone, `isValidPhone(?string): bool` (trim lalu `^[0-9]{10,15}$`),
  `hasIdentity()` mensyaratkan nama + phone valid, `DISCOUNT_KEY =
  'customer_discount_access'`, `bindDiscountAccess(bool)`, dan
  `discountAccess(): ?bool` yang membedakan unset (`null`) dari eksplisit
  `false`; non-bool tidak dianggap false. Sesi legacy berisi nama + phone
  invalid tidak dianggap beridentitas: halaman Identity dirender (tanpa redirect
  loop) dan dapat diperbaiki lewat POST identity valid; shared prop
  `customer.has_identity` juga `false`. `sessionStorage.minepos_customer` di
  browser hanya cache/prefill, bukan sumber kebenaran.
- `GET /pelanggan?meja=...` (`customer.identity`) me-resolve/mengikat meja;
  bila tabel ter-resolve dan `hasIdentity()` true, server redirect ke
  `customer.menu` dengan `meja`, selain itu merender `Customer/Identity`.
- `POST /pelanggan/identitas` (`customer.identity.submit`) memvalidasi
  `customer_name` required, `phone` required 10–15 digit
  (`CustomerSession::isValidPhone()`: trim lalu `^[0-9]{10,15}$`),
  `has_discount_access` boolean opsional, serta `meja`/`table_code`; mengikat
  nama/phone/discount/meja di session dan memperbaiki sesi legacy invalid.
  Request JSON (axios `expectsJson()`) menerima 200
  `{"message":"Identitas tersimpan."}`; form browser redirect ke
  `customer.menu` (dengan `meja` bila ada). Route `/pelanggan/*` tetap
  terpotong 404 di Android, termasuk `customer.identity.submit`.
- Shared Inertia prop `customer` (`name`, `phone`, `has_discount_access`,
  `has_identity`, `table_code`, `table_number`) hanya ada di route
  `customer.*`; tidak pernah dikirim ke `/pesanan/{order}` publik maupun route
  non-customer; phone sesi invalid membuat `has_identity=false`. Payload publik
  tetap `missing('customer')` dan `missing('order.phone')`.
- `PlaceCustomerOrderAction` aturan fallback persis: bila
  `CustomerSession::hasIdentity()` true (nama + phone valid), server
  `customer_name`/`phone` **selalu** menimpa payload (payload diabaikan) dan
  `has_discount_access` payload ditimpa hanya bila `discountAccess() !== null`
  (eksplisit `false` dipertahankan); bila identity server ada tetapi
  `discountAccess()` null, `has_discount_access` payload menjadi fallback dan
  di-bind ke session; bila identity server tidak ada, payload
  `customer_name`/`phone` dan `has_discount_access` dipakai dan di-bind.
  `CustomerOrderPlacement` membungkus effective discount/name/phone dan
  mengikatnya ke session setelah placement.
- `CustomerOrderController::history()` memakai phone server yang valid (phone
  sesi invalid diperlakukan `null`) **plus** `rememberedOrderIds()` fallback
  (grouped `where phone` + `orWhereIn id`; phone null hanya remembered IDs);
  draft exclusion, filter status/tanggal, pagination, dan payload tetap. Query
  `?phone=` tetap diabaikan.
- Klien: `hasCachedTableMismatch()` membandingkan `customer.table_code` server
  dan `tableCode` cache yang sama-sama non-empty setelah trim; mismatch tidak
  mem-POST/reload, tetapi clear cache+cart lalu redirect sekali ke
  `customer.entry` dengan meja server. Cache invalid/corrupt/empty-phone
  ditolak di Cart/Layout/History/Menu; Cart redirect entry dan tidak checkout,
  `CustomerCartPanel` mensyaratkan nama + phone valid sebelum checkout
  (redirect entry, tanpa POST order); `parseCustomerSession`,
  `hydrateFromServerCustomer`, dan `syncIdentityToServer` trim nilai sehingga
  phone tervalidasi dikirim trimmed; History memakai
  `hasServerCustomerIdentity()` (reject `has_identity` true + phone invalid).
- Semua route POST pelanggan (`/api/pesanan`, `/api/pesanan/{order}/bayar/*`,
  `/api/pesanan/{order}/bukti-qris`) memakai limiter identitas `customer-api`
  (60/menit) dan middleware `customer.origin`.
- `customer.origin` menolak request dengan header `Origin`/`Referer` yang
  host-nya berbeda dari host aplikasi (403). Request non-browser tanpa kedua
  header tetap diizinkan karena tidak membawa cookie sesi korban.
- Otorisasi order tetap memakai `EnsureCustomerOrderOwnership`; tidak ada route
  alias/redirect tambahan.
- `POST /api/pesanan` membuat order QR berstatus `draft` beserta item dan
  reservasi stok dalam satu transaksi. Checkout ulang oleh sesi yang sama
  melepas reservasi dan menghapus draft sebelumnya; order non-draft tidak
  disentuh, dan kegagalan checkout baru me-rollback sehingga draft lama tetap
  ada.
- `POST /api/pesanan/{order}/bayar/tunai` dan `/bayar/qris` mengonfirmasi draft
  (`draft → submitted` dengan metode bayar terpilih lewat conditional update
  `WHERE status = draft`; pemilihan tunai juga menetapkan kode order unik).
  Konfirmasi bersamaan hanya menghasilkan satu pemenang; order non-draft
  mendapat 409. Untuk QRIS dengan `qrisProofEnabled=true`
  (`FEATURE_QRIS_PROOF=true`), `Payment/Choose` tidak memanggil `qris-init`;
  klien langsung ke halaman unggah
  `/pelanggan/pesanan/{order}/pembayaran/qris` dan order tetap `Draft`
  (`payment_method = null`). Draft mengunggah bukti sebagai upload-and-submit
  atomik (`Draft → Submitted`, `payment_method = qris`, `qris_status =
  proof_submitted`, `updated_at = now()` mereset TTL) atau memilih **Lewati
  unggah bukti** yang memanggil `qris-init` lalu ke `/pesanan/{order}`. Bila
  `qrisProofEnabled=false`, Choose QRIS memanggil `qris-init` lalu langsung ke
  `/pesanan/{order}` tanpa menyentuh route unggah (route unggah tetap 404).
  Pemilihan tunai selalu ke halaman pesanan `/pesanan/{order}`.
  `showChoose` hanya merender Draft (non-draft dialihkan ke `order.show`);
  `showQrisUpload` merender Draft pemilik serta submitted/pending belum
  diterima atau rejected.
- Pesanan `submitted` menunggu penerimaan kasir dalam
  `limits.customer_acceptance_ttl_minutes` (default 15 menit,
  `LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES`). Tunai diterima lewat
  `acceptSubmitted` (`submitted → pending`; hanya tunai, QRIS ditolak); QRIS
  diterima lewat endpoint terima QRIS (`submitted`/`pending` → `pending` dengan
  `qris_status = accepted`). `startProcessing` memindahkan `pending →
  processing` dan untuk QRIS mensyaratkan `qris_status = accepted`. Submitted
  yang melewati TTL tidak dapat diterima meski reaper belum berjalan;
  `SubmittedOrderReaper` membatalkannya dengan catatan
  `Tidak diterima kasir (kedaluwarsa)` dan melepas reservasi aktifnya.
- Draft tidak muncul di riwayat pelanggan, daftar/query kasir dan aktif,
  dashboard, export, Filament, maupun piutang. Form unggah QRIS dan halaman
  pesanan `/pesanan/{order}` untuk draft mengarahkan pemilik ke halaman "Pilih
  Cara Bayar" (`showQrisUpload` Draft dirender untuk pemilik tanpa redirect);
  publik yang membuka `/pesanan/{order}` untuk draft mendapat 404. Submitted
  tampil di riwayat pelanggan serta daftar/hitungan pending kasir, tetapi
  dikecualikan dari penjualan dashboard dan export Penjualan/Pendapatan & Laba
  sampai diterima kasir.
- Draft yang ditinggalkan dihapus `DraftOrderReaper` setelah TTL reservasi +
  5 menit (reservasi aktif dilepas lebih dulu). Kedua reaper berjalan
  oportunistik dari pembuatan order dan pembacaan ketersediaan menu;
  `SubmittedOrderReaper` juga berjalan sekali per GET terautentikasi kasir
  lewat middleware `TrackCashierHistory` (`1af814f9`; `kasir.order.create`
  dikecualikan karena sudah lewat jalur menu), serta keduanya dari command
  terjadwal `stock:release-expired-reservations`.

## 4. Cookie sesi & proxy

- `SESSION_SECURE_COOKIE=true` untuk profil HTTPS (VPS/Vercel).
- `SESSION_SECURE_COOKIE=false` untuk profil LAN HTTP agar cookie tetap terkirim.
- `TRUSTED_PROXIES` diisi daftar IP proxy yang sah (pisahkan koma). Nilai kosong
  berarti tidak ada proxy yang dipercaya. Pengganti `trustProxies('*')`.

## 5. Bukti QRIS

- Bukti disimpan di disk logis privat `private` (`storage/app/private/qris-proofs`
  untuk disk lokal vps/android; `private-s3` di vercel), bukan disk `public`.
- Kasir melihat bukti lewat URL bertanda tangan berumur 5 menit
  (`kasir.order.qris.proof`, middleware `signed`).
- Validasi unggahan: JPG/JPEG/PNG/WebP, maksimal 5 MB.
- Draft pemilik dapat mengunggah bukti QRIS sebagai upload-and-submit atomik
  (`WHERE status = draft AND payment_method IS NULL`): `Draft → Submitted`,
  `payment_method = qris`, `qris_status = proof_submitted`, `updated_at =
  now()` mereset TTL, file di disk privat dihapus saat konflik/error. Unggah
  ulang untuk `payment_method = qris` berstatus `submitted`/`pending` tetap
  seperti sebelumnya; unggahan ditolak 409 bila bukti sudah diterima/terminal/
  non-QRIS, maksimal 3 pengunggahan ulang, dan unggah/tolak bukti tidak
  memperpanjang TTL penerimaan kasir. File lama dihapus saat diganti atau saat
  bukti diterima/ditolak.
- Route `GET /pelanggan/pesanan/{order}/pembayaran` (`customer.payment.choose`)
  hanya merender Draft; seluruh status non-draft dialihkan ke `order.show`.
  Untuk Draft ia mengirim top-level `qrisProofEnabled` (dihitung di luar cache)
  serta `table_number` integer|null. `GET
  /pelanggan/pesanan/{order}/pembayaran/qris` (`customer.payment.qris`,
  middleware `feature:qris_proof`, 404 saat flag mati) merender form unggah
  `QrisUpload` untuk Draft pemilik serta `submitted`/`pending` yang belum
  diterima atau `rejected`; `pending` yang sudah `accepted`, `processing`,
  `completed`, dan `cancelled` dialihkan ke `/pesanan/{order}`. Payload
  `order` di halaman unggah memuat `status` string (`draft|submitted|...`).
- Route `GET /pesanan/{order}` (`order.show`, `ReceiptController::show`,
  middleware `profile.capability:receipt`) adalah halaman pesanan/struk terpadu
  untuk tunai maupun QRIS, publik maupun pemilik. `order` di-resolve dari
  `public_id` UUID v4 36 karakter; tidak ada `receipt_token`. Payload memuat
  data struk/status termasuk `qris_status` dan `rejection_note`, `table_number`
  integer|null, `payments` dengan `payment_method`, `receiptUrl`
  (`/pesanan/{public_id}`), `isOwner` dari `CustomerSession::owns()`, serta
  top-level `qrisProofEnabled` dan `whatsappShareEnabled`; **tanpa** `phone`
  pelanggan dan **tanpa** shared prop `customer` (shared prop `customer` hanya
  di route `customer.*`). `Receipt/Show` tidak melakukan sync identity client;
  owner bekerja setelah server session sync lewat halaman pelanggan. Tampilan
  publik read-only tanpa back/aksi pemilik/polling (satu-satunya aksi opsional
  adalah share WhatsApp bila `whatsappShareEnabled` true dan
  `cafe.whatsapp_number` diatur); pemilik memakai navigasi/aksi bottom-only
  di `.receipt-page__actions` (tanpa top back): awaiting primary **Kembali ke
  Riwayat**, rejected proof-enabled primary **Upload Ulang Bukti** + secondary
  **Kembali ke Riwayat**, `completed` primary **Pesan Lagi** + secondary
  **Kembali ke Riwayat**, `cancelled` **Kembali ke Riwayat**, accepted
  pending/processing/unpaid/default **Lihat Riwayat**, serta polling 15 detik
  hanya pada status aktif non-rejected. Aksi upload/unggah ulang QRIS mengikuti
  `qrisProofEnabled`; rejected owner mendapat fallback **Kembali ke Riwayat**
  saat flag QRIS mati. Halaman status lama
  `/pelanggan/pesanan/{order}/status`, `customer.order.status`, `showStatus`,
  dan `QrisStatus` sudah dihapus; footer struk (`receipt_footer`) juga dihapus.
- Lihat [`qris.md`](qris.md) untuk state machine dan [`receipt.md`](receipt.md)
  untuk kontrak halaman pesanan/struk.

## 6. Diskon

- Nama field pelanggan/kasir adalah `has_discount_access`.
- Diskon hanya memakai `menus.discounted_price` yang valid
  (`0 < discounted_price < price`). Server mengabaikan nilai tidak valid.
- Lihat `docs/discount.md`.

## 7. Katalog menu pelanggan

- Katalog pelanggan hanya mengirim kolom aman menu (`id`, `category_id`,
  `name`, `price`, `discounted_price`, `image`, `status`) dan tiga field
  ketersediaan; `cost_price`, resep/`menuIngredients`, dan data pemasok tidak
  pernah ikut. Field `image` untuk path storage relatif di-resolve ke URL publik
  disk logis `media` lewat `StorageUrl::public()`; path/URL absolut
  dipertahankan apa adanya (`7e7420b0`).
- Cache `customer_menu_meta_v2` (300 detik) hanya menyimpan metadata kategori
  `{id, name, menu_count}` tanpa nested menu; katalog penuh tidak di-cache.
  Invalidasi lewat `CategoryObserver`, `MenuObserver`, dan `CreateMenu` untuk
  cache baru, legacy `customer_menu`, dan `menu_categories_cashier`.
- `GET /pelanggan/menu` dan `GET /pelanggan/menu/data` memakai halaman menu
  aktif berukuran `limits.customer_menu_per_page` (default 50, env
  `LIMIT_CUSTOMER_MENU_PER_PAGE`; nilai non-positif dijepit ke 1; E2E
  meng-override ke 30 untuk uji load-more 44 menu); filter `category`/`search`
  berjalan di server (wildcard LIKE di-escape). Query Inertia yang rusak
  disanitasi tanpa redirect loop; endpoint JSON mengembalikan 422 untuk filter
  tidak valid.
- Klien menyimpan menu pool dan cache hasil filter per key hanya di memori
  (bukan `localStorage`/`sessionStorage`); identitas pelanggan di
  `sessionStorage.minepos_customer` hanya cache/prefill, bukan source of truth
  (server session tetap kanonik). Fast path scope lengkap memfilter
  lokal tanpa HTTP, sedangkan scope belum lengkap memakai cache atau fetch
  server.
- `GET /pelanggan/menu/snapshot` menerima `ids` array atau daftar koma maksimal
  200 ID per request (klien memecah daftar lebih panjang), menolak input tidak
  valid dengan 422, memvalidasi payload secara ketat (error pada entri rusak),
  dan hanya mengembalikan menu aktif yang diminta tanpa query kategori.
  `/pelanggan/menu` me-resolve/mengikat `meja`/`table` ke sesi dan
  mengembalikan payload `table`; tanpa query `meja`/`table`, `index` dan `data`
  memakai fallback meja yang sudah terikat di sesi (`CustomerSession::table()`).
  Query valid tetap meng-override dan mengikat ulang meja; query tidak valid
  tetap 404 meski sesi punya meja. `/pelanggan/menu/data` tidak mengembalikan
  payload meja; `/pelanggan/menu/snapshot` tidak memiliki parameter maupun
  payload meja. UI menu menyembunyikan segmen meja bila nomor meja tidak
  diketahui (tanpa placeholder tanda hubung).

## Risiko yang diterima sementara

Impersonasi lewat riwayat nomor telepon belum diberi rate limit sesuai keputusan
pemilik. Riwayat memakai identitas sesi server-side yang valid (phone yang
di-bind lewat `POST /pelanggan/identitas`; phone sesi invalid diabaikan/null)
ditambah `rememberedOrderIds`; nomor telepon bukan rahasia/verifikasi, sehingga
sesi baru yang mengetahui nomor tersebut dapat melihat order lama setelah
identity sync (query `?phone=` diabaikan). Daftar order yang dibuat sesi
tersebut tetap menjadi fallback.
