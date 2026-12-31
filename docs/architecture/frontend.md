# Arsitektur frontend

Frontend MinePOS adalah aplikasi React 19 + Inertia 3 + TypeScript strict yang
di-build dengan Vite 7. Styling memakai CSS native dan design token; Tailwind
hanya dipakai panel Filament. Keputusan tipe dicatat di
[ADR-0005](../adr/0005-typescript-strict.md), styling di
[ADR-0006](../adr/0006-native-css-tokens.md).

## 1. Stack

| Komponen | Versi/fakta |
|---|---|
| React / React DOM | 19.3 |
| Inertia React | 3.11 |
| TypeScript | 5.9, `strict: true`, `allowJs: false` |
| Vite | 7.3 |
| Node | >=24.22.1 |
| Unit/component test | Vitest 5 + Testing Library + jsdom |
| Browser test | Playwright 1.64 |
| Styling | CSS native + token; Tailwind 4 hanya Filament |

## 2. Struktur

```text
resources/js/
├── Pages/                 # shell Inertia tipis; re-export fitur (.tsx)
├── features/
│   ├── cashier/{components,hooks,pages,types}
│   ├── customer/{components,hooks,lib,pages,store,types}
│   └── receipt/pages
├── Components/
│   ├── ui/ds/             # design system .ds-* (Button, Modal, FilterChips, ...)
│   ├── Common/            # Money, CurrencyInput, Pagination, ...
│   └── Shared/            # LoginPage, PasswordField
├── Layouts/               # CashierLayout, CustomerLayout
├── Hooks/                 # useMediaQuery
├── lib/                   # helper murni (currency, pagination, availability)
├── types/                 # model, props halaman, API, Ziggy
├── app.tsx                # entry Vite
├── bootstrap.ts           # axios/Ziggy
└── theme.ts               # kompatibilitas; token utama ada di CSS
```

Aturan:

- `Pages/*` hanya re-export halaman fitur. Logika, state, dan komponen ada di
  `features`.
- Halaman tidak menduplikasi bentuk props; tipe halaman tinggal di
  `resources/js/types/pages.ts`.
- Alias `@/` konsisten di `tsconfig.json`, `vite.config.js`, dan
  `vitest.config.ts`.
- Tidak ada `.js`/`.jsx` baru. Cutover TypeScript sudah selesai: 114 file
  `.ts`/`.tsx` (84 `.tsx`, 30 `.ts`), 0 file JavaScript.
- `any` eksplisit, `@ts-ignore`, dan `@ts-expect-error` tidak dipakai.

## 3. Styling

- Entry: `resources/css/index.css`; urutan layer ditulis eksplisit:
  `tokens`, `base`, `primitives`, `layout`, `components`, `utilities`.
- Token: `resources/css/system/tokens.css`; base di `base.css`; primitives
  dan tipografi di `primitives.css`/`typography.css`.
- Fitur: `resources/css/features/cashier` dan
  `resources/css/features/customer`.
- Login kasir memakai tema kasir: `resources/js/Pages/Auth/Login.tsx`
  mengimpor `resources/css/cashier.css`, dan aturan login di
  `resources/css/features/cashier/login.css` di-scope ke
  `.app-shell[data-interface='cashier']` (latar `--c-bg`, kartu `--c-surface`,
  tombol `--c-blue`). `LoginPage` bersama hanya merender backdrop botani untuk
  antarmuka non-kasir.
- `PasswordField` (`Components/Shared/PasswordField.tsx`) memakai kelas
  `.password-field`, `.password-field__input`, `.password-field__toggle`: satu
  elemen input dipertahankan saat toggle (tidak remount), tombol reveal 44px,
  hover surface inset lewat `background-clip: content-box` (inline
  `backgroundClip` agar tetap inset di layer tema kasir), dan ikon reveal/clear
  native Edge disembunyikan lewat `::-ms-reveal`/`::-ms-clear`.
- Top nav pelanggan ≥768px: item nonaktif `.top-nav__link` tampil sebagai tombol
  sejak kondisi diam (`--surface-glass`, border `--border-subtle`,
  `--radius-lg`, `--shadow-sm`); item aktif memakai `--surface-inverse` /
  `--text-inverse`; pada `(pointer: coarse)` target minimal 44px.
