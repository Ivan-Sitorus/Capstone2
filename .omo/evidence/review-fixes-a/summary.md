# Review fixes A — exports

Branch: `modernization/integration`
Scope: `app/Exports/**`, `ExportDownloadController`, `ExportReports` page, `ReportExport` model, `tests/Feature/Exports/**`.

| Defect | Before | After | Test that pins it |
|---|---|---|---|
| **B1** — export memakai UTC, bukan zona bisnis | `AbstractXlsxExport::range()` membangun batas dari `Carbon::parse(...)->startOfDay()` UTC; `SalesExport` menampilkan `created_at` mentah; `ProfitExport` mengelompokkan `DATE(orders.created_at)` UTC; `IngredientUsageExport` memakai tanggal UTC. Akibatnya pesanan 31 Des 18:00 UTC (1 Jan 01:00 WIB) masuk 31 Desember dan pesanan 1 Jan 18:00 UTC (2 Jan 01:00 WIB) masuk 1 Januari. | `range()` memakai `BusinessTime::dayRangeForDate()` (half-open UTC dari hari bisnis); semua kolom waktu ekspor memakai `BusinessTime::toDisplay()`; `ProfitExport` memakai `BusinessTime::localDate('orders.created_at')` untuk grouping dan `report_date`. | `ExportBusinessTimeTest::test_sales_export_uses_the_jakarta_day_boundary_and_displays_jakarta_time`, `test_profit_export_groups_orders_by_the_jakarta_business_day`, `test_ingredient_usage_export_uses_the_jakarta_day_boundary_and_date` |
| **H3** — kegagalan mid-stream meninggalkan status `processing`; tidak ada batas waktu | Controller tidak memanggil `set_time_limit`; fatal error tidak pernah mencatat baris gagal; `Throwable` hanya menandai gagal tanpa jaminan status akhir. | `set_time_limit(300)` sesuai cap Vercel; shutdown handler memeriksa `error_get_last()` dan menandai gagal hanya untuk fatal error yang terjadi selama stream; `Throwable` di stream menandai gagal lalu dilempar ulang; semua lewat `markFailedUnlessCompleted()`. | `ExportHardeningTest::test_mid_stream_failure_marks_the_audit_row_failed_never_processing` |
| **M13** — `LimitGuard` dilewati pada signed URL | Endpoint unduhan langsung memproses ekspor walau mode `CONSERVE`/`READ_ONLY`/`MAINTENANCE`. | Controller memeriksa `LimitGuard::allowsHeavyAnalytics()` sebelum preflight, menandai run gagal, dan mengembalikan 503 dengan pesan yang sama dengan halaman: "Server sedang dalam mode … Ekspor besar hanya berjalan pada mode Normal; coba lagi setelah mode pulih." | `ExportHardeningTest::test_signed_url_rechecks_limit_guard_and_fails_the_run_with_the_same_page_message` |
| **M9** — `FEATURE_EXPORTS=false` tidak mematikan ekspor | Controller dan halaman tetap membuat/mengalirkan ekspor; signed URL lama tetap berfungsi. | Controller menolak 404 via `Feature::enabled('exports')`; halaman memakai `canAccess()` dan lapisan kedua di `download()` sehingga tidak membuat baris ekspor dan menampilkan notifikasi penolakan. | `ExportHardeningTest::test_feature_flag_off_rejects_a_valid_signed_url_without_producing_a_file`, `test_feature_flag_off_makes_the_filament_page_refuse_access` |
| **L17** — unduhan ulang ekspor `Completed` bisa berubah menjadi `Failed` | `markProcessing()` selalu dipanggil, jadi baris `Completed` menjadi `processing`; kegagalan stream lalu menimpanya menjadi `failed`. | Baris `Completed` tidak lagi diubah ke `processing`; kegagalan memakai `markFailedUnlessCompleted()` yang membaca status terbaru dari database dan tidak menimpa `Completed`. | `ExportHardeningTest::test_failed_redownload_of_a_completed_streamed_export_keeps_it_completed` |

## Verification

- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Exports --colors=never` — **OK (29 tests, 211 assertions)**; perf log: 50k rows, export 13.2s, peak 2.0 MB.
- `php -l` on all changed PHP files — **no syntax errors** (9 files).
- `php vendor/bin/pint --test` on all changed PHP files — **passed** (10 files).
- `bash tools/check-tests.sh` — **check-tests: OK** (exit 0).
- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Admin/ExportReportsTest.php` — **2 failures, 19 tests, 120 assertions**, outside the allowed edit scope: the two tests assert `2026-10-15 10:30:00` UTC as the export display value, while B1 now correctly renders `2026-10-15 17:30:00` WIB. Their expectations need updating by the owner of `tests/Feature/Admin/**`; this lane is restricted to `tests/Feature/Exports/**`.

Note: `.omo/evidence/review/final.md` was not present in this worktree; the defect list in the task prompt was used as the source of truth.
