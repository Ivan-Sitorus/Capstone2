# Archived data migrations

This directory holds migrations that **must not run**. Laravel only loads
migrations from `database/migrations/`, so files here are skipped by
`php artisan migrate`, `migrate:fresh`, and `migrate:rollback`.

They were removed from the active path by P2-02 of the SQLite modernization
plan because they wrote data (and one also touched storage/cache) from inside
a schema migration. Data migrations are not safe on ephemeral/serverless
filesystems and cannot be rolled back reliably.

| Archived file | Original purpose | Replacement command |
| --- | --- | --- |
| `2026_10_30_000001_normalize_ingredient_batch_codes.php` | Normalize `ingredient_batches.batch_code` to `BAT-DDMMYY-NNN`. | `php artisan minepos:normalize-batch-codes` |
| `2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php` | Rename the seeded admin, rebrand persisted settings, move the legacy QRIS image, and clear derived caches. | `php artisan minepos:rebrand-files` |
| `2026_10_31_000002_backfill_menu_ingredient_units.php` | Fill `menu_ingredients.unit` from the ingredient unit and fix cross-type recipe units. | `php artisan minepos:backfill-menu-units` |

All three replacement commands accept `--dry-run`, are idempotent, and are
safe on an empty database. They operate only on existing rows; they do not seed
demo data.

Fresh databases get correct values from the seeders (`migrate:fresh --seed`).
Seed correctness belongs to P2-06, not to these commands.

The 23 `2026_06_28_*` migrations in `database/migrations/` remain create-only
schema migrations and are the active baseline.