- Filter pelanggan memakai `FilterChips` DS (`role="group"`, `aria-pressed`,
  panah kiri/kanan/Home/End): `layout="equal"` di Riwayat, `layout="scroll"` di
  kategori Menu; tidak ada primitive `Tabs`.
- Aturan `.cart-item*` pelanggan berada di layer customer; selector `.cart-item*`
  kasir di `features/cashier/pos.css` dan `responsive.css` di-scope di bawah
  `.cashier-shell` (`1942e41b`) agar tidak meng-override komponen pelanggan.
- CSS mati `cash-modal`, `qris-success`, `qris-status`, `receipt-modal*`,
  `order-status*`, `.receipt__foot*`, `.receipt__code`, `.receipt__footer-text`,
  dan `.receipt__section--flush` sudah dihapus; kartu mobile pelanggan memakai
  aturan ringkas satu baris dengan padding `var(--space-2) var(--space-3)`
  (8px vertikal/12px horizontal) dan jarak nama→harga 4px (override
  `margin-bottom: 0` dihapus), serta stepper kartu menu memakai
  `padding-block: 0` pada `(pointer: coarse)`.
- Pagination bersama memakai kelas DS `.ds-pagination*` di `primitives.css`
  dengan token netral (`--surface-raised`, `--border-subtle`, `--text-secondary`,
  active `--action-primary-bg`/`--action-primary-fg`, target 36px/44px coarse);
  tidak ada inline style atau impor tema biru/`BLUE`. Nav bersama netral dan
  dikelompokkan ke kiri (tanpa `justify-content: space-between` warisan);
  `ActiveOrders` dan `Receivables/Index` tidak lagi mengoper
  `cashier-pagination`. Wrapper `.cashier-pagination` dengan
  `__info`/`__actions`/`__link` hanya tersisa di `OrderHistory` dan menjadi
  satu-satunya pengguna CSS `.cashier-pagination`; `Pagination.test` menguji
  kelas caller arbitrer `custom-pagination`.
- Komponen React memakai kelas `.ds-*` dan primitives. Inline style hanya
  untuk nilai dinamis (posisi/lebar viewport), bukan struktur statis.
- Tailwind hanya untuk theme Filament di
  `resources/css/filament/admin/theme.css`.
- Stylelint berjalan pada seluruh `resources/css`.

## 4. State dan data

- Data halaman masuk sebagai props Inertia; tidak ada fetch ganda untuk data
  yang sudah dikirim server.
- Keranjang pelanggan memakai Zustand dan `sessionStorage` dengan versi
  skema; tidak ada penyimpanan offline browser yang menjadi sumber
  kebenaran.
- Identitas pelanggan kanonik ada di Laravel session; `SharedProps.customer?:
  CustomerIdentity | null` (`name`, `phone`, `has_discount_access`,
  `has_identity`, `table_code`, `table_number`) hanya tersedia di route
  `customer.*` dan tidak pernah dikirim ke `/pesanan/{order}`. Data rusak/kosong
  tidak boleh membuat halaman crash. `hasServerCustomerIdentity()` mensyaratkan
  `has_identity` true + nama trimmed + phone valid 10–15 digit, sehingga prop
  `has_identity=true` dengan phone invalid tidak di-hydrate.
- `sessionStorage.minepos_customer` hanya cache/prefill (bukan sumber
  kebenaran), divalidasi ulang setiap dibaca; helper di `customerSession.ts`
  menyediakan `isValidCustomerPhone` (10–15 digit), `hasValidCustomerIdentity`
  (nama trimmed non-empty + phone valid), `hasCachedTableMismatch(server,
  cached)` (true hanya bila `customer.table_code` server dan `tableCode` cache
  sama-sama non-empty setelah trim dan berbeda), write/clear cache,
  `parseCustomerSession` (trim `name`/`phone`/`tableCode`/`tableNumber`,
  preservasi `null`), `hydrateFromServerCustomer(server, cached)` (server
  canonical, trim nilai, prefer table server lalu fallback cache, tulis cache),
  dan `syncIdentityToServer(session)`: axios JSON POST ke
  `customer.identity.submit` dengan `Accept: application/json`,
  `withXSRFToken: true`, `withCredentials: true` (CSRF lewat cookie XSRF-TOKEN)
  serta `customer_name`/`phone`/`meja` trimmed dan boolean
  `has_discount_access`.
