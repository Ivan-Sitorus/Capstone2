# MinePOS Design System (React / Customer Web)

Dokumen ini menjelaskan design system pure CSS untuk permukaan pelanggan (React + Inertia).
Panel admin (Filament) **tetap memakai Tailwind** dan tidak terpengaruh oleh aturan di sini.

- Token: `resources/css/system/tokens.css`
- Primitives: `resources/css/system/primitives.css`
- Layout & halaman pelanggan: `resources/css/features/customer/` (modul shell, menu, cart, history, identity, payment, receipt, responsive)
- Komponen React: `resources/js/Components/ui/ds/`
- Latar motif: `public/images/wallpaper-botanical.svg` (+ AVIF/WebP)

CSS diimpor dari `resources/js/app.tsx` melalui `resources/css/index.css` (urutan
layer eksplisit). Tidak ada utility Tailwind di komponen pelanggan.

---

## 1. Prinsip

1. **Token-first.** Tidak boleh ada nilai warna/spacing/radius/shadow hardcoded di komponen
   yang sudah dimigrasi. Selalu pakai `var(--...)`.
2. **Pure CSS.** Kelas BEM (`.menu-card__body`) + atribut varian (`data-variant`,
   `data-tone`, `data-size`). Tanpa Tailwind, tanpa CSS-in-JS, tanpa inline style struktural.
3. **Mobile-first.** Gaya dasar untuk ponsel; peningkatan di `min-width: 480px`,
   `768px`, `1024px`.
4. **Aksesibel.** Fokus terlihat (`--focus-ring`), label eksplisit, `aria-*` pada kontrol
   kustom, target sentuh 44px pada perangkat sentuh.
5. **Identitas dipertahankan.** Palet warm-stone + aksen oranye, kartu rounded,
   bottom navigation, dan tipografi Inter seperti desain awal.

---

## 2. Token

Semua token berada di `:root` (`tokens.css`). Kelompoknya:

### Warna brand & netral

| Token | Nilai | Pemakaian |
|---|---|---|
| `--color-brand-500` | `#C4531C` | latar aksen/CTA; putih di atasnya 4.56:1 |
| `--color-brand-600` | `#B4531F` | hover CTA + harga menu; putih 5.0:1 |
| `--color-brand-700` | `#8A3C10` | tautan/ikon teks di atas permukaan ivory |
| `--color-brand-50` | `#FFF0E8` | latar info/aksen lembut |
| `--color-stone-50` | `#F7F5F2` | halaman |
| `--color-stone-700` | `#44403C` | tombol utama |
| `--color-stone-900` | `#1C1917` | teks utama / bar keranjang |
| `--color-navy-700` | `#1E3A4C` | header identitas |

### Token semantik

| Kelompok | Token |
|---|---|
| Surface | `--surface-page`, `--surface-raised`, `--surface-sunken`, `--surface-glass`, `--surface-inverse`, `--surface-accent-soft` |
| Text | `--text-primary`, `--text-secondary`, `--text-muted`, `--text-subtle`, `--text-inverse`, `--text-brand` |
| Border | `--border-subtle`, `--border-strong`, `--border-accent` |
| Action | `--action-primary-bg`, `--action-primary-bg-hover`, `--action-accent-bg`, `--action-secondary-bg`, `--action-danger-bg`, `--action-disabled-*` |
| Status | `--status-success-*`, `--status-warning-*`, `--status-danger-*`, `--status-info-*`, `--status-neutral-*` |

### Spacing, radius, shadow

- Spacing grid 4px: `--space-1` … `--space-16` (4 … 64px).
- Radius: `--radius-xs` 6, `--radius-sm` 8, `--radius-md` 10, `--radius-lg` 12,
  `--radius-xl` 16, `--radius-2xl` 20, `--radius-pill` 999.
- Shadow: `--shadow-xs`, `--shadow-sm`, `--shadow-md`, `--shadow-lg`, `--shadow-xl`,
  `--shadow-nav`.

### Tipografi

- `--font-sans` / `--font-display`: Inter + system stack.
- Ukuran: `--text-2xs` 10 … `--text-4xl` 32px.
- Line-height: `--leading-tight`, `--leading-snug`, `--leading-normal`, `--leading-relaxed`.
- Weight: regular 400 / medium 500 / semibold 600 / bold 700.

