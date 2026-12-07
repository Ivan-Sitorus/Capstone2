---
status: accepted
date: 2026-12-08
decision-makers: Frontend Lead, Tech Lead
consulted: Backend Lead, QA
informed: Product Owner
---

# TypeScript strict untuk seluruh frontend

## Konteks dan masalah

Frontend dimulai sebagai kode JavaScript/JSX tanpa pemeriksaan tipe. Pada
awal modernisasi terdapat 105 file `.js`/`.jsx` dan 0 file TypeScript. Tanpa
tipe, kontrak props Inertia, bentuk payload, dan route helper mudah berubah
tanpa terdeteksi sampai runtime. Migrasi setengah jalan (campuran JS/TS)
memperpanjang mode transisi dan membuat gate tidak bermakna.

## Driver keputusan

- Kontrak props Inertia, model, dan payload mining harus eksplisit.
- Build harus gagal pada error tipe, bukan hanya saat runtime.
- Tidak boleh ada file `.js`/`.jsx` baru setelah cutover.
- Migrasi harus dapat direview per direktori, bukan satu rename raksasa.
- Design system dan fitur harus berbagi tipe dasar, bukan `any` lokal.

## Opsi yang dipertimbangkan

1. **Tetap JavaScript/JSX**: ditolak karena tidak ada jaminan kontrak dan
   refactor berisiko.
2. **TypeScript dengan `allowJs` permanen**: ditolak karena file baru bisa
   terus ditambahkan sebagai JS dan gate strict tidak berlaku penuh.
3. **TypeScript strict big-bang per direktori, lalu `allowJs: false`**
   (dipilih).

## Keputusan

- `tsconfig.json` memakai `strict: true`, `noEmit: true`, `allowJs: false`,
  `noUncheckedIndexedAccess`, `noImplicitOverride`, dan
  `verbatimModuleSyntax`.
- Seluruh `resources/js` adalah `.ts`/`.tsx`; tidak ada `.js`/`.jsx` di
  aplikasi. Saat ADR ini dibuat terdapat 108 file TypeScript dan 0 file
  JavaScript.
- Tipe domain tinggal di `resources/js/types`; tipe fitur tinggal di
  `features/*/types.ts`. Halaman tidak menduplikasi bentuk props.
- `npm run typecheck` wajib lulus. ESLint dan Prettier juga berjalan pada
  `.ts`/`.tsx`.
- Alias `@/` harus konsisten dengan `tsconfig.json`, Vite, dan Vitest.
- `any` eksplisit dan `@ts-ignore` tidak dipakai; bila terpaksa, harus ada
  alasan tertulis dan issue, bukan diam-diam.

## Konsekuensi

Positif:

- Perubahan props Inertia dan payload terdeteksi saat build.
- Refactor komponen lebih aman dan dapat diuji dengan Vitest/RTL.
- Satu bahasa untuk komponen, hooks, store, dan helper.

Negatif/risiko:

- Data dari server tetap harus divalidasi runtime; tipe tidak menjamin payload
  benar.
- Perubahan tipe bersama dapat memaksa update banyak file sekaligus.
- File deklarasi Ziggy/Inertia harus dipelihara saat upgrade paket.

## Konfirmasi

```bash
npm run typecheck
npm run lint
npm run build
```

Detail struktur dan aturan ada di
[`docs/architecture/frontend.md`](../architecture/frontend.md).
