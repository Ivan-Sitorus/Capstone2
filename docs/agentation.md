# Agentation (dev only)

Toolbar anotasi UI untuk agent. Hanya dirender saat `import.meta.env.DEV` bernilai
true; build produksi tidak memuat paketnya (lihat `resources/js/Components/dev/AgentationToolbar.jsx`).

- Paket: `agentation@^3.1.2` (devDependency, peer React `>=18`)
- Komponen: `resources/js/Components/dev/AgentationToolbar.jsx`
- Mount: `resources/js/app.jsx`, di root render sebagai sibling `<App />`
- Endpoint: `http://localhost:4747`

## Jalankan server MCP

```bash
npx -y agentation-mcp server
```

Default port `4747`. Opsional, daftarkan ke agent (contoh Claude Code):

```bash
claude mcp add agentation -- npx -y agentation-mcp server
```

Cek koneksi server:

```bash
npx agentation-mcp doctor
```

## Verifikasi

1. Jalankan `npm run dev` dan buka aplikasi di browser (mode development).
2. Klik ikon Agentation di pojok kanan bawah, klik satu elemen, tulis catatan, lalu **Add**.
3. Minta agent memanggil `agentation_get_all_pending` — anotasi harus muncul.

Jika anotasi tidak sampai ke agent, cek:

- Server MCP benar-benar berjalan di `http://localhost:4747`.
- Prop `endpoint` ada pada `<Agentation ... />`. Tanpa itu anotasi hanya tersimpan
  di localStorage dan tidak pernah dikirim (agentation issue #173).
- Origin dev server diizinkan oleh `AGENTATION_CORS_ORIGINS` (default: origin
  `localhost`/loopback diizinkan).
- Setelah menambah dependency, jalankan `npm install` dan restart Vite. Bila muncul
  "504 Outdated Optimize Dep", restart dev server.

## Catatan produksi

`import.meta.env.DEV` diganti `false` oleh Vite saat build, sehingga cabang
`import('agentation')` dianggap dead code dan tidak di-emit ke bundle produksi.
Batasannya: jaminan ini bergantung pada build Vite (bukan pengecekan runtime), dan
belum divertifikasi dengan `npm run build` di pekerjaan ini.