### Layout, z-index, motion

- Shell: `--shell-max-mobile` 430px, `--shell-max-tablet` 840px, `--content-max` 640px.
- `--tap-target` 44px, `--bottom-nav-height` 64px.
- Safe area: `--safe-top`, `--safe-bottom`, `--safe-left`, `--safe-right`.
- Z-index: `--z-backdrop` 0, `--z-content` 1, `--z-sticky` 50, `--z-nav` 100,
  `--z-overlay` 300, `--z-toast` 400.
- Motion: `--duration-fast` 140ms, `--duration-base` 200ms, `--ease-out`.

### Palet kasir

Kasir punya dokumen sendiri: [design-system-cashier.md](design-system-cashier.md).
Token `--cashier-sidebar`, `--cashier-sidebar-logo`, `--cashier-sidebar-border`,
`--cashier-active`, `--cashier-text`, `--cashier-muted` disiapkan di Wave 3b-2,
tetapi implementasi akhir memakai palet lokal `--c-*` di modul
`resources/css/features/cashier/foundation.css` (diimpor `cashier.css`; sidebar
navy, aksen biru). Lihat dokumen kasir untuk daftar lengkap.

---

## 3. Primitives

Lokasi: `resources/js/Components/ui/ds/`. Semua diekspor dari `index.ts`.

| Komponen | Atribut varian | Catatan |
|---|---|---|
| `Button` | `variant`: primary, secondary, ghost, danger, accent, whatsapp · `size`: sm, md, lg · `block` | default `md` ≥44px; mendukung `as="a"` / komponen Inertia |
| `IconButton` | `variant`: default, ghost, inverse · `size`: sm, md | `label` wajib (aria-label + title) |
| `Card` | `tone`: raised, glass, inverse · `padding`: none, sm, md, lg | dasar kartu |
| `Input` | — | label, hint, error, ikon kiri, `aria-invalid`/`aria-describedby` |
| `Textarea` | — | label, hint, error |
| `Select` | — | label, hint, error, chevron CSS |
| `Badge` | `tone`: neutral, success, warning, danger, info, brand · `variant`: soft, solid | `status` memetakan `submitted`/`pending` warning, `processing` info, `completed` success, `cancelled`/`rejected`/`unpaid` danger; fallback neutral |
| `Modal` | `presentation`: dialog (default), sheet | Escape/scrim menutup, fokus awal, scroll lock, bottom sheet <480px |
| `Toast` + `ToastRegion` | `tone`: info, success, danger | `role="status"`, `aria-live="polite"` |
| `EmptyState` | — | ikon, judul, deskripsi, aksi |
| `Skeleton` | — | shimmer; berhenti saat `prefers-reduced-motion` |
| `MoneyText` | — | Rupiah id-ID via `formatRupiah` |
| `DateText` | `mode`: date, time | tanggal id-ID zona Asia/Jakarta |
| `QuantityStepper` | `size`: sm, md · `min`, `max` | `role="group"`, label per tombol |
| `FilterChips` | `layout`: equal, scroll · `disabled` | `role="group"` + `aria-pressed`; panah kiri/kanan/Home/End memindahkan seleksi dan fokus; menggantikan `Tabs` (`equal` untuk Riwayat, `scroll` untuk kategori Menu); item nonaktif `--surface-glass` + `--shadow-sm`, aktif `--action-primary-bg` |

