# Phase 2 — Demo seeder driven by application use cases

Date: 2026-12-14 (UTC runtime in this worktree)
Branch: `modernization/integration`
Files changed:
- `database/seeders/DemoCafeSeeder.php` (rewritten)
- `app/Services/Orders/CustomerOrderPlacement.php` (optional `bool $bindSession = true`)
- `tests/Feature/Seeding/DemoScenarioTest.php` (new)
- `.omo/evidence/seq-refactor/phase2/summary.md` (this file)

## 1. How each entity is now produced

| Entity | Path used in seeder | Notes |
|---|---|---|
| Users | `DatabaseSeeder` → `UserSeeder`; standalone fallback via `User::firstOrCreate` | Unchanged owner/cashiers; standalone fallback now also creates a deterministic admin so receivable voids can run standalone. |
| Settings | `DatabaseSeeder` → `SettingSeeder` | Unchanged; phase-2 seeder does not clobber settings. |
| Categories / ingredients / menus | `Category::create`, `Ingredient::create`, `Menu::create` | Model hooks fill `public_id`; enum casts (`Unit`, `BatchMode`) run; menu `cost_price` = 60% of price as before. |
| Recipes (`menu_ingredients`) | Direct `DB::table('menu_ingredients')->insert` | No service exists (no model events/public_id on this table); `unit` is set to the ingredient storage unit, matching the model invariant. |
| Cafe tables | `CafeTable::create` | Random base62 `short_code` from model hook; `table_number` 1..10. |
| Cashier history shifts | `CashierHistory::create` inside `Carbon::setTestNow(started_at)` | No request-free service exists: `CashierHistoryService::startSession()` requires a live Laravel session and `TerminalIdentity::claim()`. Shifts are non-overlapping for a single cashier (07–15 / 15–23) and use opaque deterministic session IDs. |
| Ingredient batches | `BatchLifecycleService::createBatch()` | Creates batch + `batch_addition` purchase movement (`source_type='batch_addition'`) under simulated `received_at`. Batch quantities are sized from planned ingredient demand per shelf-life window (see §4). Supplier payments use `BatchLifecycleService::recordSupplierPayment()` with `payment_date` clamped to `[received_at, now]`; observer recalculates `payment_status`. |
| QR customer orders | `CustomerOrderPlacement::place(..., bindSession: false)` → `OrderPaymentChoice::chooseCash()/chooseQris()` → `OrderStateMachine::startProcessing()` / `acceptQris()` / `complete()` / `cancel()` | No draft left behind; QR pending cash/QRIS, processing, completed, cancelled (from pending or processing), and QRIS `qris_status='accepted'` states all come from the state machine. Reservations are created/consumed/released by the services. |
| Cashier orders (cash/QRIS) | `CashierOrderPlacement::place()` → `OrderStateMachine::startProcessing()` / `complete()` / `cancel()` | Stock deduction at placement, idempotent processing, pending/processing/completed/cancelled reachable. |
| Pay-later / receivables | `CreateReceivableAction::handle()` → `RecordReceivablePaymentAction::handle()` → optionally `VoidReceivablePaymentAction::handle()` | Full, partial, unpaid, voided-partial and voided-full outcomes; admin actor used for receivable payments/voids. Stock deducts at creation; observer projects `unpaid`/`completed`; `processed_at` stays null; `completed_at` equals payment time; void reverts completion to null. |
| Stock adjustments | `StockReconciliationService::createManualAdjustment()` | Increase/decreases alternate; signed decrease quantity, per-date `ADJ-DDMMYY-N` codes via `CodeGenerator`, `source_type='stock_adjustment'`, `stock_adjustment_id`/`source_id` attribution; no zero-cost batches. |
| Order payments / batch payments | Actions / `BatchLifecycleService`; Eloquent models with `HasPublicId` | `order_payments.cashier_id` populated; all payment dates clamped to never exceed seed run time and never precede order/batch creation. |
| Receipt tokens | `Order::newUniqueId()` via temporary `Str::createUuidsUsing()` factory | Still flows through the Order model hook; deterministic UUIDv4 from a separate fixed RNG so `SeedCorrectnessTest` reproducibility contract remains intact. |

Every simulated event is wrapped in `withTime($timestamp, ...)` which calls `Carbon::setTestNow()` and resets the previous test-now in `finally` (outer `run()` also resets `Str::createUuidsNormally()` and `Carbon::setTestNow()` in `finally`). Events are generated upfront and executed in timestamp order, so `created_at`, `expires_at`, `processed_at`, `completed_at`, `cancelled_at`, payment dates and void timestamps are written by the application itself under the simulated clock.

## 2. Session concern

`CustomerOrderPlacement::place(array $data, bool $bindSession = true)` now accepts an optional session flag. HTTP callers keep the default `true` (byte-for-byte same `CustomerSession` behaviour: table binding, remembered draft replacement, identity bind, order ownership). Seeders/CLI pass `false` so no request/web session is required and no customer session state is read or written; the order/stock transaction path is otherwise unchanged (it still resolves `CafeTable` by `short_code`).

