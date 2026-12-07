# Architecture boundary guards (A3 / P11-03)

`LayerBoundaryTest` enforces the MinePOS plan §9.1 layering rules with PHP
tokenizer scans. It runs without booting Laravel or a database and is part of
the default `tests/Feature` suite (so `vendor/bin/phpunit` picks it up).

```bash
vendor/bin/phpunit tests/Feature/Architecture --colors=never
# or, from the plan's P11-03 acceptance:
vendor/bin/phpunit --filter=LayerBoundaryTest
php artisan test --filter=LayerBoundaryTest
```

## Rules

| Rule key | Scope | Expected on this tree |
|---|---|---|
| `controllers.no_db_facade` | `app/Http/Controllers/**` | zero (`DB::` forbidden) |
| `controllers.no_direct_model_writes` | `app/Http/Controllers/**` | zero (`Model::create/update/delete`, `->create/update/delete/save`, ...) |
| `controllers.no_business_calculations` | `app/Http/Controllers/**` | baseline: `ReceiptController` subtotal/discount (A3-CALC-01) |
| `env.outside_config` | `app/`, `routes/`, `database/`, `public/`, `resources/` | baseline: 8 documented seeder/runtime reads |
| `app_locator.controllers_services` | `app/Http/Controllers/**`, `app/Services/**` | baseline: 7 calls in 5 files |
| `http_globals.services_actions` | `app/Services/**`, `app/Actions/**` | baseline: HTTP adapter actions + 2 services (14 calls) |
| `filament.direct_db_or_model_writes` | `app/Filament/{Resources,Pages,Tables}/**` | baseline: `MenuTable`, `RiwayatBayarBatch` (2 writes) |
| `transactions.http_filament_models` | controllers, Filament resources/pages/tables, models | zero |

`bootstrap/` is allowed for `env()` by the plan, so it is not scanned.
`config/` is excluded for the same reason. `tests/` is excluded because tests
intentionally mutate process environment.

## Baseline ratchet

`baseline.php` is an exact-count allowlist. Every exception has a path, an
occurrence count, an issue/evidence ID, and a reason. The guard fails when:

- a new file/call is not in the baseline;
- a listed file has more calls than its baseline count;
- a baseline entry is stale because the violation was fixed (update the
  baseline in the same change).

This is deliberate: a baseline is a waiver, never a silent weakening. Add an
entry only with a concrete issue ID (`A1-*`, `A3-*`) and a follow-up reason.

## What the scanner does not do

The guards are mechanical source scans, not a replacement for PHPStan or code
review:

- Arithmetic is detected only when an operator and a money/quantity
  identifier share a source line. Multi-line calculations, helper-only
  calculations (`round($x)` with no operator), and dynamically dispatched
  calls (`call_user_func('env')`, `$class::create()`) are out of scope.
- Instance receivers are not type-inferred. `$record->update()` is treated as
  a write; `$this->save()` is treated as the Filament page's own save method.
  A form object save such as `$this->form->save()` would need a rule update.
- Aliased facade imports (`use Illuminate\Support\Facades\DB as Db;`) and
  aliased global helpers are not resolved.
- Filament **widgets** (`app/Filament/Widgets`) are outside the requested
  resources/pages/tables scope. A1 recorded three `DB::` calls there
  (`TopBahanBakuWidget:49,52`, `PemakaianBahanBakuWidget:189`); they remain a
  reported known exception, not a guard pass.
- `app()` in `app/Filament/**`, `routes/**`, and `app/Actions/**` is outside the
  requested controller/service scope. A1 recorded the Filament and route
  instances; they are not waived by these tests.