Pagination bersama (`resources/js/Components/Common/Pagination.tsx`) memakai
kelas DS `.ds-pagination`, `.ds-pagination__link`, `.ds-pagination__current`,
`.ds-pagination__disabled`, `.ds-pagination__ellipsis`, dan
`.ds-pagination__label` di `primitives.css`. Gaya hanya memakai token netral
(`--surface-raised`, `--border-subtle`, `--text-secondary`, active
`--action-primary-bg`/`--action-primary-fg`), target 36px (44px pada
`pointer: coarse`), tanpa inline style atau impor tema biru/`BLUE`; mendukung
mode offset dan cursor, `aria-current="page"`, `aria-disabled`, serta link
yang mempertahankan query string. Nav bersama dirender netral dan dikelompokkan
ke kiri (tanpa `justify-content: space-between` warisan yang melebarkan nav).
`ActiveOrders` dan `Receivables/Index` memakai `<Pagination>` tanpa
`cashier-pagination`; wrapper `.cashier-pagination` dengan
`__info`/`__actions`/`__link` hanya tersisa di `OrderHistory` dan menjadi
satu-satunya pengguna CSS `.cashier-pagination`. `Pagination.test` menguji
kelas caller arbitrer `custom-pagination` dan memastikan `cashier-pagination`
tidak menempel di nav.

`PasswordField` (`resources/js/Components/Shared/PasswordField.tsx`, bukan
primitive `ds`) memakai `.password-field`, `.password-field__input`, dan
`.password-field__toggle`. Input dipertahankan sebagai satu elemen saat toggle
(tidak remount), tombol reveal memiliki hit area 44px, hover surface inset
lewat `background-clip: content-box` (inline `backgroundClip` agar tetap inset
di layer tema kasir), dan ikon reveal/clear native Edge disembunyikan lewat
`.ds-input[type='password']::-ms-reveal` / `::-ms-clear`.

### Aturan pemakaian

- Jangan menulis ulang tombol/kartu/input ad-hoc; pakai primitive.
- Varian baru ditambahkan sebagai selector `[data-variant='...']` di `primitives.css`,
  bukan override inline.
- Jangan memakai `className` Tailwind di komponen pelanggan.
- Teks nominal uang memakai `MoneyText`, tanggal memakai `DateText`.
- Ikon dari `lucide-react`; ikon dekoratif wajib `aria-hidden="true"`.

---

## 4. Layout & breakpoint

Shell: `.app-shell` → `.app-shell__backdrop` → `.app-shell__inner` → `.app-shell__content`.

| Breakpoint | Perilaku |
|---|---|
| < 480px | satu kolom; gutter 20px; lebar `min(100%, 430px)`; bottom nav menempel; cart bar di atas nav |
| ≥ 480px | gutter 24px; grid menu minimal 160px |
| ≥ 768px | shell 840px; halaman menu menjadi **dua kolom** (menu + aside keranjang 320px); cart bar disembunyikan; bottom nav diganti top nav inline (3 tab, tanpa Keranjang); halaman baca dibatasi 640px |
| ≥ 1024px | aside 340px; grid menu minimal 180px; padding atas header lebih besar |

- Tinggi minimum memakai `100dvh`; safe-area memakai `env(safe-area-inset-*)`
  (`viewport-fit=cover` di `resources/views/app.blade.php`).
- Grid menu: `repeat(auto-fit, minmax(150px, 1fr))` (naik 160/170/180 pada breakpoint).
- Tidak ada `position: fixed` untuk konten halaman. Fixed hanya untuk bottom nav,
  cart bar (mobile), overlay modal, dan toast.
- Tidak ada `maxWidth: 430` inline; lebar diatur shell/token.
- Tidak ada scroll horizontal: diuji pada 360/430/768/1024.

### Kelas halaman utama

`menu-page`, `chips-wrap`/`ds-filter-chips__item`, `menu-grid`/`menu-card`, `cart-bar`, `cart-aside`,
`cart-page`/`cart-item`/`summary`, `history-page`/`history-card`, `identity-page`/
`identity-hero`/`identity-card`, `about-page`, `payment-page`/`method`,
`qris-page`/`qris-card`, `receipt-page`/`receipt`, `receipt-status`,
`receipt-page__actions`/`receipt-page__notice`/`receipt-page__proof-note`/
`receipt-page__note`. Kelas `receipt-page__top`/`receipt-page__back` sudah
dihapus (navigasi pemilik bottom-only).

Halaman pesanan/struk terpadu (tunai maupun QRIS, publik maupun pemilik)
memakai `receipt-page`/`receipt` di `/pesanan/{order}`. Kelas `order-status*`
dan kelas halaman `QrisStatus` terpisah sudah dihapus.

### Perilaku pelanggan terkini