- `Identity.tsx`: prefill cache hanya bila table cocok; server
  `customer.has_identity` + table cocok → langsung menu (server juga redirect
  `/pelanggan?meja=...`); cache-only valid (nama + phone valid + table cocok)
  auto-sync POST sekali sebelum menu; cache invalid/empty phone tidak auto-skip
  dan form tetap prefill; submit manual wajib phone 10–15 digit, POST JSON ke
  server, menulis cache, lalu navigasi menu; busy/error state; submit
  local-only lama sudah dihapus. `CustomerLayout` hydrate cache dari server
  customer; bila hasil hydrate bukan identity valid, clear cache+cart; server
  identity valid tidak menghapus cart. `Menu/Index` memakai shared `customer` +
  cache: identity server valid langsung ready, cache-only valid menunggu POST
  sync sebelum ready, cache invalid/phone invalid clear cache/cart dan redirect
  entry, gagal sync clear cache/cart dan redirect entry, lalu meneruskan
  effective customer ke panel cart. `Cart/Index` hydrate cache dan background
  sync cache-only sekali; tanpa identity server valid, cache invalid/corrupt/
  empty-phone atau table mismatch → tidak POST, clear cache+cart, redirect
  sekali ke `customer.entry` dengan meja server bila diketahui (replace);
  mismatch tidak menimpa binding meja server. `CustomerCartPanel` menerima prop
  `customer` opsional/fallback cache, mensyaratkan nama + phone valid sebelum
  checkout (selain itu redirect `customer.entry` dengan meja aktif tanpa POST
  order), dan mengirim payload nama/phone/meja trimmed memakai identity kanonik
  (server tetap canonical). `History/Index` hydrate cache dari server;
  server identity valid langsung dipakai; cache valid tanpa server identity
  POST sync sekali lalu `router.reload({ only: ['orders','filters','customer']
  })` agar order lama muncul tanpa membuat order baru; cache invalid tidak
  di-sync; table mismatch tidak POST/reload, clear cache+cart, redirect sekali
  ke `customer.entry` dengan meja server; gagal sync tidak reload/loop.
  `Receipt/Show` tidak melakukan sync client; publik tetap read-only; owner
  bekerja setelah server session sync.
- Alur pembayaran pelanggan: halaman `Payment/Choose` menerima prop top-level
  `qrisProofEnabled` (dan `table_number` integer|null), tidak menampilkan badge
  status belum dikonfirmasi maupun modal tunai; memilih tunai mengirim pilihan
  lalu menavigasi ke `/pesanan/{public_id}` (`order.show`). Untuk QRIS: bila
  `qrisProofEnabled=true`, konfirmasi QRIS **tidak** memanggil `POST
  /api/pesanan/{order}/bayar/qris` (`qris-init`); klien langsung menavigasi ke
  halaman unggah `/pelanggan/pesanan/{public_id}/pembayaran/qris` dan order
  tetap `Draft` (`payment_method = null`). Bila `qrisProofEnabled=false`, klien
  POST `qris-init` lalu langsung menavigasi ke `/pesanan/{public_id}` tanpa
  menyentuh route unggah (route tetap 404 saat flag mati). Helper cue di
  `Choose` adalah `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah
  pembayaran.` Draft bertahan sejak "Lanjut Pembayaran" melewati pilih
  pembayaran dan QRIS upload/skip; back mempertahankan Draft. Halaman
  `Customer/Order/Status` (`Order/Status.tsx`), `QrisStatus`, dan tipe
  `CustomerQrisStatusPageProps` sudah dihapus; state status/receipt digabung ke
  halaman `Receipt/Show` (`resources/js/features/receipt/pages/Show.tsx`,
  re-export `Pages/Receipt/Show.tsx`).
