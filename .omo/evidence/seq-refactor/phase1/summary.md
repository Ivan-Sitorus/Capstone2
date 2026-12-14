# Phase 1 — request-free order write use-case services

Branch: `modernization/integration`

## New services

### `App\Services\Orders\CustomerOrderPlacement`

```php
public function place(array $data): Order
```

Input keys: `customer_name` (string), `phone` (`?string`), `table_code` (`?string`),
`has_discount_access` (`bool`, default false), `items` (`list<array{menu_id, quantity}>`).

Owns the former `PlaceCustomerOrderAction` domain logic verbatim:

- opportunistic expired-reservation release and stale-draft reaping;
- table resolution (session table wins, else `table_code` lookup) with the same
  `ValidationException` message/key (`table_code` → `Meja tidak valid. Silakan scan ulang QR meja.`);
- `CustomerSession::bindTable` and session draft replacement (release reservation,
  delete previous Draft, forget ids after commit);
- transaction (3 attempts) creating the Draft QR order, building lines,
  aggregate stock check (`ValidationException` `items` → `Stok habis`), bulk item
  insert with `PublicId`, stock reservation, total update;
- `MenuUnavailableException` passes through unchanged;
- `CustomerSession::bind` + `CustomerSession::rememberOrder` after commit.

### `App\Services\Orders\CashierOrderPlacement`

```php
public function place(array $data, ?int $cashierId = null): Order
```

Input keys: `payment_method` (string), `customer_name` (`?string`), `phone` (`?string`),
`has_discount_access` (`bool`, default false), `items` (`list<array{menu_id, quantity}>`).

Owns the former `PlaceCashierOrderAction` domain logic verbatim: opportunistic
maintenance, single transaction, cashier order creation (`Pending`, or `Unpaid`
for `pay_later`), line building, aggregate stock assertion
(`InsufficientStockException` passes through), bulk item insert with `PublicId`,
total update, `InventoryService::processSaleForOrder`.

### `App\Services\Orders\OrderPaymentChoice`

```php
public function chooseCash(Order $order): ?string   // order_code on success, null on conflict/non-draft
public function chooseQris(Order $order): ?Order    // refreshed Order on success, null on conflict/non-draft
```

Owns the conditional draft→pending transitions: cash keeps
`Order::retryOnCodeCollision` + transaction + generated `order_code`; QRIS keeps
the single conditional update and refreshes the order on success.

## Action → service mapping

| Action | Input still handled by action | Service call | HTTP output (unchanged) |
|---|---|---|---|
| `PlaceCustomerOrderAction::handle(Request)` | `phone`/`customer_phone` merge, inline validation rules + messages, input extraction | `CustomerOrderPlacement::place($data)` | `201` JSON: `id`, `public_id`, `order_id`, `order_code`, `total_amount` |
| `PlaceCashierOrderAction::handle(StoreOrderRequest)` | keeps `StoreOrderRequest` contract, reads same request properties, `Auth::id()` | `CashierOrderPlacement::place($data, Auth::id())` | same array: `id`, `public_id`, `order_id`, `order_total`, `order_code` |
| `ChooseCashAction::handle(Order)` | none (HTTP adapter only) | `OrderPaymentChoice::chooseCash($order)` | `200` `{"message":"ok","order_code":...}` or `409` `{"message":"Status pesanan tidak valid."}` |
| `ChooseQrisAction::handle(Order)` | QRIS settings cache/`asset()` payload shaping | `OrderPaymentChoice::chooseQris($order)` | `200` `qris_image`, `qris_name`, `total_amount` or `409` same message |

Controllers, routes, status codes, response keys, validation messages, and
exception types are unchanged. `UploadQrisProofAction` was left request-coupled
(explicitly out of scope for this phase).

## Tests

New direct-service seam tests (no `Request` passed):

`tests/Feature/Order/OrderUseCaseServicesTest.php` — 4 tests, 24 assertions
(customer placement, cashier placement, cash choice, QRIS choice).

Verification:

- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Customer tests/Feature/Order tests/Feature/Cashier tests/Feature/Receivable --colors=never`
  → **OK (187 tests, 1557 assertions)**
- `php vendor/bin/phpunit -c phpunit.memory.xml tests/Feature/Stock/AggregateOrderStockTest.php tests/Feature/Architecture/LayerBoundaryTest.php --colors=never`
  → **OK (20 tests, 341 assertions)**
- `php -l` on all changed files → no syntax errors
- `php vendor/bin/pint --test` on all changed files → passed
- `bash tools/check-tests.sh` → `check-tests: OK` (exit 0)
- `php artisan route:list --json > /dev/null` → exit 0
