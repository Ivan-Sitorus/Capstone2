# MinePOS Design System: Kasir (Pure CSS)

Dokumen ini menjelaskan design system pure CSS untuk permukaan kasir (React + Inertia).
Pasangannya adalah `docs/design-system.md` (pelanggan). Keduanya memakai file token
yang sama, tetapi kelas, palet aksen, dan layout-nya berbeda.

Ringkas: halaman kasir dan login kasir **tidak memakai Tailwind**. Semua gaya berasal dari
`resources/css/cashier.css` (entry yang mengimpor modul `resources/css/features/cashier/*.css`),
plus token global di `resources/css/system/tokens.css`. Panel admin (Filament) tetap memakai
Tailwind dan tidak mengikuti aturan di sini.

## 1. Peta file

| Berkas | Isi |
|---|---|
| `resources/css/cashier.css` | Entry 21 baris: deklarasi layer dan impor modul `features/cashier/*.css` |
| `resources/css/features/cashier/*.css` | Modul foundation, login, controls, chrome, orders, order-actions, receivables, order-detail, pos, pos-checkout, responsive (responsif paling akhir) |
| `resources/js/Layouts/CashierLayout.tsx` | Shell React: sidebar desktop, drawer mobile, toast, impor `cashier.css` |
| `resources/js/features/cashier/pages/**` (`resources/js/Pages/Cashier/**` re-export) | 8 halaman: Dashboard, CreateOrder (POS), ActiveOrders, OrderHistory, Order/Show, Profile, About, Receivables/Index |
| `resources/js/features/cashier/components/**` | 7 komponen: CartItem, LiveClock, MenuGridItem, OrderCard, OrderStatusText, StatBar, WhatsAppShareModal |
| `resources/css/system/tokens.css` | Token global: spacing, radius, shadow, tipografi, z-index, motion |

CSS kasir **tidak** diimpor dari `resources/css/index.css`. `resources/js/Layouts/CashierLayout.tsx`
dan `resources/js/Pages/Auth/Login.tsx` mengimpor `resources/css/cashier.css`; aturan login
di-scope ke `.app-shell[data-interface='cashier']` di `resources/css/features/cashier/login.css`
sehingga tema pelanggan tidak berubah.

## 2. Prinsip

1. **Token-first.** Warna, spacing, radius, shadow, dan tipografi memakai variabel.
   Untuk kasir ada dua lapis: token global `--space-*`, `--radius-*`, `--text-*`,
   `--weight-*`, dan palet lokal `--c-*` yang didefinisikan di `:root` pada modul
   `features/cashier/foundation.css` (diimpor `cashier.css`).
2. **Pure CSS.** Kelas BEM (`.order-card__total`, `.pos__cart`) dan atribut varian
   (`data-active`, `data-collapsed`, `data-tone`, `data-size`, `data-variant`).
   Tanpa utility Tailwind, tanpa CSS-in-JS.
3. **Desktop-first.** Berbeda dari pelanggan yang mobile-first, kasir adalah layar
   kerja desktop. Gaya dasar untuk layar lebar, lalu penyesuaian memakai
   `max-width` (1200, 1024, 900, 768, 560).
4. **Sentuh dan papan ketik sama-sama benar.** Target sentuh 44px
   (`--c-tap`), fokus terlihat (`--c-focus-ring`), Escape menutup modal dan drawer.
5. **Identitas dipertahankan.** Sidebar navy, aksen biru `#3B6FD4`, kartu putih
   rounded, dan tipografi Inter / system stack.

## 3. Token

### Palet lokal (`--c-*`)

| Token | Nilai | Pemakaian |
|---|---|---|
| `--c-navy` | `#1a2332` | latar sidebar |
| `--c-navy-deep` | `#0f1621` | area logo |
| `--c-blue` | `#3b6fd4` | tombol utama, tautan, harga |
| `--c-blue-hover` / `--c-blue-active` | `#3260bd` / `#2a53a3` | state tombol |
| `--c-bg` | `#f8fafc` | latar halaman |
| `--c-surface` / `--c-surface-sunken` | `#ffffff` / `#f1f5f9` | kartu, area tenggelam |
| `--c-border` / `--c-border-cool` / `--c-border-strong` | `#e9ecef` / `#e2e8f0` / `#cbd5e1` | garis |
| `--c-text` / `--c-text-strong` | `#1a1a2e` / `#0f172a` | teks utama |
| `--c-text-secondary` / `--c-text-muted` / `--c-text-subtle` | `#475569` / `#64748b` / `#94a3b8` | teks turunan |
| `--c-success*` | `#15803d` dan turunannya | status selesai / lunas |
| `--c-warning*`, `--c-gold*` | `#b45309`, `#d4a64a` | status menunggu, aksen emas |
| `--c-danger*` | `#dc2626` dan turunannya | tolak, batal, hapus |