- Halaman pesanan/struk terpadu `/pesanan/{order}` (`order.show`) adalah
  halaman kanonik untuk tunai dan QRIS, publik maupun pemilik. `order`
  memakai `public_id` UUID v4 36 karakter; tidak ada `receipt_token` maupun
  `receipt_footer`. Payload `order` memuat data struk/status termasuk
  `qris_status` dan `rejection_note`, `table_number` integer|null, dan
  `payments` dengan `payment_method`, tanpa `phone` pelanggan; `cafe` hanya
  `receipt_title` dan `receipt_header`; `receiptUrl` = `/pesanan/{public_id}`;
  `isOwner` dikirim server; props top-level `qrisProofEnabled` dan
  `whatsappShareEnabled` mengikuti `Feature::enabled('qris_proof')` dan
  `Feature::enabled('receipt_whatsapp')`; shared prop `customer` tidak dikirim
  di halaman ini. Tampilan publik read-only tanpa
  tautan kembali, aksi pemilik, polling, teks polling, atau navigasi pelanggan;
  satu-satunya aksi opsional di publik adalah tombol share WhatsApp (`wa.me`)
  bila `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur. Pemilik
  navigasi/aksi bottom-only di `.receipt-page__actions` (`.receipt-page__top`/
  `.receipt-page__back` dihapus): primary awaiting **Kembali ke Riwayat**,
  secondary opsional **Upload Bukti Pembayaran
  (opsional)** untuk QRIS belum diterima dan belum `proof_submitted` hanya bila
  `qrisProofEnabled=true`, catatan "Bukti pembayaran sudah dikirim. Menunggu
  verifikasi kasir." untuk `proof_submitted`, rejected proof-enabled primary
  **Upload Ulang Bukti** + secondary **Kembali ke Riwayat** (bila flag false
  fallback **Kembali ke Riwayat** dengan deskripsi `Hubungi kasir untuk bantuan
  lebih lanjut.`), heading/notice penolakan tetap tampil untuk semua, **Lihat
  Riwayat** untuk accepted `pending`/`processing`/`unpaid`/default, `completed`
  primary **Pesan Lagi** + secondary **Kembali ke Riwayat**, `cancelled`
  **Kembali ke Riwayat** (tanpa banner "Pesanan Dibatalkan"; hanya baris Status
  + notice **Alasan** opsional), serta notice **Alasan** bila `rejection_note`
  ada. `completed`/`cancelled` tidak menampilkan banner menunggu; baris
  **Status** struk selalu dirender. Kontrak tipe:
  `ReceiptPayment` menambah `payment_method`, `ReceiptOrder.table_number` dan
  `CustomerPaymentChoosePageProps.table_number` menjadi `number | null`,
  `phone` dihapus dari `ReceiptOrder`, dan seluruh komentar `ULID` di
  `resources/js` sudah diganti `UUID`.
- Polling halaman pesanan berjalan tiap 15 detik dengan teks "Halaman ini
  otomatis update setiap 15 detik" hanya untuk pemilik pada status aktif dan
  bukan bukti ditolak; polling berhenti untuk `completed`/`cancelled`/bukti
  ditolak (dan saat unmount). Rekonsiliasi keranjang hanya untuk pemilik.
  `OrderCard` kasir tetap menonaktifkan transisi `Diproses` (`processing`)
  selama QRIS `pending` belum diterima (`isQrisAwaitingAcceptance`), selaras
  dengan penolakan backend 422.
- `Payment/QrisUpload` (route `GET
  /pelanggan/pesanan/{order}/pembayaran/qris` digate `feature:qris_proof`,
  404 saat flag mati) dirender untuk Draft milik pemilik dan untuk
  `submitted`/`pending` belum diterima atau `rejected`; `showQrisUpload` tidak
  lagi mengalihkan Draft ke halaman pilih pembayaran, sedangkan `pending`
  accepted/`processing`/`completed`/`cancelled` dialihkan ke `/pesanan/{order}`.
  Payload `order` menyertakan `status` string (`draft|submitted|pending|...`);
  `QrisUploadOrder.status: OrderStatus`, `OrderStatus` TS kini memuat `draft`,
  dan label kasir memetakan `draft: 'Belum Dikonfirmasi'`. Pada Draft, back
  menuju `customer.payment.choose` (`Kembali ke pilihan pembayaran`), skip
  memanggil `qris-init` lalu `order.show`, dan upload bukti melakukan
  upload-and-submit QRIS lalu `order.show`. Pada order non-draft, back menuju
  `order.show` (`Kembali ke halaman pesanan`), skip langsung ke `order.show`
  tanpa POST, dan upload bukti POST lalu `order.show`. Tidak ada layar sukses
  "Bukti Dikirim!". `Choose` dan `QrisUpload` menjaga tombol submit/upload
  (serta kontrol lewati/kembali) tetap loading dan nonaktif selama proses/
  navigasi setelah sukses; state hanya di-reset saat error (`0afef8de`). Tipe
  respons tak terpakai `ChooseCashResponse`/`ChooseQrisResponse`/
  `PaymentActionResponse` dan field `CustomerHistoryRow.customer_name` sudah
  dihapus.
- Riwayat tidak membuka modal struk: `history()` mengirim `receipt_url` dan
  tombol **Detail** pada `HistoryCard` adalah tautan ke `/pesanan/{public_id}`
  di tab yang sama. Halaman publik tidak memberi tautan kembali dan pemilik
  tidak memiliki tautan back di atas; navigasi pemilik bottom-only di
  `.receipt-page__actions` dengan aksi **Kembali ke Riwayat** ke
  `/pelanggan/riwayat` (lihat matriks aksi bottom-only di atas). Footer struk
  (`receipt_footer`, dua baris footer, dan CSS
  `.receipt__foot*`/`.receipt__code`/`.receipt__footer-text`) sudah dihapus;
  catatan luar "Struk digital ini dapat dibuka kapan saja melalui tautan yang
  sama." tetap ada. Bagian WhatsApp hanya
  dirender bila `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur
  (tanpa teks petunjuk; tombol tersedia untuk publik maupun pemilik), `No.
  Pesanan` memakai ukuran yang sama dengan metadata lain, dan padding
  `.receipt-row`/`.receipt-payment` 5px.
