# k6 load testing

Every scenario defines `thresholds`, so `k6 run` exits non-zero when latency or
the error rate exceeds its budget. Export raw results to
`.omo/evidence/testing/<date>/` for release evidence.

## Prerequisites

```bash
# Windows
winget install k6
# macOS
brew install k6
# Debian/Ubuntu: https://k6.io/docs/get-started/installation/
```

Start the app (`php artisan serve`, default `http://localhost:8000`) or point
`BASE_URL` at a deployed environment.

## Environment variables

| Variable | Default | Used by |
|---|---|---|
| `BASE_URL` | cashier `http://localhost:8000`, customer hosted demo | all scripts |
| `KASIR_EMAIL` | `kasir@minepos.com` | `cashier/auth.js` |
| `KASIR_PASSWORD` | `password` | `cashier/auth.js` |
| `TABLE_IDS` | `1,2,3,4,5` | `customer/helpers.js` |
| `MENU_IDS` | `1,2,3,4,5` | `customer/helpers.js` |

## Commands

```bash
# Cashier
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/smoke.js
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/load.js
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/stress.js
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/spike.js
k6 run -e BASE_URL=http://localhost:8000 k6/cashier/order-flow.js

# Customer
k6 run -e BASE_URL=http://localhost:8000 k6/customer/smoke.js
k6 run -e BASE_URL=http://localhost:8000 k6/customer/load.js
k6 run -e BASE_URL=http://localhost:8000 k6/customer/stress.js
k6 run -e BASE_URL=http://localhost:8000 k6/customer/spike.js

# Evidence export
k6 run --out json=.omo/evidence/testing/k6-cashier-load.json \
  -e BASE_URL=http://localhost:8000 k6/cashier/load.js
```

## Thresholds

| Script | p95 latency | Error rate | Notes |
|---|---|---|---|
| `cashier/smoke.js` | < 3000 ms | < 1% | Login + dashboard/order pages |
| `cashier/load.js` | < 7000 ms | < 5% | Normal operating load |
| `cashier/stress.js` | < 5000 ms | < 10% | Sustained high load |
| `cashier/spike.js` | < 8000 ms | < 15% | Sudden burst |
| `cashier/order-flow.js` | create < 4000 ms, status < 2000 ms | < 5% | End-to-end order flow |
| `customer/smoke.js` | < 3000 ms | < 1% | Menu + identity |
| `customer/load.js` | < 8000 ms | < 25% | Menu < 7000 ms, order < 10000 ms |
| `customer/stress.js` | < 5000 ms | < 10% | Menu/order/history budgets |
| `customer/spike.js` | < 8000 ms | < 15% | Burst, order success > 80% |

Release budgets are stricter (p95 order < 1 s, error rate < 1% on LAN). The
values above are regression guards for shared CI/dev machines.