Token bentuk dan efek:

- `--c-radius-card` = `--radius-lg` (12px), `--c-radius-panel` = `--radius-2xl` (20px),
  `--c-radius-control` = `--radius-sm` (8px). Tidak ada angka radius lepas di komponen.
- `--c-shadow-card`, `--c-shadow-control`, `--c-shadow-pop` untuk elevasi.
- `--c-focus-ring` = `0 0 0 3px rgba(59, 111, 212, 0.32)`.
- `--c-tap` = 44px, dipakai juga oleh `@media (pointer: coarse)`.

Token global yang dipakai langsung: `--space-1` sampai `--space-8`, `--text-2xs`
sampai `--text-3xl`, `--weight-regular|medium|semibold|bold`, `--duration-base`,
`--ease-out`, `--safe-bottom`, `--font-sans`.

## 4. Layout dan shell

Struktur di `CashierLayout.tsx`:

```
.cashier-shell
├── aside.cashier-sidebar            (desktop, bisa collapse 260px -> 84px)
│   ├── .cashier-brand
│   ├── nav.cashier-nav > .cashier-nav__link[data-active]
│   └── .cashier-sidebar__footer > .cashier-logout
├── main.cashier-main | .cashier-main--plain
│   └── .cashier-panel               (hanya mode non-fullscreen)
└── .cashier-toast[data-tone]        (flash 3 detik)
```

- Lebar sidebar dikirim sebagai CSS variable inline
  `--cashier-sidebar-width` (260 atau 84). Ini satu-satunya inline style struktural
  yang diizinkan karena nilainya dinamis dari state.
- Status collapse disimpan di `localStorage` dengan kunci
  `cashier-sidebar-collapsed`.
- Halaman POS memakai `fullscreen`; halaman lain memakai `cashier-main--plain`
  plus `.cashier-panel`.
- Mode mobile (di bawah 768px) memakai `Drawer` dari `@base-ui/react`:
  `.cashier-hamburger`, `.cashier-drawer-backdrop`, `.cashier-drawer-nav-viewport`,
  `.cashier-drawer-nav-popup` (280px, maksimum 86vw), isi sidebar yang sama
  dengan desktop. Daftar menu tidak diduplikasi.
- Bottom sheet keranjang: `.cashier-sheet-viewport`, `.cashier-sheet-popup`
  (lebar maksimum 560px, tinggi 90dvh, snap point Base UI), `.cashier-sheet-content`.
- Overlay memakai `--drawer-swipe-progress`, `--drawer-swipe-movement-x/y`, dan
  `--drawer-snap-point-offset` dari Base UI. Jangan mengganti nama variabel itu.

## 5. Kelas per area

| Area | Kelas utama |
|---|---|
| Shell & navigasi | `cashier-shell`, `cashier-sidebar`, `cashier-brand`, `cashier-nav`, `cashier-nav__link`, `cashier-nav__badge`, `cashier-logout`, `cashier-hamburger`, `cashier-main`, `cashier-panel` |
| Halaman umum | `cashier-page`, `cashier-page__card`, `cashier-page__header`, `cashier-page__title`, `cashier-page__subtitle`, `cashier-section-head`, `cashier-section-title` |
| Tombol & kontrol | `cashier-btn` (`data-variant`: default, secondary, ghost, danger, success; `data-size`: default, sm, lg), `cashier-icon-btn`, `cashier-input`, `cashier-input-wrap`, `cashier-select`, `cashier-textarea`, `cashier-tab` |
| Tabel | `cashier-table`, `cashier-table-wrap`, `items-table`, `history-table` |
| Modal & umpan balik | `cashier-modal`, `cashier-modal__dialog`, `cashier-toast`, `cashier-sr-only`, `cashier-error` |
| Dashboard | `cashier-dash__header`, `cashier-dash__actions`, `cashier-clock`, `stat-bar`, `stat-card` |
| POS / pesanan baru | `pos`, `pos__menu-panel`, `pos__toolbar`, `pos__search`, `pos__chip`, `menu-tile`, `pos__cart`, `pos__cart-list`, `pos__summary`, `.cashier-shell .cart-item`, `.cashier-shell .cart-item__qty-btn` |
| Pesanan aktif | `active-orders__grid`, `active-orders__empty`, `order-card` dan seluruh `order-card__*` (`__code`, `__method`, `__items`, `__total`, `__actions`, `__pay-popover`) |
| Detail pesanan | `order-show__header`, `order-show__grid`, `order-show__items-col`, `order-show__info-col`, `order-show__qris-banner`, `order-show__qris-actions`, `pay-modal`, `cancel-modal` |
| Riwayat | `history__toolbar`, `history__field`, `history__title`, wrapper `cashier-pagination` (`__info`, `__actions`, `__link`; hanya OrderHistory) |
| Piutang | `rec__labels`, `rec__scroll`, `rec__summary`, `rec__details`, `rec__page-btn`, `rec-pay__actions` |
| Profil & tentang | `profile__grid`, `profile__card`, `profile__identity`, `profile__logout`, `profile__info`, `info-card`, `info-row` |
| WhatsApp share | `wa-share` (modal memakai primitive `Modal`) |

