---
status: accepted
date: 2026-12-08
decision-makers: Frontend Lead, Tech Lead
consulted: Product Owner, QA
informed: Backend Lead
---

# CSS native dan design token, Tailwind hanya Filament

## Konteks dan masalah

Aplikasi memiliki dua permukaan styling yang berbeda:

- Halaman React (kasir, pelanggan, struk, error) membutuhkan token warna,
  tipografi, spasi, dan komponen yang konsisten dengan brand cafe.
- Panel Filament memakai ekosistem Tailwind dan komponen Livewire sendiri.

Mencampur framework CSS di halaman React membuat cascade sulit diprediksi,
token ganda, dan bundle membesar. Menulis ulang Filament ke CSS native juga
tidak sepadan dengan risikonya.

## Driver keputusan

- Satu sumber token untuk warna, tipografi, radius, dan spacing.
- Halaman kasir/pelanggan tidak boleh bergantung pada Tailwind.
- Filament tetap memakai Tailwind agar upgrade panel tidak terhambat.
- CSS harus dapat di-lint, dipecah per fitur, dan diuji visual.
- Tidak ada style duplikat antara `theme.js` lama dan token CSS.

## Opsi yang dipertimbangkan

1. **Tailwind untuk semua permukaan**: ditolak karena halaman React sudah
   memakai komponen `.ds-*` dan token; menambah Tailwind memperbesar
   permukaan utility yang tidak konsisten.
2. **CSS-in-JS atau CSS Modules untuk semua**: ditolak karena menambah runtime
   styling dan tidak sesuai struktur CSS native yang sudah ada.
3. **CSS native + design token untuk React; Tailwind hanya Filament**
   (dipilih).

## Keputusan

- `resources/css/index.css` mendeklarasikan urutan layer eksplisit:
  `tokens`, `base`, `primitives`, `layout`, `components`, `utilities`.
- Token tinggal di `resources/css/system/tokens.css`. File system lain hanya
  memakai variabel token, bukan nilai warna/ukuran mentah.
- Komponen React memakai kelas `.ds-*` dan primitives di
  `resources/js/Components/ui/ds`. Style terstruktur tidak ditulis inline;
  inline style hanya untuk nilai dinamis (mis. posisi/lebar viewport).
- CSS fitur dipecah di `resources/css/features/cashier` dan
  `resources/css/features/customer`.
- Tailwind hanya dipakai oleh theme Filament di
  `resources/css/filament/admin/theme.css`; plugin Tailwind di Vite tidak
  dipakai untuk halaman React.
- `theme.js` lama tidak menjadi sumber token; token CSS adalah sumber tunggal.

## Konsekuensi

Positif:

- Perubahan brand cukup di token.
- Halaman React tidak terikat pada utility Tailwind.
- Style dapat di-lint dengan Stylelint dan diuji visual dengan Playwright.

Negatif/risiko:

- Developer harus memahami layer cascade dan token.
- Komponen Filament dan React tetap memiliki dua sistem styling; konsistensi
  brand harus dijaga manual.
- Visual regression memerlukan baseline yang direview; perubahan token dapat
  memicu diff luas.

## Konfirmasi

```bash
npm run stylelint
npm run build
npx playwright test tests/playwright/css-budget.spec.ts
npx playwright test tests/playwright/visual.spec.ts
```

Detail ada di [`docs/architecture/frontend.md`](../architecture/frontend.md)
dan [`docs/design-system.md`](../design-system.md).
