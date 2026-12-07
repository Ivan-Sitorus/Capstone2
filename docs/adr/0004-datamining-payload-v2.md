---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, Data Mining, Backend Lead
consulted: Frontend Lead, QA, Security
informed: Product Owner
---

# Payload data mining v2 yang data-only

## Konteks dan masalah

Data mining menghasilkan analisis penjualan, prediksi, asosiasi menu, dan
ringkasan bahan baku. Payload lama menyimpan bentuk yang tidak seragam,
termasuk chart sebagai gambar atau struktur yang tidak dapat divalidasi.
Payload besar (pernah mencapai belasan MB) tidak layak dikirim ke tablet dan
sulit dirender konsisten oleh widget Filament.

Python juga harus tetap **stateless**: layanan mining tidak membuka koneksi
database aplikasi dan tidak menulis tabel aplikasi.

## Driver keputusan

- Chart harus dapat dirender ulang oleh widget tanpa file gambar.
- Payload harus memiliki skema yang dapat divalidasi dan diuji.
- Ukuran payload harus dibatasi agar aman untuk web dan snapshot Android.
- Tidak boleh ada fallback diam-diam ke bentuk lama.
- Python tidak boleh bergantung pada dialek database atau kredensial database.

## Opsi yang dipertimbangkan

1. **Payload bebas + chart PNG/SVG/base64**: ditolak karena tidak data-only,
   besar, tidak dapat diuji sebagai kontrak, dan menyulitkan render ulang.
2. **Payload v1 dipertahankan dengan fallback ganda**: ditolak karena
   menambah cabang permanen dan menyembunyikan data yang tidak valid.
3. **Payload v2 data-only** (dipilih): `summary`, `tables`, `charts` spec,
   `warnings`; hanya versi 2 yang didukung.

## Keputusan

- `payload_schema_version` bernilai integer **2** dan merupakan satu-satunya
  versi yang didukung. Payload v1/legacy dianggap tidak dapat dibaca; tidak
  ada fallback, purge, atau backfill otomatis.
- Bentuk kanonis: `summary` (key skalar kanonis + `horizon_days`),
  `tables` (row-set bernama), `charts` (spec `type`/`labels`/`datasets`/
  `options`), dan `warnings`.
- Chart adalah **spec JSON data-only**. Tidak ada PNG, SVG, base64, path file,
  atau disk `datamining` di payload.
- Batas: summary + tables + charts < 256 KB; satu baris payload < 1 MiB; 500
  baris per tabel; 100 rules; 365 titik per seri; 20 series per chart;
  `all_items` 44 subplot dipecah menjadi chart <=20 series.
- Laravel mengirim dataset bounded ke FastAPI. FastAPI tidak membuka database,
  tidak menulis tabel aplikasi, dan tidak memakai adapter Turso.
- Retensi run: 90 hari atau 3 run terbaru per tipe; `datamining:prune` hanya
  menghapus baris `datamining_runs`, bukan file gambar.
- Android hanya boleh membaca snapshot kecil `summary`/`tables`; tidak ada
  chart spec, gambar, atau tombol run.

## Konsekuensi

Positif:

- Payload dapat divalidasi, dinormalisasi, dan diuji sebagai kontrak.
- Widget Filament merender data, bukan memuat file gambar.
- Ukuran payload terkendali untuk web dan tablet.

Negatif/risiko:

- Semua payload lama harus dianggap tidak valid; database dev perlu reset.
- Perubahan bentuk payload memerlukan versi baru, bukan tambahan opsional
  diam-diam.
- Batas ukuran dapat memotong hasil analisis; UI harus menampilkan warning.
- FastAPI tetap harus dijaga stateless; menambah koneksi database melanggar
  keputusan ini.

## Konfirmasi

```bash
php artisan test --filter=Datamining
PYTHONPATH=datamining/src:. python -m pytest datamining -q
php artisan datamining:prune --dry-run
```

Test kontrak ada di `tests/Feature/Datamining/DataminingPayloadTest.php`,
`tests/Feature/Datamining/PayloadParserTest.php`, dan test parity Python.
Detail ada di [`docs/architecture/backend.md`](../architecture/backend.md) dan
[`docs/deployment/datamining-api-security.md`](../deployment/datamining-api-security.md).
