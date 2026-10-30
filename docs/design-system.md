# MinePOS Design System (React / Customer Web)

Dokumen ini menjelaskan design system pure CSS untuk permukaan pelanggan (React + Inertia).
Panel admin (Filament) **tetap memakai Tailwind** dan tidak terpengaruh oleh aturan di sini.

- Token: `resources/css/system/tokens.css`
- Primitives: `resources/css/system/primitives.css`
- Layout & halaman pelanggan: `resources/css/system/customer.css`
- Komponen React: `resources/js/Components/ui/ds/`
- Latar motif: `public/images/wallpaper-customer.svg`

CSS diimpor dari `resources/js/app.jsx` setelah `app.css`. Tidak ada utility Tailwind
di komponen pelanggan.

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
| `--color-brand-500` | `#E8692A` | aksen pelanggan, badge, tautan |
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
tetapi implementasi akhir memakai palet lokal `--c-*` di `resources/css/cashier.css`
(sidebar navy, aksen biru). Lihat dokumen kasir untuk daftar lengkap.

---

## 3. Primitives

Lokasi: `resources/js/Components/ui/ds/`. Semua diekspor dari `index.js`.

| Komponen | Atribut varian | Catatan |
|---|---|---|
| `Button` | `variant`: primary, secondary, ghost, danger, accent, whatsapp · `size`: sm, md, lg · `block` | default `md` ≥44px; mendukung `as="a"` / komponen Inertia |
| `IconButton` | `variant`: default, ghost, inverse · `size`: sm, md | `label` wajib (aria-label + title) |
| `Card` | `tone`: raised, glass, inverse · `padding`: none, sm, md, lg | dasar kartu |
| `Input` | — | label, hint, error, ikon kiri, `aria-invalid`/`aria-describedby` |
| `Textarea` | — | label, hint, error |
| `Select` | — | label, hint, error, chevron CSS |
| `Badge` | `tone`: neutral, success, warning, danger, info, brand · `variant`: soft, solid | `status` memetakan status pesanan otomatis |
| `Modal` | `presentation`: dialog (default), sheet | Escape/scrim menutup, fokus awal, scroll lock, bottom sheet <480px |
| `Toast` + `ToastRegion` | `tone`: info, success, danger | `role="status"`, `aria-live="polite"` |
| `EmptyState` | — | ikon, judul, deskripsi, aksi |
| `Skeleton` | — | shimmer; berhenti saat `prefers-reduced-motion` |
| `MoneyText` | — | Rupiah id-ID via `formatRupiah` |
| `DateText` | `mode`: date, time | tanggal id-ID zona Asia/Jakarta |
| `QuantityStepper` | `size`: sm, md · `min`, `max` | `role="group"`, label per tombol |
| `Tabs` | `tone`: surface | `role="tablist"`, panah kiri/kanan/Home/End |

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
| ≥ 768px | shell 840px; halaman menu menjadi **dua kolom** (menu + aside keranjang 320px); cart bar disembunyikan; bottom nav menjadi pill mengambang; halaman baca dibatasi 640px |
| ≥ 1024px | aside 340px; grid menu minimal 180px; padding atas header lebih besar |

- Tinggi minimum memakai `100dvh`; safe-area memakai `env(safe-area-inset-*)`
  (`viewport-fit=cover` di `resources/views/app.blade.php`).
- Grid menu: `repeat(auto-fit, minmax(150px, 1fr))` (naik 160/170/180 pada breakpoint).
- Tidak ada `position: fixed` untuk konten halaman. Fixed hanya untuk bottom nav,
  cart bar (mobile), overlay modal, dan toast.
- Tidak ada `maxWidth: 430` inline; lebar diatur shell/token.
- Tidak ada scroll horizontal: diuji pada 360/430/768/1024.

### Kelas halaman utama

`menu-page`, `chips`/`chip`, `menu-grid`/`menu-card`, `cart-bar`, `cart-aside`,
`cart-page`/`cart-item`/`summary`, `history-page`/`history-card`, `identity-page`/
`identity-hero`/`identity-card`, `about-page`, `payment-page`/`method`,
`qris-page`/`qris-card`, `receipt-page`/`receipt`, `order-status`, `qris-status`.

---

## 5. Latar belakang motif

**Aset:** `public/images/wallpaper-customer.svg` (360×360, vektor, seamless).

- Merupakan interpretasi vektor dari motif floral/abstrak pada desain PNG lama:
  bunga lima kelopak, kuncup, tangkai daun, halo titik, blob organik, dan titik hujan.
- Seamless dicapai dengan mendefinisikan satu sel motif lalu menggandakannya 3×3
  (`x/y = -360, 0, 360`) di dalam SVG. Tidak ada raster PNG di latar.
- Dipasang di `.app-shell__backdrop` sebagai elemen `absolute inset: 0` (bukan
  `background-attachment: fixed`) agar tetap benar di iOS/Safari.
- Ukuran: `background-size: clamp(280px, 36vw, 420px) auto; background-repeat: repeat;`
- Overlay gradien hangat di atas motif menjaga kontras teks
  (`--backdrop-overlay`, opasitas 0.72–0.94).
- `wallpaper-floral.svg` lama tetap disimpan sebagai referensi; tidak dipakai lagi
  oleh `CustomerLayout`.

Untuk mengganti motif: ganti `--backdrop-image` dan pastikan sel baru tetap
3×3-tiled agar tidak ada sambungan.

---

## 6. Status migrasi Tailwind

| Area | Status |
|---|---|
| `resources/js/Pages/Customer/**`, `Pages/Receipt/Show.jsx` | **Pure CSS** (Wave 3b-1) |
| `resources/js/Layouts/CustomerLayout.jsx`, `Components/Customer/**` | **Pure CSS** |
| `resources/js/Components/ui/ds/**` | **Pure CSS** |
| `resources/js/Components/ui/*.jsx` (shadcn lama: button, card, badge, input, table) | masih Tailwind, hanya dipakai `Components/Shared/LoginPage.jsx` |
| `resources/js/Pages/Cashier/**`, `Components/Cashier/**`, `Layouts/CashierLayout.jsx` | **Pure CSS**, lihat [design-system-cashier.md](design-system-cashier.md) |
| Filament (`app/Filament`, `resources/css/filament/**`) | tetap Tailwind, tidak diubah |

`app.css` masih memuat `@import "tailwindcss"` dan dependency `tailwindcss` /
`tailwind-merge` sengaja belum dihapus karena Filament dan halaman login belum
dimigrasi.

---

## 7. Checklist kontribusi

- [ ] Warna/spacing/radius/shadow dari token, bukan hardcoded.
- [ ] Memakai primitive yang ada; tidak membuat varian satu-off.
- [ ] Tidak ada inline style struktural (kecuali nilai dinamis seperti `width`/`transform`).
- [ ] Label/aria pada kontrol; fokus terlihat; target sentuh 44px.
- [ ] Copy Indonesia dipertahankan; identifier source berbahasa Inggris.
- [ ] Diuji 360/430/768/1024 tanpa scroll horizontal.
- [ ] `npm run build` lulus.