- Identitas pelanggan: server Laravel session kanonik; `sessionStorage.minepos_customer`
  hanya cache/prefill. Halaman Identity mem-prefill dari cache bila table cocok,
  auto-redirect/auto-sync ke menu bila server/cache identity valid, menolak
  phone di luar 10–15 digit, dan submit JSON ke `customer.identity.submit`
  dengan busy/error state. Menu/Cart/Layout hydrate cache dari shared prop
  `customer` (hanya route `customer.*`); cache invalid/corrupt/empty-phone
  ditolak (clear cache+cart; Cart/Menu redirect entry, `CustomerCartPanel`
  mensyaratkan nama + phone valid sebelum checkout tanpa POST order). Table
  mismatch antara `customer.table_code` server dan cache yang sama-sama
  non-empty tidak mem-POST/reload, tetapi clear cache+cart dan redirect sekali
  ke Identity dengan meja server; helper trim nilai identity. Cart memakai
  identity kanonik untuk diskon/meja/checkout, History sync cache-only sekali
  lalu `router.reload` (`orders`, `filters`, `customer`) agar order lama muncul
  tanpa order baru; public receipt tetap read-only tanpa prop `customer`/phone.
- `CartItemRow` dipakai bersama oleh halaman keranjang dan aside desktop dengan
  hierarki harga yang sama: harga efektif bold di kiri lebih dulu, meta
  `unit × N` setelahnya hanya bila qty > 1, lalu harga asli dicoret di kanan
  paling akhir bila ada diskon. Qty 1 menampilkan harga final sekali (tanpa
  duplikat `× 1`); menu non-diskon qty 1 juga tampil sekali. Jarak nama→harga
  memakai margin `.cart-item__name` 4px dan row-gap `.cart-item__pricing` 4px
  (berlaku di halaman keranjang maupun aside desktop, termasuk pada `<480px`
  setelah override `.cart-item__name { margin-bottom: 0 }` dihapus).
- Di `<480px`, `.cart-item` menjadi kartu ringkas satu baris:
  `grid-template-columns: 42px minmax(0, 1fr) auto`, padding
  `var(--space-2) var(--space-3)` (vertikal 8px / horizontal 12px), gap
  8px/10px, thumbnail 42px, dan stepper dengan tombol 36px di kolom 3 lewat
  `.cart-item__actions { display: contents; }`. Kartu diskon qty=2 tetap
  kompak sekitar **95.84px** (≤100px pada test Playwright) dengan jarak 4px
  nama→harga; tidak ada overflow horizontal pada 320/360/390px. Aturan kartu
  mobile lama sudah dihapus; override aside desktop tidak berubah. Cart bar
  tidak menampilkan badge jumlah terduplikasi.
- Penambahan item di kartu menu tidak menggeser tinggi kartu/baris: pada
  `(pointer: coarse)`, `.menu-card__stepper .ds-stepper { padding-block: 0; }`
  membuat stepper 44px sama dengan tombol `+ Tambah`/`Habis` 44px (fine pointer
  36px cocok dengan tombol `sm`). `.menu-page__group-head` tetap dirender dengan
  tinggi minimum tetap; label saat loading/kosong memakai `\u00A0` dan
  `aria-hidden` agar aside desktop tidak bergetar vertikal.
- Nomor meja di hero menu memakai `table` dari server atau fallback sesi; segmen
  `• Meja ...` disembunyikan bila nomor tidak diketahui (tanpa placeholder tanda
  hubung).
- Header Riwayat dan Tentang disejajarkan: padding atas Riwayat memakai
  `--space-5` (20px) dan gutter About pada ≥768px disamakan dengan History lewat
  `--shell-gutter-lg` di `responsive.css` (dipindah dari `identity.css` di
  `0afef8de` dengan computed layout sama).