- Riwayat memakai filter status server-side: chip `FilterChips` dikendalikan
  props `filters.status` (`all|pending|processing|completed`), perubahan
  memanggil `router.get(route('customer.history'), { status }, { preserveState,
  preserveScroll, replace, only: ['orders', 'filters'] })`; server selalu
  mengecualikan draft, memetakan `pending` ke `submitted`+`pending`, memakai
  10 baris/halaman (`limits.customer_history_per_page`) dengan `withQueryString()`
  dan total/pagination terfilter. Batasan filter page-local klien sudah dihapus.
  Komponen `Pagination` (`Components/Common/Pagination.tsx`) direfaktor ke
  kelas DS `.ds-pagination*` tanpa inline style/impor tema biru; mode offset
  dan cursor tetap didukung, link mempertahankan query string, nav netral
  dikelompokkan ke kiri, dan halaman kasir tidak lagi mengoper
  `cashier-pagination` ke nav. Wrapper `.cashier-pagination` hanya dipakai
  `OrderHistory`.
- Cart/menu/table/header: urutan harga `CartItemRow` adalah harga efektif bold
  di kiri, lalu meta `unit × N` (hanya qty > 1), lalu harga asli dicoret di
  kanan paling akhir. Jarak nama→harga memakai margin `.cart-item__name` 4px
  dan row-gap `.cart-item__pricing` 4px (berlaku halaman keranjang dan aside
  desktop, termasuk `<480px` setelah override `margin-bottom: 0` dihapus).
  Pada `<480px`, `.cart-item` memakai kartu ringkas satu baris:
  `42px minmax(0, 1fr) auto`, padding `var(--space-2) var(--space-3)` (vertikal
  8px/horizontal 12px), gap 8px/10px, thumbnail 42px, tombol stepper 36px di
  kolom 3 lewat `.cart-item__actions { display: contents; }`, tinggi kartu
  diskon qty=2 sekitar **95.84px** (≤100px test Playwright), dan tanpa overflow
  horizontal pada 320/360/390px. Spec Playwright `customer-menu-ux.spec.ts`
  menguji pada 360px computed `margin-bottom` `4px` dan gap nama→harga
  3.5–4.5px; hanya baseline `customer-cart-360.png` yang berubah. Kartu menu
  stabil saat menambah item pada `(pointer: coarse)`
  (`padding-block: 0` sehingga stepper 44px sama dengan tombol
  `+ Tambah`/`Habis`); menu `index`/`data` fallback ke meja sesi
  (`CustomerSession::table()`) saat query `meja`/`table` tidak dikirim dan UI
  menyembunyikan segmen meja bila nomor tidak diketahui. Header Riwayat memakai
  padding atas `--space-5` (20px) dan gutter About pada ≥768px disamakan dengan
  History lewat `--shell-gutter-lg` di `responsive.css` (dipindah dari
  `identity.css` di `0afef8de` dengan computed layout sama).
