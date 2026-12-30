# k6 load testing (P10-03)

Two scenarios, deliberately kept separate because they answer different
questions:

| Script | Target | What it is | What it is **not** |
|---|---|---|---|
| [`read-load.js`](read-load.js) | Deployed Vercel site | Small read-only sample: 10 VUs / 60 s against two public GET routes | A capacity or concurrency proof; Vercel Hobby quotas are shared |
| [`order-burst.js`](order-burst.js) | Local `php artisan serve` | Authenticated 100-order burst (10 VUs × 10 orders) | A concurrency proof; the PHP built-in server is single-process |

Install k6 portably on Windows (no admin):

```powershell
# Download the official Windows amd64 zip from
# https://github.com/grafana/k6/releases and extract it outside the repo.
# This run used C:\dev\toolchains\k6\k6.exe:
C:\dev\toolchains\k6\k6.exe version
# k6.exe v2.4.0 (commit/dd9395906d, go1.26.11, windows/amd64)
```

Install via `winget`/`brew` also works, but the recorded P10-03 run used the
portable zip above.

## Scenario A — read load against Vercel

Targets (both public, no authentication, no writes):

- `GET /kasir/login` — Inertia login page
- `GET /mining/health` — data-mining health JSON

```bash
C:\dev\toolchains\k6\k6.exe run \
  -e BASE_URL=https://capstone2-p604-smoke.vercel.app \
  --out json=.omo/evidence/P10-03/scenario-a-raw.json \
  --summary-export=.omo/evidence/P10-03/scenario-a-summary.json \
  k6/read-load.js
```

- Load: 10 constant VUs for 60 s, ~0.5 s think time per iteration.
- Threshold: `http_req_failed < 1%` (any 4xx/5xx, including a quota response,
  fails it).
- The summary is configured with `summaryTrendStats` so p50/p95/p99 are
  printed for both `http_req_duration` and the per-target trends
  (`read_login_duration`, `read_health_duration`).

**Honest label:** WAN from Indonesia to a Vercel Hobby deployment. Hobby
function, bandwidth and observability quotas are shared with all other traffic
on the account, and cold starts show up in the tail. Treat the result as a
small read smoke test, not a capacity benchmark.

## Scenario B — authenticated order burst against a local server

This is a **single-process baseline**, not a concurrency proof. The PHP
built-in server handles one request at a time, so 10 k6 VUs are serialized by
the server. The numbers describe one PHP process on this workstation.

### 1. Seed the disposable DB

```bash
APP_PROFILE=vps \
DB_CONNECTION=sqlite \
DB_DATABASE=database/k6-p10.sqlite \
QUEUE_CONNECTION=sync \
CACHE_STORE=array \
SESSION_DRIVER=database \
SESSION_SECURE_COOKIE=false \
DEMO_PASSWORD=password \
SEED_START_DATE=2026-12-05 \
SEED_ORDERS_PER_DAY=2 \
php artisan migrate:fresh --seed --force
```

`SEED_START_DATE`/`SEED_ORDERS_PER_DAY` keep the demo dataset small. The test
then adds a large far-future batch per ingredient so the 100-order burst cannot
run out of stock:

```bash
php -r '
$p = new PDO("sqlite:database/k6-p10.sqlite");
$now = date("Y-m-d H:i:s");
$stmt = $p->prepare("INSERT INTO ingredient_batches
    (ingredient_id, quantity, expiry_date, received_at, batch_code,
     allow_expired_usage, initial_quantity, supplier_name, total_cost,
     payment_status, created_at, updated_at, public_id)
    VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)");
foreach ($p->query("SELECT id FROM ingredients") as $r) {
    $stmt->execute([$r[0], 1000000, "2031-12-31", $now, "K6-".$r[0],
        1000000, "k6-seed", 0, "paid", $now, $now, bin2hex(random_bytes(10))]);
}
'
```

The DB is disposable and git-ignored (`database/*.sqlite*`); delete it after
the run.

### 2. Start the single-process server on port 8011

```bash
APP_PROFILE=vps \
DB_CONNECTION=sqlite \
DB_DATABASE=database/k6-p10.sqlite \
QUEUE_CONNECTION=sync \
CACHE_STORE=array \
SESSION_DRIVER=database \
SESSION_SECURE_COOKIE=false \
php -d variables_order=EGPCS artisan serve \
  --host=127.0.0.1 --port=8011 --no-reload
```

