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
- Tidak ada `.js`/`.jsx` baru. Cutover TypeScript sudah selesai: 108 file
  `.ts`/`.tsx`, 0 file JavaScript.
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
- Sesi pelanggan anonim disimpan di `sessionStorage` dan divalidasi ulang
  setiap dibaca; data rusak/kosong tidak boleh membuat halaman crash.
- Polling dipakai pada layar status/order tertentu; interval harus dibatasi
  dan dihentikan saat komponen unmount. `QrisStatus` memakai polling 15 detik
  dengan teks "otomatis update setiap 15 detik" dan berhenti saat selesai/
  dibatalkan/ditolak; `OrderCard` kasir menonaktifkan transisi `Diproses`
  (`processing`) selama QRIS `pending` belum diterima
  (`isQrisAwaitingAcceptance`), selaras dengan penolakan backend 422.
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
- Suite Vitest saat ini: **299 test di 32 file** (diukur 2026-12-15; termasuk
  test baru `OrderCard` dan `QrisStatus`); typecheck dan stylelint lulus
  (2026-12-15). Coverage terakhir terukur di `b7bb07b9`: total lines **79.83%**
  dan design-system lines **100%** (belum diukur ulang setelah gelombang ini).
  Angka ini evidence lokal di operator machine (gitignored), bukan job CI.
- Playwright Chromium (final lokal): **107 passed / 0 failed / 0 skipped** di
  `d09e9103` (~300 s / 5.0m), axe **0 critical / 0 serious** untuk 32 skenario
  visual (termasuk `customer-cart` 360/768/1024/1440), CSS budget **20,776 B
  gzip** (20.29 KB / 120 KB total; 20.29 KB / 60 KB per route); 4 baseline
  `customer-cart-{360,768,1024,1440}.png` disegarkan; evidence
  `.omo/evidence/ux/playwright-final/`.
- Playwright Chromium (historis): **107/107** di `201e01ed` dan **105/105** di
  `a19552f0` (termasuk 4 baseline `public-receipt` yang disegarkan);
  e2e-critical **8/8** terisolasi di `127.0.0.1:8010` dengan
  `database/playwright-critical.sqlite`.

## 6. Gap yang diketahui

- Vitest dan coverage belum menjadi job CI; CI `node` saat ini hanya lint dan
  build. Regression threshold baru berlaku lokal.
- Beberapa area masih di bawah rata-rata coverage: halaman pembayaran QRIS
  customer, komponen piutang kasir, halaman error, dan halaman struk.
- Belum ada test Playwright yang dijalankan pada tiga browser di PR; PR hanya
  Chromium, nightly menjalankan Firefox/WebKit.
- Visual regression memerlukan baseline yang direview; riwayat terakhir: run
  Chromium final `d09e9103` lulus 107/107 dengan 4 baseline
  `customer-cart-{360,768,1024,1440}.png` disegarkan; historis `201e01ed`
  lulus 107/107 dan `a19552f0` lulus 105/105 dengan 4 baseline
  `public-receipt` disegarkan.
- `theme.ts` masih ada untuk kompatibilitas; migrasi penuh ke token CSS belum
  diverifikasi seluruhnya.
- Filter status Riwayat pelanggan (`FilterChips`) hanya menyaring baris pada
  halaman paginator saat ini (`orders.data`); `Total Pesanan` dan pagination
  tetap global. Memilih status dapat menampilkan daftar kosong di halaman saat
  ini meski ada pesanan yang cocok di halaman berikutnya (perilaku yang sudah
  ada; filter status di server belum diimplementasikan).
- Tidak ada offline store browser; Android tetap memakai SQLite lokal, bukan
  frontend offline-first.

## 7. Referensi

- [ADR-0005: TypeScript strict](../adr/0005-typescript-strict.md)
- [ADR-0006: CSS native/token](../adr/0006-native-css-tokens.md)
- [`docs/architecture/testing.md`](testing.md)
- [`docs/design-system.md`](../design-system.md)
- [`docs/testing.md`](../testing.md)