- Menu pelanggan memakai kontrak server-side: props awal hanya halaman pertama
  (`limits.customer_menu_per_page`, default 50; E2E override 30) + metadata
  kategori `{id, name, menu_count}`; `customer.menu.data` menangani filter
  kategori, pencarian ter-debounce 300ms, dan halaman berikutnya (append
  deduped `id`) dengan abort/request-id guard. Klien menyimpan menu pool dan
  cache hasil per filter key di memori komponen (tidak ditulis ke storage).
  Scope lengkap memakai fast path lokal tanpa HTTP: `Semua` memakai total
  respons server tanpa filter dan kategori memakai `menu_count`; scope belum
  lengkap memakai hasil cache bila pernah dikunjungi, selain itu fetch server.
  Load-more mengambil halaman server `page + 1`, append, dan menyimpan ke cache.
  Tidak ada fallback memuat seluruh katalog di klien.
- Polling menu pelanggan 60 detik hanya memanggil `customer.menu.snapshot`
  untuk ID menu yang sedang dimuat (dipecah per 200 ID) dan memperbarui daftar
  termuat, pool, serta cache hasil dengan generation guard agar respons lama
  tidak menimpa filter baru; menu yang hilang atau nonaktif ditandai tidak
  tersedia. `MenuStockService::decorateMenusWithAvailability` menjadi jalur
  bersama ketersediaan/reaper; tidak ada cache katalog penuh.
  `CustomerCartPanel` memiliki refresh keranjang sendiri lewat snapshot
  berdasarkan ID item (mount, perubahan ID, tiap 60 detik, abort saat unmount)
  sehingga polling Inertia katalog penuh dihapus.
- Header grup menu (`.menu-page__group-head`) selalu dirender dengan tinggi
  minimum tetap; saat loading/kosong label memakai `\u00A0` dan `aria-hidden`
  agar aside keranjang desktop tidak bergeser vertikal.
- Route helper memakai Ziggy; URL memakai `public_id`, bukan primary key
  numerik.
- Navigasi pelanggan responsif: bottom nav di <768px, top nav di ≥768px,
  dengan satu sumber tab di
  `resources/js/features/customer/components/customerNav.ts` (`f6f57a8a`).
  Item top nav nonaktif berbentuk tombol (surface + border) sejak kondisi diam.
  Badge jumlah pada cart bar sudah dihapus (`f33d2132`); toast desktop
  dinaikkan agar tidak menutupi bottom nav.

## 5. Test frontend

```bash
npm run test:unit        # Vitest + RTL
npm run test:coverage    # threshold aktif
npm run typecheck
npm run lint
npm run stylelint
npm run build
npx playwright test      # butuh app berjalan atau PLAYWRIGHT_WEB_SERVER=1
```

- Vitest mencakup design system, layout, halaman kasir/customer, helper, dan
  store. Snapshot-only test tidak dipakai untuk perilaku.
- Coverage threshold di `vitest.config.ts`: total lines 60%, design system
  80%, `lib` 90%, customer store 90%.
- Playwright mencakup smoke, visual regression, CSS budget, cutover TypeScript,
  dan alur pelanggan/kasir. Baseline screenshot disimpan di
  `tests/playwright/__screenshots__`.
- Suite Vitest saat ini: **390 test di 34 file** (latest `4c2486fd`, 58.87s;
  parallel final run 81.08s historical; typecheck pass; mencakup identity
  server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` cache-only
  guard, penolakan cache invalid/corrupt/empty-phone, validasi checkout nama +
  phone valid, trim helper, Identity/Menu/Cart/History/Layout hydration/sync,
  `customerSession` helpers, QRIS defer/upload/back/skip, bottom-only receipt
  nav, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke
  kasir setelah Anda menyelesaikan langkah pembayaran.`; sebelumnya 367/34 di
  `490eea64` 50.42s historis, frontend lane prior run 58.39s historical/parallel,
  333/32 di `af876b6e` 67.66s historis, 74.24s di `1a26a4af`, 328/32 di
  `452ba01e` historis, 323/32 di `757de2e4`, 317/33 di `0afef8de`, 313/33 di
  `6819403b`, dan 299/32 pada 2026-12-15 historis); eslint/stylelint/prettier
  lulus per lane (hanya warning file ignored pre-existing). Peringatan stderr
  React `preserveScroll` pre-existing/non-failing. Coverage terakhir terukur di
  `b7bb07b9`: total lines **79.83%** dan design-system lines **100%** (belum
  diukur ulang). Angka ini evidence lokal operator (gitignored), bukan job CI.
