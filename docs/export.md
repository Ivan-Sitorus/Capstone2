# Excel Report Exports

Admin panel: **Keuangan → Ekspor Laporan** (`/admin/ekspor-laporan`).

Each report card accepts only a start and end date. The default range is the
current month (first day through today). Files are generated as plain XLSX:
one header row followed by data rows, with no bold text, colors, borders,
merged cells, or other formatting.

## Reports

| Report | File prefix | Columns |
|---|---|---|
| Penjualan | `penjualan` | Order code, date/time, customer, cashier, order type, payment method, status, subtotal, discount, total |
| Pendapatan & Laba | `pendapatan-laba` | Date, orders, revenue, COGS, gross profit |
| Data Bahan Baku | `data-bahan-baku` | Ingredient, unit, current stock, low-stock threshold, batch count, nearest expiry, supplier |
| Pemakaian Bahan Baku | `pemakaian-bahan-baku` | Date, ingredient, menu, quantity used, movement type, reference |

### Penjualan

One row per order created inside the range. `Subtotal` is the sum of
`order_items.subtotal`; `Discount` is `subtotal - orders.total_amount` (never
negative); `Total` is `orders.total_amount`. All order statuses are included so
the export can be used as an audit trail.

### Pendapatan & Laba

Aggregated per calendar day. Cancelled orders are excluded.

- Revenue = `SUM(order_items.unit_price × order_items.quantity)`
- COGS = `SUM(order_items.cost_price × order_items.quantity)`
- Gross profit = revenue − COGS − discount, where discount is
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
menu. Reference is the stock movement reference, falling back to the order
code.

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
docker compose -f docker-compose.yml -f docker-compose.worker.yml \
  --profile prod up -d
```

The worker consumes `--queue=default,exports`. Both containers bind the same
project directory, so `storage/app/exports` is shared. Set `EXPORT_DISK` to a
different configured disk (for example `s3`) for multi-host deployments.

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
