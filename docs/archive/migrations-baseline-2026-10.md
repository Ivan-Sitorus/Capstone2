<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/migrations-baseline.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Baseline migrations (T24)

This branch replaces the historical migration chain with a **create-only
baseline**. It is intentionally not an upgrade path: existing databases are
reset with `migrate:fresh`, not migrated in place. The project is
development-only, so that reset is allowed.

- Before: 32 migration files (create + alter/rename/add).
- After: 23 create-only migration files.
- Migration table after `migrate:fresh`: 23 baseline rows plus any post-baseline
  data migrations listed below.
- No `Schema::table` mutation, rename, or data backfill exists in the
  create-only baseline itself.

## Backup and evidence

Taken before any reset, under the git-ignored backup directory:

```
storage/backups/20261030-T24/
├── minepos-pre-squash.dump              # pg_dump -Fc, local dev DB
├── minepos_testing-pre-squash.dump      # pg_dump -Fc, shared test DB
├── minepos-pre-squash-schema.sql        # schema-only, readable
├── minepos_testing-pre-squash-schema.sql
├── migrate-status-before.txt            # 32 applied migrations
├── git-head.txt                         # 3424f98
└── SHA256SUMS
```

Restore a PostgreSQL backup with:

```bash
docker exec minepos-pgsql-1 createdb -U postgres minepos_restore
docker exec -i minepos-pgsql-1 pg_restore -U postgres -d minepos_restore \
  --no-owner < storage/backups/20261030-T24/minepos-pre-squash.dump
```

The dumps contain local development data and are deliberately not committed.

## Final migration list

| # | Migration | Tables |
|---|---|---|
| 1 | `2026_06_28_000001_create_cache_table` | `cache`, `cache_locks` |
| 2 | `2026_06_28_000002_create_users_table` | `users` (includes `must_change_password`) |
| 3 | `2026_06_28_000003_create_menu_categories_table` | `menu_categories` |
| 4 | `2026_06_28_000004_create_cafe_tables_table` | `cafe_tables` (includes `short_code`) |
| 5 | `2026_06_28_000005_create_ingredients_table` | `ingredients` |
| 6 | `2026_06_28_000006_create_menus_table` | `menus` |
| 7 | `2026_06_28_000007_create_ingredient_batches_table` | `ingredient_batches` |
| 8 | `2026_06_28_000008_create_menu_ingredients_table` | `menu_ingredients` |
| 9 | `2026_06_28_000009_create_orders_table` | `orders` (includes `qris_note` and pagination indexes) |
| 10 | `2026_06_28_000010_create_order_items_table` | `order_items` |
| 11 | `2026_06_28_000011_create_order_payments_table` | `order_payments` (includes cashier/void columns) |
| 12 | `2026_06_28_000012_create_batch_payments_table` | `batch_payments` |
| 13 | `2026_06_28_000013_create_stock_adjustments_table` | `stock_adjustments` |
| 14 | `2026_06_28_000014_create_stock_movements_table` | `stock_movements` (includes `created_at` index) |
| 15 | `2026_06_28_000015_create_cashier_histories_table` | `cashier_histories` (`user_id` nullable) |
| 16 | `2026_06_28_000016_create_app_settings_table` | `app_settings` (`value` is `TEXT`) |
| 17 | `2026_06_28_000017_create_sessions_table` | `sessions` |
| 18 | `2026_06_28_000018_create_datamining_runs_table` | `datamining_runs` |
| 19 | `2026_06_28_000019_create_jobs_tables` | `jobs`, `job_batches`, `failed_jobs` |
| 20 | `2026_06_28_000020_create_report_exports_table` | `report_exports` |
| 21 | `2026_06_28_000021_create_stock_reservations_table` | `stock_reservations` |
| 22 | `2026_06_28_000022_create_password_reset_tokens_table` | `password_reset_tokens` |
| 23 | `2026_06_28_000023_create_password_recovery_codes_table` | `password_recovery_codes` |

## Post-baseline data migrations

The following migration is data-only; it does not change the create-only
baseline or its schema.

