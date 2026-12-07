---
status: accepted
date: 2026-12-08
decision-makers: Product Owner, Tech Lead, Security
consulted: Backend Lead, DevOps, DB Engineer
informed: Orchestrator
---

# Kebijakan retensi data dan pruning

## Konteks dan masalah

Data MinePOS terdiri dari data bisnis/finansial yang harus dipertahankan,
data operasional yang boleh dipangkas, dan PII pelanggan yang harus dibatasi
umur simpannya. Tanpa kebijakan retensi, database SQLite akan tumbuh tanpa
batas dan backup menjadi semakin mahal. Tanpa aturan pruning yang tegas,
data audit atau bukti pembayaran dapat terhapus secara tidak sengaja.

Retensi juga berkaitan dengan keputusan PII Q11 yang belum final. Sampai
keputusan itu diambil, masking nama/telepon pelanggan tidak boleh diklaim
sudah berjalan.

## Driver keputusan

- Data bisnis/finansial tidak boleh dihapus oleh pruning operasional.
- Data operasional tidak perlu disimpan permanen.
- Audit kredensial membutuhkan retensi eksplisit, bukan mengandalkan file log.
- File export dan bukti QRIS adalah data yang dapat dihapus setelah umurnya.
- Backup harus memiliki rotasi dan uji restore.
- Pruning harus idempoten, dapat di-dry-run, dan dijadwalkan.

## Opsi yang dipertimbangkan

1. **Tanpa pruning**: ditolak karena database dan disk tumbuh tanpa batas.
2. **Pruning global berdasarkan tanggal**: ditolak karena dapat menghapus
   order/stock yang wajib dipertahankan.
3. **Retensi per kategori + command pruning terpisah** (dipilih).

## Keputusan

| Kategori | Contoh data | Retensi | Pruning |
|---|---|---|---|
| Bisnis/finansial | order, item, pembayaran, stok, batch | tanpa batas | tidak pernah |
| Pelanggan/PII | nama/telepon pada order | ikut order; masking 12–24 bulan `[PERLU KEPUTUSAN: Product, Q11]` | belum final |
| Operasional | session, cache, jobs, failed jobs | 30 hari | `ops:prune` harian |
| Riwayat kasir | cashier histories | 24 bulan | `ops:prune` |
| Export | metadata report export | metadata 30 hari; file 7 hari | `exports:cleanup` harian |
| Mining | `datamining_runs` payload v2 | 90 hari atau 3 run/tipe | `datamining:prune` harian |
| Audit | `audit_events` | 365 hari | `ops:prune`; append-only |
| Recovery | password recovery codes | 180 hari | `ops:prune` |
| Reset token | password reset tokens | 60 menit | `ops:prune` |
| Bukti QRIS | file private | 90 hari setelah order selesai | `qris:prune` |
| Backup | snapshot SQLite/Turso/Android | 7 harian + 4 mingguan + 12 bulanan | rotasi |
| Struk | receipt token | selamanya | tidak pernah |

Aturan tambahan:

- Data bisnis/finansial tidak boleh dihapus oleh `ops:prune`,
  `datamining:prune`, `qris:prune`, atau `exports:cleanup`.
- Audit kredensial disimpan di `audit_events`, bukan hanya file log.
- Pruning file hanya menghapus file; record pembayaran tetap.
- Setiap command pruning menyediakan `--dry-run` bila memungkinkan.
- Retensi PII belum final; jangan mengklaim masking berjalan sebelum Q11
  diputuskan dan diimplementasikan.

## Konsekuensi

Positif:

- Pertumbuhan database operasional terkendali.
- Data bisnis dan audit memiliki batas yang jelas.
- Backup memiliki jadwal rotasi yang dapat diuji.

Negatif/risiko:

- Retensi PII masih menggantung; keputusan produk diperlukan.
- Pruning yang salah konfigurasi dapat menghapus data yang salah; dry-run dan
  review wajib.
- Backup di luar host belum diverifikasi live; RPO/RTO belum diklaim.
- `ops:prune` harus berjalan pada jadwal yang benar; kegagalan scheduler
  membuat data operasional menumpuk.

## Konfirmasi

```bash
php artisan ops:prune --dry-run
php artisan datamining:prune --dry-run
php artisan qris:prune --dry-run
php artisan exports:cleanup --dry-run
```

Test terkait ada di `tests/Feature/Database/OpsPruneTest.php`,
`tests/Feature/Datamining/PruneDataminingRunsTest.php`, dan
`tests/Feature/Storage/QrisPruneTest.php`. Detail backup ada di
[`docs/backup-restore.md`](../backup-restore.md).
