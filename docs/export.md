# Excel Report Exports

Admin panel: **Keuangan → Ekspor Laporan** (`/admin/ekspor-laporan`).

Each report card accepts only a start and end date. The default range is the
current month (first day through today). Files are generated as plain XLSX:
one header row followed by data rows, with no bold text, colors, borders,
merged cells, or other formatting.

## Profile scope

| Profile | Export | Catatan |
|---|---|---|
| `vps` | Ya | worker `default,exports`; disk `exports` di volume `minepos-storage` |
| `vercel` | **Belum** | capability `exports=false` sampai daemon + S3/R2 adapter diverifikasi |
| `android` | **Cut** | tanpa queue/worker; export di VPS/Vercel |

Export membutuhkan queue async. Di Android tidak ada tombol export dan route
tidak didaftarkan. Di Vercel, jangan mengaktifkan `FEATURE_EXPORTS` selama
capability `exports` masih false.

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

- **Penjualan** — one row per non-draft order created inside the range, with a
  `Bulan` (`YYYY-MM`) column for aggregation. `Subtotal` is the sum of
  `order_items.subtotal`; `Diskon` is `subtotal - orders.total_amount` (never
  negative); `Total` is `orders.total_amount`. `Draft` orders are excluded from
  all three sheets because they are not yet confirmed orders; all non-draft
  order statuses (including cancelled) are included so the export can be used
  as an audit trail.
- **Item Pesanan** — one row per order item for the same non-draft order date
  range.
- **Pembayaran Piutang** — one row per `order_payments` row by payment date for
  non-draft orders, including voided rows; `Dibatalkan Pada` exposes `voided_at`
  (`-` when the payment is still active).

Each logical sheet is split into continuation sheets (`(2)`, `(3)`, ...) only
when its row count reaches `limits.export_max_rows_per_sheet`. Empty logical
sheets still keep their name and header so the three-sheet contract is stable;
a 13-month range still produces three sheets, never one sheet per month.

### Pendapatan & Laba

Aggregated per calendar day. Cancelled and draft orders are excluded.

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
- Large ranges are never blocked by a row-count threshold; generation is
  chunked and runs inside a queued job.

## Queue behavior

Each request creates a `report_exports` record (`pending`) and dispatches
`GenerateReportExportJob` on the **`exports`** queue. The job moves the record
through `processing` to `completed` (or `failed`), writes the XLSX to the
private `exports` disk, and stores the row count plus a 7-day expiry. The page
never calls `handle()` inline; it shows the recent exports and polls their
status every 5 seconds.

The filename is `{prefix}_{start}_{end}_{random}.xlsx`, built only from
whitelisted report prefixes, validated ISO dates, and alphanumeric random
characters. Set `QUEUE_CONNECTION=database` (or another async driver) so the
export runs on a worker:

```bash
# VPS: worker dan scheduler sudah termasuk di compose
docker compose -f docker-compose.vps.yml up -d

# Cek worker export
docker compose -f docker-compose.vps.yml exec -u www-data app \
    php artisan queue:monitor exports:10,default:100
```

The worker consumes `--queue=default,exports` (VPS `worker`) and writes to the
private `exports` logical disk. In VPS, `minepos-storage` is mounted into both
`app` and `worker`, so the download sees the same file. Set `EXPORT_DISK` to
`s3` only after the S3/R2 adapter and bucket are verified.

Downloads use a short-lived **signed URL** (`/admin/exports/{id}/download`)
issued only to the admin who created the record; another admin gets 403 and a
missing, failed, or expired record gets 404. Files are never served from
`storage_path()` directly and never from the public disk.

## Retention

Generated files are kept for **7 days** (`LIMIT_EXPORT_RETENTION_DAYS`). The
scheduled command `exports:cleanup` runs daily and deletes expired
`report_exports` records and their files from the record's disk. Run it
manually with:

```bash
php artisan exports:cleanup
php artisan exports:cleanup --days=3
```