- Halaman pesanan/struk terpadu `/pesanan/{order}`: tampilan publik read-only
  tanpa tautan kembali, aksi pemilik, polling, atau navigasi pelanggan; satu-
  satunya aksi opsional di publik adalah tombol share WhatsApp (`wa.me`) bila
  `whatsappShareEnabled=true` dan `cafe.whatsapp_number` diatur. Pemilik
  memakai banner `.receipt-status` dan navigasi/aksi bottom-only di
  `.receipt-page__actions` (tanpa `.receipt-page__top`/`.receipt-page__back`):
  awaiting primary **Kembali ke Riwayat**, rejected
  proof-enabled primary **Upload Ulang Bukti** + secondary **Kembali ke
  Riwayat**, `completed` primary **Pesan Lagi** + secondary **Kembali ke
  Riwayat**, `cancelled` **Kembali ke Riwayat**, accepted
  `pending`/`processing`/`unpaid`/default **Lihat Riwayat**; unggah bukti
  opsional/unggah ulang hanya bila `qrisProofEnabled=true`; rejected fallback
  **Kembali ke Riwayat** dengan deskripsi `Hubungi kasir untuk bantuan lebih
  lanjut.` bila flag false; polling 15 detik hanya pada status aktif
  non-rejected. Baris **Status** struk selalu ada; banner menunggu/polling
  tidak tampil pada `completed`/`cancelled` (cancelled tanpa banner "Pesanan
  Dibatalkan", hanya Status + notice **Alasan** opsional + **Kembali ke
  Riwayat** pemilik); footer struk (`receipt_footer`, dua baris footer,
  `.receipt__foot*`, `.receipt__code`, `.receipt__footer-text`) sudah dihapus
  dan catatan luar "Struk digital ini dapat dibuka kapan saja melalui tautan
  yang sama." tetap ada. `.receipt-row`/`.receipt-payment` memakai padding 5px,
  nilai `No. Pesanan` sama besar dengan nilai metadata lain, dan bagian
  WhatsApp hanya dirender bila `whatsappShareEnabled` true **dan**
  `cafe.whatsapp_number` diatur.
- Riwayat memakai filter status server-side (`all|pending|processing|completed`,
  `pending` = `submitted`+`pending`, draft dikecualikan, 10 baris/halaman) via
  `FilterChips`; tautan **Detail** membuka `/pesanan/{public_id}` di tab yang
  sama (tanpa modal); `Pagination` memakai kelas DS `.ds-pagination*` netral
  dengan query string dipertahankan (tanpa `cashier-pagination` di nav).
- Top nav ≥768px: `.top-nav__link` nonaktif berbentuk tombol (`--surface-glass`,
  border `--border-subtle`, `--radius-lg`, `--shadow-sm`); aktif memakai
  `--surface-inverse`/`--text-inverse`; pada `(pointer: coarse)` minimal 44px.
- Aturan `.cart-item*` kasir di `features/cashier/pos.css` dan `responsive.css`
  di-scope di bawah `.cashier-shell` (`1942e41b`) sehingga tidak meng-override
  `.cart-item*` pelanggan di layer customer.

---

## 5. Latar belakang motif

**Aset:** `public/images/wallpaper-botanical.svg` (1024×1024, vektor) dengan
turunannya `wallpaper-botanical.avif` dan `wallpaper-botanical.webp`.

- Palette diambil dari PNG watercolor lama yang ivory/greige, **tanpa oranye**:
  `#F8F4EA` (kertas), `#EAE0D2`/`#DFD4C4` (leaves), `#B9BDAD` (sage), dan
  `#8B7F6D` (garis tinta).
- Motif adalah tangkai dan daun watercolor, bukan bunga lima kelopak/oranye versi
  sebelumnya. Butir kertas dibuat dengan `feTurbulence` `stitchTiles="stitch"`.
- Seamless dicapai dengan mendefinisikan satu komposisi di dalam `<defs>`, lalu
  merendernya hanya lewat 9 `<use>` (`x/y = -1024, 0, 1024`). Render langsung
  tambahan di luar `<use>` akan memutus periodisitas dan memunculkan garis
  sambungan. Bagian yang melewati tepi ubin muncul lagi di tepi seberang.
- Dipasang di `.app-shell__backdrop` sebagai elemen `absolute inset: 0`
  (`background-attachment` tetap `scroll`; tidak ada `fixed`) agar aman di
  iOS/Safari.
