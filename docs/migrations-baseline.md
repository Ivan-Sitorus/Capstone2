# Baseline migrasi (B-clean)

Baseline MinePOS adalah **23 migrasi create-only** yang tidak di-squash,
ditambah migrasi additive setelah baseline. Tidak ada data-writing migration
di `database/migrations/`.

## 1. B-clean

| Kelompok | Jumlah | Lokasi | Tindakan |
|---|---:|---|---|
| Schema create-only | 23 | `database/migrations/2026_06_28_000001_*`–`000023_*` | dipertahankan, tanpa squash |
| Data migration lama | 3 | `database/migrations-archive/` | dihapus dari jalur migrate; diganti command/seeder |
| Additive setelah baseline | 6 | `database/migrations/2026_12_07_*` | schema/index/table baru |

Tidak ada `Schema::table` destructive, rename, atau backfill di 23 baseline.
Perubahan setelah baseline harus expand-only (kolom/tabel/index baru, nullable,
default) atau lewat gate rollback terpisah.

## 2. 23 create-only

| # | Migrasi | Tabel |
|---:|---|---|
| 1 | `2026_06_28_000001_create_cache_table` | `cache`, `cache_locks` |
| 2 | `2026_06_28_000002_create_users_table` | `users` |
| 3 | `2026_06_28_000003_create_menu_categories_table` | `menu_categories` |
| 4 | `2026_06_28_000004_create_cafe_tables_table` | `cafe_tables` |
| 5 | `2026_06_28_000005_create_ingredients_table` | `ingredients` |
| 6 | `2026_06_28_000006_create_menus_table` | `menus` |
| 7 | `2026_06_28_000007_create_ingredient_batches_table` | `ingredient_batches` |
| 8 | `2026_06_28_000008_create_menu_ingredients_table` | `menu_ingredients` |
| 9 | `2026_06_28_000009_create_orders_table` | `orders` (tanpa `receipt_token`; batch single-UUID menghapus kolom token struk dari create-only) |
| 10 | `2026_06_28_000010_create_order_items_table` | `order_items` |
| 11 | `2026_06_28_000011_create_order_payments_table` | `order_payments` |
| 12 | `2026_06_28_000012_create_batch_payments_table` | `batch_payments` |
| 13 | `2026_06_28_000013_create_stock_adjustments_table` | `stock_adjustments` |
| 14 | `2026_06_28_000014_create_stock_movements_table` | `stock_movements` |
| 15 | `2026_06_28_000015_create_cashier_histories_table` | `cashier_histories` |
| 16 | `2026_06_28_000016_create_app_settings_table` | `app_settings` |
| 17 | `2026_06_28_000017_create_sessions_table` | `sessions` |
| 18 | `2026_06_28_000018_create_datamining_runs_table` | `datamining_runs` |
| 19 | `2026_06_28_000019_create_jobs_tables` | `jobs`, `job_batches`, `failed_jobs` |
| 20 | `2026_06_28_000020_create_report_exports_table` | `report_exports` |
| 21 | `2026_06_28_000021_create_stock_reservations_table` | `stock_reservations` |
| 22 | `2026_06_28_000022_create_password_reset_tokens_table` | `password_reset_tokens` |
| 23 | `2026_06_28_000023_create_password_recovery_codes_table` | `password_recovery_codes` |

## 3. Tiga data migration yang diarsipkan

File berikut **tidak** ada di `database/migrations/` dan tidak dijalankan oleh
`migrate`. Isinya dipertahankan di `database/migrations-archive/` untuk
sejarah, dengan pengganti:

| Migrasi lama | Isi | Pengganti |
|---|---|---|
| `2026_10_30_000001_normalize_ingredient_batch_codes` | normalisasi kode batch ke `BAT-DDMMYY-NNN` | `php artisan minepos:normalize-batch-codes` |
| `2026_10_31_000001_rebrand_persisted_posmine_to_minepos` | rebrand nilai persisted, pindahkan file QRIS, clear cache | `php artisan minepos:rebrand-files` |
| `2026_10_31_000002_backfill_menu_ingredient_units` | isi/perbaiki `menu_ingredients.unit` | `php artisan minepos:backfill-menu-units` |

Aturan:

- Fresh seed harus menghasilkan data yang benar tanpa tiga migrasi itu.
- Command idempoten; aman dijalankan ulang.
- Jangan membuat migrasi data baru. Backfill data harus command/seed, bukan
  migration.
- `database/migrations-archive/README.md` memuat ringkasan yang sama.

## 4. Additive setelah baseline

