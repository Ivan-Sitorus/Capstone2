# Excel Report Exports

Admin panel: **Keuangan → Ekspor Laporan** (`/admin/ekspor-laporan`).

Each report card accepts only a start and end date. The default range is the
current month (first day through today) in the business timezone
(`Asia/Jakarta`, UTC+7). Files are generated as plain XLSX: one header row
followed by data rows, with no bold text, colors, borders, merged cells, or
other formatting.

## Profile scope

| Profile | Export | Catatan |
|---|---|---|
| `vps` | Ya | streaming sinkron; tanpa queue worker atau berkas S3 |
| `vercel` | Ya | streaming sinkron; Hobby smoke membuktikan XLSX 200 dan audit `path=null`; status produksi **WAIVED — Hobby smoke only** |
| `android` | **Cut** | tanpa route/tombol; export tidak didaftarkan |

Export berjalan sinkron dan streaming: tidak ada queue async, job worker, file
sementara aplikasi, atau objek S3. `config/profiles.php` menetapkan capability
`exports=true` untuk `vps`/`vercel` dan `false` untuk `android`; kill switch
`FEATURE_EXPORTS` menutup halaman dan route unduhan bertanda tangan. Di Vercel,
`vercel.queue=false` dan `vercel.scheduler=false`, jadi jangan mengandalkan
worker atau scheduler untuk export.

## Reports

| Report | File prefix | Columns |
|---|---|---|
| Penjualan | `penjualan` | 3 sheet: Penjualan (Bulan, Kode Pesanan, Tanggal & Waktu, Pelanggan, Kasir, Tipe Pesanan, Metode Pembayaran, Status, Subtotal, Diskon, Total), Item Pesanan, Pembayaran Piutang |
| Pendapatan & Laba | `pendapatan-laba` | Tanggal, Jumlah Pesanan, Pendapatan, HPP, Laba Kotor |
| Data Bahan Baku | `data-bahan-baku` | Bahan Baku, Stok Saat Ini, Ambang Stok Rendah, Satuan, Jumlah Batch, Kedaluwarsa Terdekat, Pemasok |
| Pemakaian Bahan Baku | `pemakaian-bahan-baku` | Tanggal & Waktu, Bahan Baku, Menu, Jumlah Digunakan, Satuan, Tipe Pergerakan, Referensi |

Headers and data values are written in Indonesian: payment method, order type,
order status, unit, and stock movement type are translated from their enum
labels instead of exposing the raw database value.

### Penjualan

One workbook with three logical sheets:

- **Penjualan** — one row per non-draft, non-submitted order created inside the
  range, with a `Bulan` (`YYYY-MM`) column for aggregation. `Subtotal` is the
  sum of `order_items.subtotal`; `Diskon` is `subtotal - orders.total_amount`
  (never negative); `Total` is `orders.total_amount`. `Draft` and `Submitted`
  orders are excluded from all three sheets because they are not yet accepted
  by the cashier; all other order statuses (including cancelled) are included
  so the export can be used as an audit trail.
- **Item Pesanan** — one row per order item for the same non-draft,
  non-submitted order date range.
- **Pembayaran Piutang** — one row per `order_payments` row by payment date for
  non-draft, non-submitted orders, including voided rows; `Dibatalkan Pada`
  exposes `voided_at` (`-` when the payment is still active).

Each logical sheet is split into continuation sheets (`(2)`, `(3)`, ...) only
when its row count reaches `limits.export_max_rows_per_sheet`. Empty logical
sheets still keep their name and header so the three-sheet contract is stable;
a 13-month range still produces three sheets, never one sheet per month.

### Pendapatan & Laba

Aggregated per business calendar day (`BusinessTime`, `Asia/Jakarta` UTC+7).
Cancelled, draft, and submitted orders are excluded.

- Pendapatan = `SUM(order_items.unit_price × order_items.quantity)`
- HPP = `SUM(order_items.cost_price × order_items.quantity)`
- Laba kotor = pendapatan − HPP − diskon, where discount is
  `SUM(order_items.subtotal) − SUM(orders.total_amount)`

`order_items.cost_price` is the cost snapshot captured when the order was
created, so historical profit does not change when a menu price or cost is
edited later.

### Data Bahan Baku

A current-stock snapshot, not a historical report. The date range still has to
be valid, but it does not change the stock numbers. Soft-deleted ingredients
and batches are excluded. Batch count, nearest expiry, and supplier consider
batches with a positive remaining quantity only.

### Pemakaian Bahan Baku

One row per negative stock movement (`quantity_change < 0`) inside the range.
Menu names come from the related order item; non-sale movements show an empty
menu. `Jumlah Digunakan` is the absolute quantity and `Satuan` is the
ingredient's unit label, kept in separate columns. `Referensi` is the stock
movement reference, falling back to the order code.

## Limits and validation

- End date must be on or after start date.
- Maximum range is **366 days**.
- Rows are streamed: sales and usage use `lazyById`, profit is grouped by day,
  and stock uses an aggregate query. No report loads the full table into memory.
- Each export is capped at **`EXPORT_MAX_ROWS`** rows (default **100,000**,
  `config/exports.php`). The row count is checked before streaming begins; an
  over-limit request fails with HTTP 422 and a visible message.
- Export requests are rate-limited to **3 per minute per admin**
  (`EXPORT_RATE_LIMIT_PER_MINUTE`, default 3); excess requests return HTTP 429
  with `Retry-After`.
- Heavy exports only run in `LimitGuard` Normal mode; the page and the signed
  download route both reject other modes (503 on the download route).

## Streaming behavior

Each export request creates a `report_exports` record (`pending`), then
redirects the admin to a short-lived **signed URL**
(`/admin/exports/{id}/download`, relative URL valid 30 minutes). The download
route:

1. verifies the signature and that the row belongs to the requesting admin
   (another admin gets 403; a missing record gets 404);
2. checks `Feature::enabled('exports')`, `LimitGuard`, the per-admin rate
   limit, the 366-day range, and the row cap;
3. marks the record `processing`;
4. streams the XLSX directly to `php://output` and marks the record `completed`
   with `disk=sync`, **`path=null`**, the row count, and `finished_at`.

No export file is written to disk or object storage: no `exports` disk write,
no S3/R2 object, no queue job, and no worker is needed. The raised PHP time
limit (300 s during the stream) is restored on every path, including failures.
A stream failure marks the row `failed`; re-downloading an already completed
export re-streams the report without overwriting its `completed` status.
Legacy rows that still have a stored `path` remain downloadable from their
disk until `exports:cleanup` removes them.

The filename is `{prefix}_{from}_{to}.xlsx`, built only from whitelisted report
prefixes and validated ISO dates (no random suffix). Downloads use a signed
URL issued to the admin who created the record; files are never served from
`storage_path()` directly and never from the public disk.

## Retention

Audit rows are kept for **7 days** (`LIMIT_EXPORT_RETENTION_DAYS`). No export
files are generated, so there is nothing to expire on disk. `exports:cleanup`
deletes expired `report_exports` rows (and any legacy stored file) and marks
stale `processing` rows older than 600 s as `failed`. Stale `processing` rows
are also reaped opportunistically on the download request path (60 s throttle,
max 100 rows). On Vercel `scheduler=false`, so the scheduled command does not
run there (RK-07); run it manually on VPS:

```bash
php artisan exports:cleanup
php artisan exports:cleanup --days=3
```