- Ukuran terkendali per breakpoint: 360px (base), 420px (≥480), 480px (≥768),
  560px (≥1024), dengan `background-repeat: repeat` dan
  `background-size: var(--backdrop-size) var(--backdrop-size)`.
- Overlay hanya wash 8–12% (`--backdrop-overlay`: 0.12 → 0.08 → 0.12), sehingga
  motif tetap terlihat dan kontras teks dijaga oleh kartu/permukaan, bukan oleh
  overlay yang menutupi motif.
- Format modern dipilih lewat `image-set()`: AVIF → WebP → SVG. SVG tetap menjadi
  fallback vektor bila AVIF/WebP tidak didukung. Total aset < 150 KB.
- Fallback desain: bila design gate V0 menolak fidelity ubin, pakai PNG lama
  `wallpaper-identitas.png` dari riwayat git sebagai cover sekali-pakai (bukan
  diulang) di layar ≤430px; jangan memakai raster full-page di desktop.

### Gerbang desain T18 (terukur)

| Pemeriksaan | Ambang | Hasil |
|---|---|---|
| Sambungan 2×2 @560px dan 4×4 @2x | tidak ada garis; langkah tepi ≤ 2 level RGB | maks. 0.71 level RGB (setara variasi baris lokal) |
| Ukuran aset | total < 150 KB | SVG 10.7 KB + AVIF 13.0 KB + WebP 50.0 KB = 73.7 KB |
| Kontras CTA `#C4531C` + teks putih | ≥ 4.5:1 | 4.56:1 |
| Kontras harga `#B4531F` pada kartu | ≥ 4.5:1 | 5.0:1 di putih; 4.75:1 terukur pada kartu glass 0.88 |
| Kontras teks header di atas motif | ≥ 4.5:1 | greeting 4.71–5.08:1; nama/meja 5.05–9.06:1 |
| Lebar 360/430/768/1024 | tanpa scroll horizontal | `scrollWidth == innerWidth` di keempatnya |
| `background-attachment` | `scroll` | `scroll, scroll` |
| Mode gelap | tidak diklaim | aplikasi light-only (`color-scheme: light`) |

Untuk mengganti motif: ganti `--backdrop-image` dan pastikan komposisi tetap
didefinisikan di `<defs>` lalu dirender melalui 9 `<use>` agar tidak ada sambungan.

---

## 6. Status migrasi Tailwind

| Area | Status |
|---|---|
| `resources/js/Pages/Customer/**`, `resources/js/features/customer/**`, `resources/js/Pages/Receipt/**`, `resources/js/features/receipt/**` | **Pure CSS** |
| `resources/js/Layouts/CustomerLayout.tsx`, `resources/js/features/customer/components/**` | **Pure CSS** |
| `resources/js/Components/ui/ds/**` | **Pure CSS**, diekspor dari `index.ts` |
| `resources/js/Pages/Cashier/**`, `resources/js/features/cashier/**`, `resources/js/Layouts/CashierLayout.tsx`, `resources/js/Pages/Auth/Login.tsx` | **Pure CSS**, lihat [design-system-cashier.md](design-system-cashier.md) |
| Filament (`app/Filament`, `resources/css/filament/**`) | tetap Tailwind, tidak diubah |

Komponen shadcn lama sudah dihapus dari repo. Halaman login sudah pure CSS
memakai primitive `ds` dan `PasswordField`. Dependency `tailwindcss` /
`tailwind-merge` dipertahankan hanya untuk panel Filament; `resources/css/cashier.css`
adalah entry terpisah yang diimpor `CashierLayout.tsx` dan `Pages/Auth/Login.tsx`.

---

## 7. Checklist kontribusi

- [ ] Warna/spacing/radius/shadow dari token, bukan hardcoded.
- [ ] Memakai primitive yang ada; tidak membuat varian satu-off.
- [ ] Tidak ada inline style struktural (kecuali nilai dinamis seperti `width`/`transform`).
- [ ] Label/aria pada kontrol; fokus terlihat; target sentuh 44px.
- [ ] Copy Indonesia dipertahankan; identifier source berbahasa Inggris.
- [ ] Diuji 360/430/768/1024 tanpa scroll horizontal.
- [ ] `npm run build` lulus.
