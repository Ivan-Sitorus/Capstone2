---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, DB Engineer, DevOps
consulted: Backend Lead, QA, Security
informed: Product Owner, Orchestrator
---

# Patch driver Turso di lapisan PHP dan kendali transaksi manual

> **Status update 2026-12-15.** Driver sudah di-vendor + patch (CharBox,
> predikat UTF-8, JSON decode, transaction handling, FFI autoload guard) dan
> terpasang; `tools/turso/check-install.sh` exit 0 dan G1 PASS dengan residual
> risk RK-01. Status deployment `vercel` mengikuti acceptance: **WAIVED — Hobby
> smoke only** (bukan BLOCKED). `phpunit.turso.xml` ada tetapi butuh secret
> Turso; tanpa itu bukan PASS.

## Konteks dan masalah

Profil `vercel` membutuhkan driver libSQL/Turso untuk Laravel 13. Empat
kandidat sudah disaring pada P6-02b dan diuji pada P6-02c; tidak ada kandidat
yang lolos apa adanya.

| Kandidat | Mekanisme | Hasil |
|---|---|---|
| A — `turso/libsql-laravel` 0.2.0 resmi | FFI | **Ditolak.** Masih technical preview dan membatasi `illuminate/database` ke major 11 atau 12; repo ini Laravel 13, jadi paket tidak dapat dipasang. |
| B — `tursodatabase/turso-driver-laravel` | ekstensi PHP native | **Ditolak.** Terukur: TEXT berbentuk base64 (`dGVzdDEyMw==`) terbaca 5 byte biner; `BEGIN IMMEDIATE` diabaikan; `DB::statement()` mengembalikan `false` padahal statement sukses. |
| C — fork `Ben52/libsql-laravel` | FFI | **Kandidat terpilih setelah patch.** 13 commit di atas upstream v0.2.0 dan adaptasi L13 nyata. |
| D — `mis3085/turso-laravel` v2.0.1 | HTTP | **Ditolak untuk sekarang.** Predikat `ctype_print` ASCII-only yang sama; dugaan base64 ganda pada BLOB; semantik transaksi belum terbukti dan belum terukur. |

Defect Candidate C yang terukur pada P6-02c (Windows dan WSL/Linux):

- string `"0"` dan `""` mematikan proses (`0xC0000005`, `0xC0000409` untuk
  BLOB kosong; SIGSEGV/SIGABRT di Linux) karena `CharBox` memakai `if ($str)`;
- teks non-ASCII (`café`, `日本語`, `🚀`) disimpan sebagai **BLOB** karena
  `ctype_print()` hanya ASCII, sehingga perbandingan TEXT tidak cocok;
- TEXT berbentuk JSON (`{"a":1}`, `[1,2]`, `true`) otomatis di-`json_decode`
  oleh `helpers.php::decode()`;
- TEXT yang mengandung NUL terpotong di jalur text mentah;
- transaksi selalu **DEFERRED**: `libsql_connection_transaction()` tidak punya
  parameter perilaku dan Rust hardcode `TransactionBehavior::Deferred`.

Fork C juga membawa risiko supply chain: 1 bintang, tanpa tag, tidak di
Packagist, repo personal (bukan objek fork GitHub), satu burst 6 hari lalu
diam 6 bulan, dan satu-satunya patch CharBox diambil dari URL `main` yang
mutable. Patch itu hanya memperbaiki jalur zero-length `CharBox`; ia tidak
memperbaiki non-ASCII/BLOB, JSON, NUL, atau transaksi.

Kendala Vercel juga tidak berubah: tidak ada runtime PHP resmi (`vercel-php`
archived, Container runtime masih Beta), aplikasi dirancang single-writer
(ADR 0010) sementara Vercel menjalankan banyak instance serverless, dan
bundle FFI terukur sekitar 231 MB terhadap batas 250 MB.

## Driver keputusan

- Driver harus berjalan di Laravel 13 tanpa mengubah kode aplikasi.
- Perbaikan perilaku harus berada di lapisan PHP yang kita kontrol; tidak ada
  rebuild Rust, C, atau ekstensi native.
- Transaksi tulis harus dimulai dengan `BEGIN IMMEDIATE`, bukan upgrade DEFERRED
  pada tulisan pertama.
- Patch dan dependensi harus immutable: commit yang dipin dan file patch lokal,
  bukan URL branch mutable milik pihak ketiga.
- Tidak ada klaim Vercel sampai gate driver dan konkurensi lulus.

## Opsi yang dipertimbangkan

1. **Patch library Rust/libSQL** agar menerima perilaku transaksi: ditolak;
   membutuhkan build dan rilis untuk tiga platform (Windows, Linux, macOS)
   dengan maintenance permanen.
2. **Terima DEFERRED dan andalkan serialisasi di aplikasi**: ditolak; ini
   mengubah arsitektur dan tidak memberi jaminan urutan writer atau semantik
   `SQLITE_BUSY` yang setara `BEGIN IMMEDIATE`.
3. **Pindah Vercel ke RDBMS terkelola (Neon)**: ditolak; melanggar syarat
   semua-SQLite.