- Playwright Chromium (lokal terakhir): **116 passed / 0 failed / 0 skipped**
  di `4c2486fd` (8.3m, final rerun clean; run paralel pertama sempat 115/116
  karena satu timeout screenshot visual 5000ms akibat beban dengan baseline
  byte-identical, rerun final 116/116 0 flaky; targeted subset 9 passed); tidak
  ada perubahan spec/baseline; termasuk 2 regresi identity server-canonical
  (returning customer via Identity dan cache-only sync di Riwayat; order lama
  muncul tanpa POST order baru), serta regresi QRIS draft-before-upload/back ke
  Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**;
  axe **0 critical / 0 serious** untuk 32 skenario visual (29 moderate);
  console errors kosong; CSS budget **20,540 B gzip** (20.06 KB / 120 KB total;
  20.06 KB / 60 KB per route), Filament theme excluded **71,340 B gzip** (69.67
  KB); build succeeded; evidence
  `.omo/evidence/ux/playwright-customer-session-lowfix/` (previous
  `.omo/evidence/ux/playwright-customer-session/`).
- Playwright Chromium (previous lokal final, historis): **116 passed / 0 failed
  / 0 skipped** di `4391f76e` (5.7m), termasuk 2 regresi baru identity
  server-canonical, regresi QRIS draft-before-upload/back ke Choose, bottom-only
  receipt nav, dan primary awaiting **Kembali ke Riwayat**; 7 spec Playwright
  berubah; tidak ada baseline berubah (`visual diff` kosong); axe **0 critical
  / 0 serious** untuk 32 skenario visual (29 moderate); console errors kosong;
  CSS budget **20,540 B gzip**; evidence
  `.omo/evidence/ux/playwright-customer-session/`.
- Playwright Chromium (previous lokal final, historis): **114 passed / 0 failed
  / 0 skipped** di `67f3921a` (7.7m), termasuk regresi QRIS
  draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary
  awaiting **Kembali ke Riwayat**; spec berubah `e2e-critical.spec.ts` +
  `customer-menu-ux.spec.ts`; tidak ada baseline berubah (`public-receipt` 4/4
  byte-identical); axe **0 critical / 0 serious** untuk 32 skenario visual (29
  moderate); console errors kosong; CSS budget **20,540 B gzip**; build manifest
  `Show-CiBElHJ6.js`, CSS `app-BpA7Ysuo.css`; evidence
  `.omo/evidence/ux/playwright-qris-defer/`.
- Playwright Chromium (previous lokal final, historis): **114 passed / 0 failed
  / 0 skipped** di `987b0b7b` (366.19 s / 6.1m), e2e-critical **8/8** dalam
  full run; spec `customer-menu-ux.spec.ts` (+11 baris) menguji pada 360px
  computed `margin-bottom` `4px` dan gap nama→harga 3.5–4.5px dengan tinggi
  kartu ≤100px; baseline berubah tepat 1 (`customer-cart-360.png`); axe **0
  critical / 0 serious** untuk 32 skenario visual; console errors kosong; CSS
  budget **20,602 B gzip** (20.12 KB / 120 KB total; 20.12 KB / 60 KB per
  route), Filament theme excluded **71,340 B gzip** (69.67 KB); evidence
  `.omo/evidence/ux/playwright-review-fixes/`.
- Playwright Chromium (previous lokal final, historis): **114 passed / 0
  failed / 0 skipped** di `757de2e4` (340 s / 5.6m), e2e-critical **8/8**
  (QRIS-first → halaman unggah → halaman terpadu pemilik → Kembali ke Riwayat
  → riwayat dengan filter server; Detail link same-tab), 8 baseline disegarkan
  (`customer-cart-{360,768,1024,1440}.png`,
  `public-receipt-{360,768,1024,1440}.png`), axe **0 critical / 0 serious**
  untuk 32 skenario visual, CSS budget **20,601 B gzip** (20.12 KB / 120 KB
  total; 20.12 KB / 60 KB per route); evidence
  `.omo/evidence/ux/playwright-final-unify/`.