## 6. Primitives yang dipakai ulang

Kasir hampir seluruhnya memakai kelas CSS sendiri, bukan komponen React bersama.
Di halaman kasir, primitive/komponen bersama yang diimpor adalah:

| Primitive | Dipakai di | Catatan |
|---|---|---|
| `Modal` (`resources/js/Components/ui/ds/Modal.tsx`) | `resources/js/features/cashier/components/WhatsAppShareModal.tsx` | presentasi dialog, Escape dan scrim menutup, fokus awal |
| `Pagination` (`resources/js/Components/Common/Pagination.tsx`) | `ActiveOrders.tsx`, `Receivables/Index.tsx` | merender kelas DS netral `.ds-pagination*` dari `primitives.css` langsung tanpa `cashier-pagination`; nav dikelompokkan ke kiri tanpa `justify-content: space-between` warisan. `OrderHistory.tsx` tetap memakai wrapper `.cashier-pagination` + kontrol prev/next kustom `.cashier-pagination__info`/`__actions`/`__link`; wrapper ini satu-satunya pengguna CSS `.cashier-pagination`. `Pagination.test` menguji kelas caller arbitrer `custom-pagination`; tidak ada inline style atau impor tema biru di komponen `Pagination` |

Komponen shadcn lama (`button.jsx`, `card.jsx`, `badge.jsx`, `input.jsx`, `table.jsx`)
**sudah dihapus** dari repo. `resources/js/Components/Shared/LoginPage.tsx` memakai primitive
`resources/js/Components/ui/ds` (`Card`, `Input`, `Button`, `PageTitle`, `Subtitle`) dan
`PasswordField`, jadi login kasir pure CSS dan tidak memakai Tailwind. Tema login kasir
berada di `resources/css/features/cashier/login.css` dengan scope
`.app-shell[data-interface='cashier']` dan tanpa backdrop botani pelanggan.

Aturan: kalau butuh tombol, kartu, input, atau badge di halaman kasir, pakai kelas
`cashier-*` yang sudah ada. Jangan mengimpor komponen shadcn ke halaman kasir, dan
jangan menambah utility Tailwind.

Selector `.cart-item*` kasir di `resources/css/features/cashier/pos.css` dan
`responsive.css` di-scope di bawah `.cashier-shell` (`1942e41b`) karena nama
kelasnya sama dengan komponen keranjang pelanggan; aturan keranjang kasir baru
wajib mempertahankan scope tersebut agar tidak meng-override `.cart-item*`
pelanggan. `PasswordField` bersama memakai `.password-field*` dengan tombol
44px dan hover surface inset; ikon reveal native Edge disembunyikan di
`primitives.css`.

## 7. Breakpoint dan perilaku responsif

Semua media query di `cashier.css` memakai `max-width`, kecuali dua tambahan di
bawahnya. Tidak ada `min-width`.

| Batas | Perilaku |
|---|---|
| `<= 1200px` | grid pesanan aktif 2 kolom; lebar keranjang POS 320px |
| `<= 1024px` | padding halaman dan panel 20px; keranjang 300px (72px saat collapsed); profil dan detail pesanan menumpuk satu kolom; banner QRIS menumpuk |
| `<= 900px` | grid pesanan aktif 1 kolom; stat bar 3 kolom; tabel piutang berubah jadi kartu (label disembunyikan, ringkasan muncul); modal QRIS menumpuk |
| `<= 768px` | padding 16px plus `padding-top: 68px` untuk hamburger; stat bar 1 kolom; modal jadi bottom sheet penuh; toast full-width; judul 22px |
| `<= 560px` | footer dan aksi kartu menumpuk; tombol jadi full width |
| `pointer: coarse` | semua kontrol utama minimal 44px (`--c-tap`) |
| `prefers-reduced-motion: reduce` | durasi transisi dan animasi dipangkas jadi 0.01ms |