| Migration | Tables | Purpose |
|---|---|---|
| `2026_10_31_000001_rebrand_persisted_posmine_to_minepos` | `users`, `app_settings` | Rebrands exact legacy `POSMine` values in the seeded admin name and QRIS/receipt settings, renames the stored QRIS image, and clears derived setting caches. Idempotent and safe when rows or files are already updated or missing. |

## Mapping: old -> new

Renames (same schema, only the file name/position changed):

| Old file | New file |
|---|---|
| `2026_06_28_000003_create_categories_table.php` | `2026_06_28_000003_create_menu_categories_table.php` |
| `2026_09_23_000001_create_datamining_runs_table.php` | `2026_06_28_000018_create_datamining_runs_table.php` |
| `2026_10_30_000001_create_jobs_tables.php` | `2026_06_28_000019_create_jobs_tables.php` |
| `2026_10_30_000002_create_report_exports_table.php` | `2026_06_28_000020_create_report_exports_table.php` |
| `2026_10_30_000003_create_stock_reservations_table.php` | `2026_06_28_000021_create_stock_reservations_table.php` |
| `2026_10_30_000004_create_password_reset_tokens_table.php` | `2026_06_28_000022_create_password_reset_tokens_table.php` |
| `2026_10_30_000006_create_password_recovery_codes_table.php` | `2026_06_28_000023_create_password_recovery_codes_table.php` |

Removed migrations and where their final schema now lives:

| Removed migration | Folded into |
|---|---|
| `2026_06_28_000018_make_cashier_histories_user_id_nullable` | `000015_create_cashier_histories_table` (`user_id` was already nullable with `nullOnDelete`) |
| `2026_10_29_000001_rename_settings_table_to_app_settings` | `000016_create_app_settings_table` (table is created directly) |
| `2026_10_29_000002_add_cashier_and_void_columns_to_order_payments_table` | `000011_create_order_payments_table` (`cashier_id`, `note`, `voided_at`, `order_id+voided_at` index) |
| `2026_10_29_000003_replace_cafe_tables_qr_token_with_short_code` | `000004_create_cafe_tables_table` (`short_code` unique; `qr_token` gone) |
| `2026_10_29_000004_add_qris_note_to_orders_table` | `000009_create_orders_table` (`qris_note`) |
| `2026_10_29_000005_widen_app_settings_value_column` | `000016_create_app_settings_table` (`value` is `TEXT`) |
| `2026_10_30_000003_add_index_to_stock_movements_created_at` | `000014_create_stock_movements_table` (`created_at` index) |
| `2026_10_30_000004_add_pagination_indexes_to_orders_table` | `000009_create_orders_table` (both named pagination indexes) |
| `2026_10_30_000005_add_must_change_password_to_users_table` | `000002_create_users_table` (`must_change_password`) |

## Verification (2026-10-30)

`php artisan migrate:fresh --force` completed with **23/23** migrations on:

| Driver | Server | Result | Seed |
|---|---|---|---|
| PostgreSQL | `postgres:18-alpine` | PASS, 23 applied | PASS |
| SQLite | PHP 8.5 `pdo_sqlite` | PASS, 23 applied | PASS |
| MySQL | `mysql:8.4` | PASS, 23 applied | PASS |

Seed evidence used `SEED_START_DATE=2026-09-01`, `SEED_END_DATE=2026-09-05`,
`SEED_ORDERS_PER_DAY=3` to keep the run bounded. The seeder's default range
(2025-01-01 through today at 100 orders/day) is unchanged but takes much longer.

Full PHPUnit suite, all three drivers:

| Driver | Result |
|---|---|
| PostgreSQL | 395 passed (1805 assertions) |
| SQLite (`:memory:`) | 395 passed (1805 assertions) |
| MySQL 8.4 | 395 passed (1805 assertions) |

Pint: `vendor/bin/pint --test database/migrations` PASS (23 files).

## Blockers

None. The only operational caveat is that the default demo seeding volume is
large; bound `SEED_START_DATE`/`SEED_END_DATE` for quick verification.