- Playwright Chromium (previous lokal final, historis): **114 passed / 0
  failed / 0 skipped** di `0afef8de` (415 s / 6.9m), no spec/baseline changes,
  axe **0 critical / 0 serious** untuk 32 skenario visual, CSS budget
  **20,544 B gzip** (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route);
  e2e-critical alur QRIS/pembayaran terpadu lulus (termasuk guard
  disabled-during-navigation); evidence `.omo/evidence/ux/playwright-batch2-final/`.
- Playwright Chromium (historis `6819403b`): **114 passed / 0 failed / 0
  skipped** (~490 s / 8.1m), axe **0 critical / 0 serious** untuk 32 skenario
  visual (termasuk `customer-cart` dan `public-receipt` 360/768/1024/1440),
  CSS budget **20,573 B gzip** (20.09 KB / 120 KB total; 20.09 KB / 60 KB per
  route); 8 baseline disegarkan: `customer-cart-{360,768,1024,1440}.png` dan
  `public-receipt-{360,768,1024,1440}.png`. Test baru mencakup cart mobile
  ringkas/tanpa overflow/urutan harga, stabilitas tinggi kartu menu coarse,
  fallback meja sesi, perataan header Riwayat/Tentang, dan struk publik;
  e2e-critical diadaptasi ke alur status QRIS terpadu; evidence
  `.omo/evidence/ux/playwright-batch2/`.
- Playwright Chromium (historis): **107/107** di `d09e9103` dan `201e01ed`,
  serta **105/105** di `a19552f0` (termasuk 4 baseline `public-receipt` yang
  disegarkan); e2e-critical **8/8** terisolasi di `127.0.0.1:8010` dengan
  `database/playwright-critical.sqlite`.

## 6. Gap yang diketahui

- Vitest dan coverage belum menjadi job CI; CI `node` saat ini hanya lint dan
  build. Regression threshold baru berlaku lokal.
- Beberapa area masih di bawah rata-rata coverage: halaman pembayaran QRIS
  customer, komponen piutang kasir, halaman error, dan halaman struk.
- Belum ada test Playwright yang dijalankan pada tiga browser di PR; PR hanya
  Chromium, nightly menjalankan Firefox/WebKit.
- Visual regression memerlukan baseline yang direview; riwayat terakhir: run
  Chromium terakhir `4c2486fd` lulus 116/116 tanpa baseline berubah (8.3m final
  rerun clean; run paralel pertama timeout screenshot visual 5000ms dengan
  baseline byte-identical; tidak ada perubahan spec/baseline); sebelumnya
  `4391f76e` lulus 116/116 tanpa baseline berubah (visual diff kosong; 7 spec
  Playwright diperbarui untuk identity server-canonical);
  sebelumnya `67f3921a` lulus 114/114 tanpa baseline berubah
  (`public-receipt` 4/4 byte-identical) dan spec `e2e-critical`/
  `customer-menu-ux` diperbarui untuk QRIS defer-upload, bottom-only nav, dan
  **Kembali ke Riwayat**; sebelumnya `987b0b7b` lulus 114/114 dengan 1 baseline
  berubah (`customer-cart-360.png`); `757de2e4` lulus 114/114 dengan 8
  baseline disegarkan (`customer-cart-{360,768,1024,1440}.png` dan
  `public-receipt-{360,768,1024,1440}.png`); `0afef8de` lulus 114/114 tanpa
  perubahan spec/baseline; historis `6819403b` lulus 114/114 dengan 8 baseline
  disegarkan; historis `d09e9103` dan `201e01ed` lulus 107/107, dan
  `a19552f0` lulus 105/105 dengan 4 baseline `public-receipt` disegarkan.
- `theme.ts` masih ada untuk kompatibilitas; migrasi penuh ke token CSS belum
  diverifikasi seluruhnya.
- Tidak ada offline store browser; Android tetap memakai SQLite lokal, bukan
  frontend offline-first.

## 7. Referensi

- [ADR-0005: TypeScript strict](../adr/0005-typescript-strict.md)
- [ADR-0006: CSS native/token](../adr/0006-native-css-tokens.md)
- [`docs/architecture/testing.md`](testing.md)
- [`docs/design-system.md`](../design-system.md)
- [`docs/testing.md`](../testing.md)