Batas JavaScript ada di `resources/js/Hooks/useMediaQuery.ts`:
`MOBILE_BREAKPOINT_QUERY = '(max-width: 767px)'`. Nilai ini menentukan kapan sidebar
diganti drawer dan kapan bottom sheet aktif. Catatan: CSS memakai `max-width: 768px`
sementara JS memakai 767px, sehingga pada lebar tepat 768px JS memilih desktop
tetapi CSS sudah menerapkan penyesuaian ponsel. Perbedaan satu piksel ini diketahui
dan tidak diubah di dokumen ini.

Tidak ada lebar halaman yang dipatok inline. Lebar sidebar memakai variable, lebar
sheet memakai `max-width`. Uji tanpa scroll horizontal pada 360, 430, 768, 1024,
dan 1440.

## 8. Status migrasi Tailwind

Diperiksa ulang 2026-12-15 pada berkas kasir (8 halaman, 7 komponen, 1 layout):

| Area | Status |
|---|---|
| `resources/js/features/cashier/pages/**` (`Pages/Cashier/**` re-export) | **Pure CSS**, 0 kemunculan kelas Tailwind |
| `resources/js/features/cashier/components/**` | **Pure CSS**, 0 kemunculan kelas Tailwind |
| `resources/js/Layouts/CashierLayout.tsx` | **Pure CSS**, 0 kemunculan kelas Tailwind |
| `resources/js/Components/ui/ds/**` | Pure CSS, dipakai pelanggan dan satu modal kasir |
| `resources/js/Pages/Auth/Login.tsx`, `resources/js/Components/Shared/LoginPage.tsx`, `PasswordField.tsx` | **Pure CSS** (tema kasir scoped), 0 kemunculan kelas Tailwind |
| `app/Filament`, `resources/css/filament/**` | tetap Tailwind, di luar lingkup |

Semua nilai kelas yang ditemukan berbentuk BEM proyek (`cashier-*`, `pos__*`,
`order-card__*`, `rec__*`, `items-table*`, `stat-*`) atau modifier (`--mobile`).
Tidak ada pola utility seperti `flex`, `p-4`, `text-sm`, `md:`, atau `bg-white`.

### Cacat yang diketahui

`resources/js/features/cashier/pages/Order/Show.tsx:195` memakai
`data-variant="danger-outline"` pada tombol "Tolak", tetapi modul CSS kasir
tidak punya selector untuk varian itu. Tombol tersebut tampil dengan gaya
default (biru primary), bukan garis merah. Perbaikan menyentuh CSS dan
komponen, jadi dicatat di sini dulu. Varian yang benar-benar punya selector
hanya `secondary`, `ghost`, `danger`, dan `success`, sisanya default.

`resources/css/filament/admin/theme.css` adalah satu-satunya entry aktif yang masih memakai
Tailwind (panel Filament). Halaman login sudah pure CSS sejak migrasi ke primitive `ds`.
Dependency `tailwindcss` dan `tailwind-merge` dipertahankan hanya untuk kebutuhan panel admin.

## 9. Checklist kontribusi

- [ ] Warna, spacing, radius, dan shadow dari `--c-*` atau token global, bukan angka lepas.
- [ ] Kelas baru mengikuti BEM dan prefix area (`cashier-`, `pos__`, `order-card__`, `rec__`).
- [ ] Varian lewat `data-*`, bukan kelas modifier baru atau override inline.
- [ ] Inline style hanya untuk nilai dinamis (contoh `--cashier-sidebar-width`).
- [ ] Tidak menambah utility Tailwind atau komponen shadcn ke halaman kasir.
- [ ] Target sentuh 44px, fokus terlihat, label dan `aria-*` pada kontrol ikon.
- [ ] Copy Indonesia dipertahankan; nama identifier source berbahasa Inggris.
- [ ] Diuji pada 360, 430, 768, 1024, dan 1440 tanpa scroll horizontal.
- [ ] Drawer dan sheet diuji dengan papan ketik (Escape) dan `prefers-reduced-motion`.
- [ ] `npm run build` lulus.

## 10. Verifikasi cepat

```bash
# Tidak ada utility Tailwind di lingkup kasir
grep -rInE 'className="[^"]*\b(flex|grid|p-[0-9]|px-|py-|text-(xs|sm|lg)|bg-(white|gray|blue))\b' \
    resources/js/features/cashier/pages resources/js/features/cashier/components \
    resources/js/Layouts/CashierLayout.tsx

# Build aset
npm run build
```