| Migrasi | Isi |
|---|---|
| `2026_12_07_000001_add_missing_foreign_key_and_filament_query_indexes` | index child FK + index list/stock; hanya index |
| `2026_12_07_000002_add_public_ids_and_order_identity_columns` | `public_id` nullable `string(36)` (UUID v4) + index non-unik di 14 tabel; `orders.terminal_code`, `orders.device_id` |
| `2026_12_07_000003_create_operational_schema_tables` | `rate_limits`, `audit_events`, `idempotency_keys` |
| `2026_12_07_000004_add_schema_version_and_case_insensitive_email_index` | `app_settings.schema_version` nullable; unique index `lower(email)` |
| `2026_12_07_000005_add_unique_public_id_indexes` | unique index `public_id` setelah backfill |
| `2026_12_07_000006_add_expires_at_to_password_recovery_codes_table` | `password_recovery_codes.expires_at` + index |

Semua additive dijaga idempoten. `public_id` tetap nullable di database;
kewajiban diisi ada di application layer (trait/mutator/seeder/command).
`public_id` adalah UUID v4 36 karakter (`App\Support\PublicId::generate()` =
`Str::uuid()`, `isValid()` = `Str::isUuid()`) untuk 14 tabel bisnis; ULID sudah
diganti. `public_ids:backfill` harus selesai dan `public_ids:verify` harus 0
NULL serta 0 UUID invalid sebelum unique index dijalankan. Seeder demo memakai
UUID deterministik lewat `Str::createUuidsUsing(fn () => $this->nextUuid())`.

Database existing yang dibuat sebelum batch single-UUID masih memiliki
`receipt_token` dan/atau `public_id` ULID; tidak ada data migration atau jalur
legacy. Database seperti itu wajib reset penuh dengan `migrate:fresh --seed`
(lihat batasan produksi di §5). Batch ini tetap 29 migrasi = 23 baseline + 6
additive, 0 data-writing migration.

`schema_version` adalah versi rilis skema, bukan jumlah migrasi. Nilainya
ditulis setelah migrasi oleh proses rilis; slot kolom sudah ada.

## 5. Alur

```bash
# Local/testing/demo — reset penuh, bukan upgrade produksi
php artisan migrate:fresh --seed

# Produksi — forward-only, setelah backup terverifikasi
php artisan migrate --force
php artisan migrate:status
php artisan db:doctor

# Command data fix (bukan migration)
php artisan minepos:normalize-batch-codes
php artisan minepos:rebrand-files
php artisan minepos:backfill-menu-units

# Backfill public_id UUID (setelah schema additive, sebelum unique index)
php artisan public_ids:backfill
php artisan public_ids:verify
php artisan migrate --force
```

`migrate:fresh` **hanya** untuk local/testing/demo. Jangan menjalankannya di
VPS, Vercel, atau Android produksi. Rollback produksi memakai restore backup
(lihat [`docs/backup-restore.md`](backup-restore.md)), bukan
`migrate:rollback`. Untuk database existing dari sebelum batch single-UUID
(`receipt_token`/`public_id` ULID), satu-satunya jalur yang didukung adalah
reset penuh `migrate:fresh --seed` (tanpa data migration/legacy); lakukan hanya
pada database pre-live/local/testing/demo atau dengan backup dan keputusan
owner.

## 6. Aturan migrasi baru

- Satu migrasi = satu perubahan skema yang jelas; tanpa data write.
- Jangan memakai `Storage`, `Cache`, `Http`, atau `Artisan::call()` di migrasi.
- Jangan menghapus/mengubah 23 create-only. Perubahan baru harus additive.
- Unique index yang bergantung pada backfill harus menjadi migrasi terpisah
  setelah command backfill.
- Destructive change (drop/rename/type change) membutuhkan gate dan rollback
  plan terpisah.
- `migrate --pretend` di CI memastikan DDL dapat dikompilasi untuk libSQL.
- Test migrasi harus memeriksa tidak ada SQL driver lama, tidak ada
  data-writing migration, dan schema 23 create-only + additive konsisten.

## 7. Verifikasi

```bash
# Daftar migrasi yang benar-benar ada
ls database/migrations | sort

# Tidak ada tiga data migration di jalur aktif
test ! -f database/migrations/2026_10_30_000001_normalize_ingredient_batch_codes.php
test ! -f database/migrations/2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php
test ! -f database/migrations/2026_10_31_000002_backfill_menu_ingredient_units.php

# Migrasi + seed lokal
php artisan migrate:fresh --seed
php artisan migrate:status
```

Jumlah file migrasi saat ini **29** (23 baseline + 6 additive); hasil
`bash tools/check-migrations.sh` (2026-12-17): exit 0, 29 migrasi, 0
data-writing, 0 legacy names. Jangan menulis jumlah migrasi pra-B-clean sebagai
current.
