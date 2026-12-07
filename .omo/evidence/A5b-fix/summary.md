# A5b fix — WhatsApp link 500 + memory test seed window

Branch: `modernization/integration`
Scope: `CashierOrderController` missing import, A5b waiver replacement, `phpunit.memory.xml` seed window.

## 1. DEFECT 1 — confirmed failure before the fix

Route: `POST kasir/pesanan/{order}/whatsapp-link` (`kasir.order.whatsapp-link`)
→ `App\Http\Controllers\Cashier\CashierOrderController@whatsappLink`.

The controller type-hinted `WhatsAppReceiptService` but the file had no
`use App\Services\WhatsAppReceiptService;`. Laravel resolved the parameter
relative to the controller namespace, producing a 500 before the method body
ran.

Reproduction (new real test, authorized cashier, feature flag on):

```
php vendor/bin/phpunit --configuration phpunit.memory.xml \
  tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php \
  --filter whatsapp_link_route --colors=never
```

Result (full log: `before-failure.log`):

```
FF.                                                                 3 / 3 (100%)

There were 2 failures:

1) ...CashierOrderEndpointsCoverageTest::test_whatsapp_link_route_returns_a_link_for_an_authorized_cashier
Expected response status code [200] but received 500.
Failed asserting that 500 is identical to 200.

The following exception occurred during the last request:

ReflectionException: Class "App\Http\Controllers\Cashier\WhatsAppReceiptService" does not exist
in vendor/laravel/framework/src/Illuminate/Routing/ResolvesRouteDependencies.php:88
Stack trace:
#0 vendor/laravel/framework/src/Illuminate/Routing/ResolvesRouteDependencies.php(88): ReflectionClass->__construct('App\\Http\\Contro...')
#1 ...ResolvesRouteDependencies.php(51): ControllerDispatcher->transformDependency(...)
#2 ...ResolvesRouteDependencies.php(30): ControllerDispatcher->resolveMethodDependencies(...)
#3 vendor/laravel/framework/src/Illuminate/Routing/ControllerDispatcher.php(59): ControllerDispatcher->resolveClassMethodDependencies(..., 'whatsappLink')
#4 vendor/laravel/framework/src/Illuminate/Routing/ControllerDispatcher.php(40): ControllerDispatcher->resolveParameters(...)

Tests: 3, Assertions: 3, Failures: 2.
```

The second failure was the invalid-phone branch of the same route (also 500
before the fix).

### Root cause

Missing import in `app/Http/Controllers/Cashier/CashierOrderController.php`.
`ReflectionParameter::getType()` yielded the relative name
`App\Http\Controllers\Cashier\WhatsAppReceiptService`; the class does not
exist, so route dependency resolution threw `ReflectionException` (HTTP 500).

### Fix

```diff
 use App\Services\OrderProcessingService;
 use App\Services\Orders\OrderTransitionException;
 use App\Services\ReceivableService;
+use App\Services\WhatsAppReceiptService;
 use App\Support\Feature;
```

One import line, matching the controller's existing import style. No inline
FQCN and no other controller change.

## 2. A5b waiver replaced with real assertions

`tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php`:

- Removed `test_whatsapp_link_route_dependency_waiver()` and its
  `issue: A5b-whatsapp-import` / `expires: 2027-01-31` metadata.
- Added `test_whatsapp_link_route_returns_a_link_for_an_authorized_cashier()`:
  authorized cashier POSTs `0812-3456-7890`, expects `200`,
  JSON shape `{wa_link}` and the exact normalized
  `https://wa.me/6281234567890?text=...` value.
- Added `test_whatsapp_link_route_rejects_an_invalid_phone()`: expects `422`
  with exact payload `{"message":"Invalid phone number: 123"}`.

## 3. DEFECT 2 — memory runner seed window bounded

`phpunit.memory.xml` had no `SEED_*` env values, so
`CashierCustomerPagesSmokeTest` seeded the seeder defaults (2025-01-01 → today,
~70k orders). Added the same bounded window as `phpunit.xml`:

```diff
         <env name="QUEUE_CONNECTION" value="sync" force="true"/>
+        <env name="SEED_START_DATE" value="2026-09-01" force="true"/>
+        <env name="SEED_END_DATE" value="2026-09-05" force="true"/>
+        <env name="SEED_ORDERS_PER_DAY" value="3" force="true"/>
         <env name="SESSION_DRIVER" value="array" force="true"/>
```

Database strategy unchanged (`DB_DATABASE=:memory:`). The three values are
byte-for-byte the values in `phpunit.xml`.

Empirical check with a temporary probe test, run under `phpunit.memory.xml`,
seeding via `$this->seed()` and printing `Order::count()`:

```
SEEDED_ORDERS=15
OK (1 test, 1 assertion)
Time: 00:04.093
```

15 = 5 days × 3 orders/day, i.e. the bound is actually applied.
The probe file was deleted after the run; log: `seed-probe.log`.

## 4. Verification commands and results

All run on `modernization/integration` with the working tree described above.

| # | Command | Result |
|---|---------|--------|
| 1 | `php -l app/Http/Controllers/Cashier/CashierOrderController.php` | No syntax errors |
| 2 | `php -l tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php` | No syntax errors |
| 3 | `php vendor/bin/phpunit --configuration phpunit.memory.xml tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php --colors=never` | OK (10 tests, 31 assertions) |
| 4 | `php vendor/bin/phpunit tests/Quality --colors=never` | OK (23 tests, 132 assertions), 0 skipped — log `quality-after.log` |
| 5 | `php vendor/bin/phpunit tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php --filter whatsapp --colors=never` | OK (5 tests, 9 assertions) — log `whatsapp-tests-after.log` |
| 6 | `php vendor/bin/phpunit tests/Feature/Cashier tests/Feature/Order --colors=never` | OK (87 tests, 753 assertions) — log `feature-cashier-order.log` |
| 7 | `php vendor/bin/phpunit --configuration phpunit.memory.xml tests/Feature/Admin/Smoke/CashierCustomerPagesSmokeTest.php --colors=never` | OK (1 test, 1 assertion), 4.529s — log `smoke-memory-after.log` |
| 8 | `vendor/bin/pint --test app/Http/Controllers/Cashier/CashierOrderController.php tests/Quality/CriticalPath/CashierOrderEndpointsCoverageTest.php` | `{"tool":"pint","result":"passed"}` |
| 9 | `php artisan route:list --name=kasir.order.whatsapp-link` | Shows the single `POST kasir/pesanan/{order}/whatsapp-link › Cashier\CashierOrderController@whatsappLink` |
| 10 | `php artisan route:list --json` filtered for `whatsapp` | Only the `GET admin/pengaturan-struk-dan-whatsapp` Filament settings page (does not use the service) and `kasir.order.whatsapp-link` |
| 11 | `grep -rn "WhatsAppReceiptService" app/Http app/Services routes/` | Only `CashierOrderController`, the service itself, and the test imports; no other controller/route references the service |

Full-suite was **not** run; it will be re-run after the Laravel upgrade.

## 5. Out-of-scope observation

`phpunit.sqlite.xml` is documented as a legacy alias whose `<php>` block should
match `phpunit.memory.xml`, and it also lacks the `SEED_*` values. It was not
edited because the task allowlist covers only `phpunit.memory.xml`. If
`phpunit.sqlite.xml` remains in use (`composer test:sqlite`), it needs the same
three lines in a follow-up.