## 3. Defaults and configuration

Runtime knobs from existing env names (read with seeder env override support):
- `SEED_START_DATE`: default is the last 90 days ending at `SEED_END_DATE` (inclusive), i.e. `end - 89 days`.
- `SEED_END_DATE`: default today (clamped to today if future).
- `SEED_ORDERS_PER_DAY`: default `12`.
- `SEED_DISCOUNT_RATE`: default `0.25` (unchanged).

Suggested default volume is ~90 days × 12 orders/day ≈ 1,080 orders (actual depends on weekend ×1.4, monthly seasonality and ±15% jitter). `SEED_START_DATE`/`SEED_END_DATE`/`SEED_ORDERS_PER_DAY` still override defaults; `.env` / `.env.example` are outside phase-2 file ownership and still contain the legacy local sample values (`2025-01-01`, `100`), so a local `.env` must be updated/emptied if the new defaults are desired there. The local/testing guard (`run()` and `truncateTables()`) and truncate behaviour are retained; `stock_reservations` is now explicitly deleted first in child-before-parent order.

### Measured seeding times

- Default-like 90-day window on throwaway file SQLite (`SEED_START_DATE=2026-09-16`, `SEED_END_DATE=2026-12-14`, `SEED_ORDERS_PER_DAY=12`, `php artisan migrate:fresh --seed --force`):
  - total command: **95 s** (includes migrate + UserSeeder/SettingSeeder)
  - `DemoCafeSeeder` itself: **87.5 s**
  - 30-day slice in `DemoScenarioTest` (fresh migrate + seed, throwaway SQLite file): **23.9–43.0 s**, 425–438 orders; test asserts `< 180 s`.
- Also ran `DB_CONNECTION=sqlite` in-memory suite: `tests/Feature/Seeding` 23 existing tests 37.6 s; combined verify command 166 tests 75.5 s (after final edits, DemoScenario slice 23.9 s).

## 4. Implementation notes / unavoidable rule boundaries

- **Batch sizing**: `BatchLifecycleService::createBatch()` is used for every batch. Initial batches are sized per shelf-life window from the same deterministic order plans (`analysePlanDemand`) so batches do not run out mid-seed. This also avoids a float-boundary edge in the existing inventory stack: `InventoryService::deductIngredientStock()` does `WHERE quantity >= <3-decimal cast>` and `StockReconciliationService::createManualAdjustment(increase)` does `WHERE quantity = <3-decimal cast>` against SQLite binary floats that can sit a hair below the cast after prior deductions. Seeder avoids exhausting a batch and selects adjustment-increase candidates whose latest batch raw value still satisfies the optimistic `WHERE`, without modifying those production services (outside phase-2 allowed files).
- **Adjustments** are scheduled early morning (05:xx) before 06:00 top-up and shifts, so a decrease cannot steal stock already reserved for in-flight QR orders. Decrease quantities are capped to a small daily-usage scale (not a large % of the oversized demo batch).
- **Reservations**: QR orders reserve through `CustomerOrderPlacement`; processing consumes through `OrderStateMachine`; cancellations release when the order has not been processed; the final simulated event calls `StockReservationService::releaseExpired()` so active expired holds do not remain. Cancelled-after-processing QR orders intentionally keep `consumed` reservations (production state machine does not reverse consumed holds).
- **Still not through a service (no service exists or HTTP-bound)**: master data categories/ingredients/menus/menu_ingredients/cafe tables, cashier history rows (session/TerminalIdentity-bound), deterministic receipt-token factory, and `CashierHistory` synthetic session IDs. Settings/users stay with their existing seeders. QRIS proof upload/rejection states are not generated because `UploadQrisProofAction` requires an HTTP `Request`/`UploadedFile` and storage I/O; pending QRIS is seeded with `qris_status=null`, accepted QRIS processing/completed with `qris_status='accepted'`.
- **`seedInitialBatches` rule**: creates every batch via `BatchLifecycleService::createBatch()` and supplier payments via `recordSupplierPayment()`, never direct `ingredient_batches`/`stock_movements` inserts.

## 5. Audit empirical checks — before vs after

Original audit report snapshot `e588f0f1`: **2 High / 12 Medium**.
Phase-2 base commit `fa098df6` (before this change) already fixed H2, M9, M10 and M12; remaining before phase 2: **1 High / 9 Medium** (H1; M1–M8, M11).

After phase 2 against fresh `migrate:fresh --seed` (`demo-final.sqlite`, 1,214 orders, 4,871 items, 12,539 stock movements, 2,337 reservations, 161 order_payments, 52 batch_payments, 9 stock_adjustments):