4. **Biarkan Vercel belum diaktifkan (status quo)**: tidak menyelesaikan
   driver; hanya dipertahankan sebagai fallback bila gate di bawah gagal.
5. **Vendor fork + tiga patch PHP + kendali transaksi manual** (dipilih).

## Keputusan

1. **Vendor fork** `Ben52/libsql-laravel` pada commit `b787301` ke dalam repo
   (path repository, commit dipin). Tidak ada `dev-main` dari repo 1 bintang,
   tidak ada patch URL remote, dan nama paket dibedakan dari
   `turso/libsql-laravel` agar tidak bentrok dengan Packagist.
2. **Tiga patch PHP**:
   - `src/CharBox.php` pada `turso/libsql`: `if ($str)` menjadi
     `if ($str !== null)`. Patch disimpan sebagai file lokal dengan hash yang
     dipin, dan `composer-exit-on-patch-failure` wajib aktif di root project.
   - `LibsqlStatement::parameterCasting()`: ganti `!ctype_print($value)`
     dengan aturan **UTF-8 valid dan tanpa NUL berarti TEXT**; hanya string
     non-UTF-8 atau mengandung NUL yang menjadi BLOB. String kosong tetap TEXT.
   - `helpers.php::decode()`: hapus `json_decode` unconditional; string
     dikembalikan apa adanya.
3. **Kendali transaksi di lapisan PHP**: `beginTransaction()` mengirim
   `BEGIN IMMEDIATE` sebagai SQL mentah pada koneksi yang sama;
   `commit()`/`rollBack()` mengirim `COMMIT`/`ROLLBACK`; nesting tetap benar
   lewat savepoint (`SAVEPOINT`/`RELEASE`/`ROLLBACK TO`) atau penanganan
   eksplisit sudah-dalam-transaksi. `prepare()` harus memakai koneksi yang
   sama dengan transaksi aktif. Tidak ada rebuild Rust/C.
4. `DB::statement()` dan affected rows tidak dipatch karena sudah benar
   (terukur `true` dan hitungan 0/2).
5. Pada saat keputusan ditulis, tidak ada klaim Vercel atau implementasi
   driver; status implementasi 2026-12-15 ada di catatan atas.

## Konsekuensi

Positif:

- Tidak perlu membangun atau merilis ulang library Rust/native; satu jalur PHP
  berlaku untuk semua platform.
- Defect TEXT Candidate C yang terukur dapat ditutup di kode yang kita miliki.
- `BEGIN IMMEDIATE` dapat diekspresikan tanpa menunggu perubahan upstream.

Negatif/risiko:

- Kita memiliki correctness transaksi sendiri: commit, rollback, nesting,
  busy, dan interaksi dengan `LibsqlDatabase::$in_transaction`/`$tx` harus
  dibuktikan. Desain ini melewati state transaksi bawaan adapter, sehingga
  seluruh state harus dikelola PHP.
- Fork harus diverifikasi ulang terhadap setiap rilis upstream. Upstream
  dorman, tetapi PR adaptasi L13 masih terbuka dan belum dirilis.
- Patch CharBox bergantung pada `turso/libsql`; perubahan upstream dapat
  membuat patch gagal. Install harus fail closed, bukan warning.
- **Patch driver hanya menghapus satu dari tiga blocker Vercel.** Runtime PHP
  yang archived dan ketidakcocokan single-writer/multi-instance tetap ada.
- Bundle FFI sekitar 231 MB tetap marginal terhadap batas 250 MB.
- Satu abort FFI saat shutdown tercatat (tidak reproducible, 1 kejadian);
  reliabilitas FFI tetap risiko.
- P6-02c hanya menguji primitif driver, bukan boot Laravel penuh, migrasi, atau
  suite aplikasi.

**Exit criteria:** matriks 8 kontrak driver dan uji konkurensi 2 worker × 100
order harus lulus sebelum Vercel boleh disebut unblocked. Status 2026-12-15:
driver sudah divalidasi (G1 PASS, residual risk RK-01); status deployment
`vercel` **WAIVED — Hobby smoke only** dan `phpunit.turso.xml` tetap butuh
secret Turso.

**Status keputusan: Accepted; driver terpasang dan tervalidasi.** Tidak ada
klaim Vercel production-ready.

## Konfirmasi

Verifikasi dokumen:

```bash
bash tools/check-docs.sh
```

Gate driver dan konkurensi sudah dijalankan setelah ADR ini (G1 PASS; lihat
catatan status dan `docs/acceptance.md`); verifikasi install: `bash
tools/turso/check-install.sh`. Bukti yang sudah ada:

- `.omo/evidence/P6-02b/comparison.md` — perbandingan kandidat dan analisis
  supply chain.
- `.omo/evidence/P6-02c/stage2-results.md` — hasil runtime Candidate C,
  termasuk crash `"0"`/`""`, non-ASCII BLOB, JSON, NUL, dan transaksi DEFERRED.
- `.omo/evidence/adr-turso/summary.md` — bukti task ADR ini.

Tidak ada direktori `.omo/evidence/P6-02d/` saat ADR ini ditulis, sehingga
tidak ada evidence tambahan dari stage tersebut. Detail status deployment ada
di [`docs/deployment/vercel.md`](../deployment/vercel.md).