`variables_order=EGPCS` + `--no-reload` are needed because Laravel's
`ServeCommand` forwards only a whitelist of environment variables to its PHP
built-in-server child. Without them the inline DB overrides are stripped and
the child can pick up `.env.local` instead of `.env`. The server is still the
ordinary single-process `php artisan serve`; do **not** set
`PHP_CLI_SERVER_WORKERS`.

### 3. Run the burst

```bash
C:\dev\toolchains\k6\k6.exe run \
  -e BASE_URL=http://127.0.0.1:8011 \
  --out json=.omo/evidence/P10-03/scenario-b-raw.json \
  --summary-export=.omo/evidence/P10-03/scenario-b-summary.json \
  k6/order-burst.js
```

- Shape: 10 VUs × 10 iterations, `per-vu-iterations`, `maxDuration=20m`.
- Each VU: `GET /kasir/login` → extract `XSRF-TOKEN` → `POST /kasir/login`
  (JSON, `X-XSRF-TOKEN`) → `GET /kasir/pesanan-baru` to prove the session →
  ten `POST /kasir/pesanan-baru` calls.
- VUs are spread across the three seeded cashier accounts
  (`kasir@`, `siti@`, `budi@minepos.com`), all with the demo password
  (`password` by default, or the `DEMO_PASSWORD` used for seeding). A
  successful login clears its own limiter key; spreading the VUs avoids a
  failed-login retry exhausting one account. Set `-e KASIR_EMAIL=...` to force
  a single account (not recommended for 10 VUs).
- k6 2.4 clears the VU cookie jar at the start of every iteration. The script
  therefore keeps the raw `minepos-session` and `XSRF-TOKEN` values in
  module-level variables and sends them explicitly after the first login.
  Without that, only the first order per VU succeeds and every later order
  returns `419 Sesi Kedaluwarsa`.
- The order POST does not follow redirects: success is a `302` to
  `/kasir/pesanan-baru`; `419` (CSRF/session), `422` (validation), `5xx` and a
  `SQLITE_BUSY`/`database is locked` body are failures.
- Thresholds: `http_req_failed < 1%` and `order_error_rate < 1%`.
- Client-observed latency under 10 concurrent VUs includes queue wait at the
  single PHP process; the 1-VU preflight measured about 5 s of service time per
  order. Report throughput and that caveat together, not p95 alone.
- Custom metrics: `orders_created`, `order_duration`, `login_duration`,
  `sqlite_busy_responses`, `server_error_responses`.

### 4. Verify and clean up

```bash
# Count the delta, not the absolute count: the seed already contains orders.
php -r '$p=new PDO("sqlite:database/k6-p10.sqlite"); echo $p->query("select count(*) from orders")->fetchColumn(), PHP_EOL;'

# Stop the server, then:
rm -f database/k6-p10.sqlite
```

The expected delta is exactly **100** if every attempt succeeded; otherwise
record the exact successful count and why the rest failed. The evidence summary
for P10-03 records both the DB delta and the response/log scan.

## What each scenario actually proves

- **Scenario A** proves the two public endpoints stayed reachable and returned
  `200` at a small, fixed read rate over 60 s, and records the WAN latency
  distribution from this client. It says nothing about writes, authenticated
  pages, database contention, or Vercel capacity under production traffic.
- **Scenario B** proves the cashier login/CSRF/session path works under 100
  sequential order attempts and that the local SQLite DB accepts the successful
  writes without `SQLITE_BUSY`. Because the server is single-process, it does
  **not** prove concurrent order throughput; a multi-worker deployment or Turso
  has different locking/network behavior.

## Legacy scripts

`k6/cashier/**` and `k6/customer/**` predate P10-03 and are not used by it.
The two smoke scripts were aligned with the current routes on 2026-12-17:
`k6/cashier/smoke.js` uses `/kasir/dasbor` and appends the UUID detail URL
`/kasir/pesanan/{public_id}` only when `K6_ORDER_PUBLIC_ID` is set, while
`k6/customer/smoke.js` uses the canonical `/pelanggan?meja=` entry and the
unified `/pesanan/{public_id||order_id}` page (no removed status route). The
other load/stress/spike/store scripts under `k6/cashier/**` and
`k6/customer/**` remain historical, may still reference old `/cashier/...`
routes or an outdated auth helper export, are left untouched, and must not be
cited as P10-03 evidence.