| Finding | Original observed (audit report) | New seed observed | Status |
|---|---:|---:|---|
| H1 only completed deducted stock / non-production trigger matrix | 226 orders missing expected sale movements | 0 missing expected deductions; 0 ledger mismatches (`movement sum = batch sum`, `after = before + change`) | Fixed |
| H2 Production/Android seeder resets customized settings/owner | settings reset on rerun | Not touched by phase 2; verified fixed in base `fa098df6` by `SeederSafetyTest` | Fixed in base |
| M1 movements missing attribution | 6,507 sale missing, 204 purchase null, all adj null | 0 null `source_type`, 0 sale missing `order_item_id`/`order_item`, 0 purchase missing `batch_addition`, 0 adjustment missing `stock_adjustment` | Fixed |
| M2 impossible order states | 59 QR pay_later; 220 QR table null; 293 cashier table; 234 QR name null; 72 pending QR with cashier; 214 QRIS not accepted | 0 / 0 / 0 / 0 / 0 / 0 | Fixed |
| M3 completed pay_later `processed_at` set / completed before payment | 56/56 processed_at; 53/56 completed < payment | 0 pay_later processed_at; 0 completed before active payment; `completed_at` = payment time | Fixed |
| M4 future/backdated timestamps | 90/172 future batch payments; 6 payment before receipt; 2 future order payments; 5 future terminal order timestamps | 0 future batch/order/void/adjustment timestamps; 0 payment before receipt/order; all <= run time | Fixed |
| M5 cost jitter snapshot ±10% | 4,538/4,542 items differ from menu cost | 0 item cost mismatch (app snapshots exact `menus.cost_price`) | Fixed |
| M6 expired stock sales / expired initial stock | 5 batches expired at run; 26 sales after expiry; long run 216 expired / 64 sales after expiry | 0 expired at seed start; 0 negative movements after batch expiry; 28 expired batches retain leftover stock only (never sold; allowed app state until waste adjustment) | Fixed |
| M7 adjustment semantics | 12 adjustments: positive decrease, global codes, 10 zero-cost paid increase batches, null source | 9 adjustments: 4 signed-negative decreases / 5 increases, per-date `ADJ-DDMMYY-N` codes match date, 0 zero-cost paid batches, all source attributed, before+quantity=after | Fixed |
| M8 no stock reservations | 0 reservation rows for QR orders | 2,337 reservations (2,119 consumed / 218 released; 0 missing for QR; 0 non-QR), 0 active expired | Fixed |
| M9 AndroidSeeder no profile guard | creates admin on vps production | Fixed in base `fa098df6` (`SeederSafetyTest`) | Fixed in base |
| M10 OrderFactory wrong code format | `ORD-20261214-0001` | Fixed in base `fa098df6` (`FactoryValidityTest`) | Fixed in base |
| M11 OrderFactory unreachable/inconsistent states | random status/method, no timestamps, payLater contradictions | Still present in `database/factories/OrderFactory.php` (reset by phase-2 hard limits: factories owned by another lane) | **Open – factory-only** |
| M12 factories fail standalone (NOT NULL fields) | User/Ingredient/IngredientBatch factories fail | Fixed in base `fa098df6` (`FactoryValidityTest`); unfixed dead/incomplete `OrderItemFactory`/`MenuIngredientFactory`/`CafeTableFactory` are Low L8 outside scope | Fixed in base |

**Counts:** original report **2 High / 12 Medium** → phase-2 base **1 High / 9 Medium** → after phase 2 **0 High / 1 Medium** (M11, factory-only, not in allowed phase-2 files). Additional low items fixed incidentally: L3 (`order_payments.cashier_id` populated), L5 partial (`stock_reservations` explicitly truncated first), L6 (`processed_by` stays null), L7 (single-cashier shifts non-overlapping / opaque session IDs), L4 partial (standalone admin fallback). L1/L2/L8/L9 remain out of scope; L2 deterministic receipt token deliberately retained for `SeedCorrectnessTest` reproducibility.

## 6. Verification commands run

- `php -l database/seeders/DemoCafeSeeder.php app/Services/Orders/CustomerOrderPlacement.php tests/Feature/Seeding/DemoScenarioTest.php` → OK
- `php vendor/bin/pint --test database/seeders/DemoCafeSeeder.php app/Services/Orders/CustomerOrderPlacement.php tests/Feature/Seeding/DemoScenarioTest.php` → passed
- `php vendor/bin/pint --test` (whole tree) → fails only on pre-existing unrelated files (`app/Providers/NativeServiceProvider.php`, `packages/libsql-laravel/**`, `tools/*`); none of the phase-2 files.
- `bash tools/check-tests.sh` → `check-tests: OK`
- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Seeding tests/Feature/Customer tests/Feature/Order --colors=never` → **OK (166 tests, 1587 assertions)**, DemoScenario slice 438 orders / 23.91 s.
- `php artisan public_ids:verify` against fresh seeded throwaway DB → `public_ids:verify OK: 0 NULL public_id across 14 tables.`
- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Architecture/LayerBoundaryTest.php --filter='env_reads_are_limited'` → OK (env baseline still 4 in DemoCafeSeeder).
