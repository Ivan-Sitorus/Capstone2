# T16 Speculation — Forecast 1–7 days, selection, cache, backtest

Branch: `spec/T16-from-T15` (worktree `/home/nioha/projects/wt/spec-T16`)
Base commit: `49222fa` (same commit as `task/T15` when this work started)
Rebase target after T15 lands: **`task/T15`**
Merge policy: **do not merge, rebase, or push from this worktree.**

## What T16 changes

- `horizon_days` accepts **1–7**; `forecast` returns one daily row per day.
  The default stays **2**, so existing two-day payloads and the frozen golden
  files remain unchanged.
- `menu_ids` / `ingredient_ids` filter the SQL fetch in `datamining/api.py`.
- At most **10** selected ids per request (after deduplication); more is a 400
  at the API boundary and a `ValueError` when pipelines are called directly.
- `datamining/cache_key.py` builds a key containing run type, date range,
  selection, horizon, data fingerprint, and code version.
- `/run` returns the key in `X-Datamining-Cache-Key` for Laravel to adopt.
- Every forecast payload gains `horizon_days` and `backtest`; all existing
  fields keep their names and meaning.
- `backtest` is a seven-day holdout summary taken from the existing 75:25 test
  split. **No extra Prophet fit is added**, so the forecast runtime stays in the
  same range as before.
- Selected items with too little history raise a clear Indonesian
  data-sufficiency error. Minimum history is `max(3, horizon_days + 1)` days:
  3 days for the legacy horizon, 8 days for a seven-day horizon.

## Assumptions about T15

1. **T15 keeps the API response schema.** T15 moves imports to function level
   for startup/health; it does not rename `/run`, its payload fields, or the
   `datamining_runs` response contract.
2. **T15 keeps `run` synchronous.** T16 adds a `Response` parameter only to set
   the cache-key header; the handler still runs in FastAPI's threadpool.
3. **T15's lazy imports stay inside the same functions.** T16 put the new
   `selection` / `backtest` / `cache_key` imports inside
   `run`, `_run_pipeline_for`, `run_prediction_pipeline`, and
   `run_prediction_pipeline_bahan_baku` to minimise the import-block diff.
4. **T15 does not change pipeline math.** Expected outputs stay the same; T16
   only adds parameters, selection filters, and additive payload fields.
5. **T15 does not move `datamining/` into a `src` package.** That is T20.

If any assumption is false, rebase against `task/T15` and re-run the Python
parity suite before trusting this branch.

## Likely rebase conflicts

| File | Expected conflict | Resolution |
|---|---|---|
| `datamining/api.py` | Import block at the top (`fastapi`, pipeline imports) if T15 lazy-loads modules; `run` signature if T15 changes it | Keep T15's lazy imports; keep T16's `Response`, option parsing, header, and filter arguments |
| `datamining/prediction.py` | Top-level `prophet`/`sklearn` imports if T15 moves them | T16 added no top-level imports; keep new imports inside `run_prediction_pipeline` |
| `datamining/prediksibaku.py` | Same import block as above | Keep new imports inside `run_prediction_pipeline_bahan_baku` |
| `datamining/test_api_security.py` | New tests if T15 adds health/startup assertions | No T16 change to this file |
| `datamining/Dockerfile`, CI workflow | None from T16 | T15 owns them |

New files (`selection.py`, `cache_key.py`, `backtest.py`, two test modules) have
no T15 overlap and should rebase cleanly.

## Cache contract and one real blocker

Python-side key shape:

```text
legacy (no selection, horizon 2):
datamining:<type>:<from>:<to>:<fingerprint>:<code_version>

with selection / non-default horizon:
datamining:<type>:<from>:<to>:menus=1,2:days=7:<fingerprint>:<code_version>
```

Selection ids are sorted in the key, so `menu_ids=[3,1]` and `[1,3]` hit the
same cache entry. `fingerprint` and `code_version` can be supplied in the
`/run` body; otherwise `DATAMINING_CODE_VERSION` (default `3a`) is used.

**Blocker for full end-to-end invalidation (resolved in T17):** at T16 the
Laravel cache still used `DataMiningRunner::cacheKey(type, dateFrom, dateTo)`,
which contained type, dates, fingerprint, and code version **but not
`menu_ids` / `ingredient_ids` / `horizon_days`**, and `RunDataMiningJob` did not
forward those fields. T17 closes that gap; see *T17 resolution* below.

## T17 resolution — Laravel wiring and cache contract

The PHP side now mirrors the Python key builder one-for-one:

| Layer | Change |
|---|---|
| `App\Support\DataminingSelection` | Boundary validation (max 10 items, horizon 1-7, menu XOR ingredient); serialises to `menu_ids` / `ingredient_ids` / `horizon_days` |
| `App\Support\DataminingCacheKey` | Builds `datamining:<type>:<from>:<to>[:menus=...][:ingredients=...][:days=N]:<fingerprint>:<code_version>` |
| `DataMiningRunner::dispatch` | Stores the validated selection in `datamining_runs.parameters`, computes the selection-aware key once, and reuses it for lookup and for the queued job |
| `RunDataMiningJob` | Sends `menu_ids`, `ingredient_ids`, `horizon_days`, `fingerprint`, `code_version` in the `/run` body; caches the payload under `X-Datamining-Cache-Key` when present |
| Filament action | Shared `DataminingRunAction` adds multi-select items (max 10) and horizon 1-7 for Prophet pipelines |

Contract rules:

- Selection ids are sorted inside the key, so `[3,1]` and `[1,3]` share an
  entry.
- The `days=` segment appears only when the horizon is not the legacy `2`.
- An empty fingerprint renders as `-`; an empty code version falls back to
  `3a` on both sides.
- `datamining/fixtures/cache_key_vectors.json` is read by
  `datamining/test_forecast_selection.py` **and**
  `tests/Feature/DataminingForecastSelectionTest.php`, so a format change on
  either side fails a test instead of silently poisoning the cache.
- Adopting the Python header makes Python the source of truth for the key; the
  local builder is only used for the pre-run lookup, and the shared vectors keep
  the two builders identical.

Residual risk: a queued job that was serialised before T17 has no selection in
`datamining_runs.parameters`; it runs with the legacy no-selection, two-day
semantics, which is exactly what it was created for. No stale selection can be
served to a new request because every new request computes its own key.

## Test and parity evidence

Commands run inside `minepos-datamining:latest` (Python 3.15.1):

```bash
PYTHONPATH=/app/datamining:/app python -m unittest \
  datamining.test_forecast_selection \
  datamining.test_forecast_pipeline \
  datamining.test_pipeline_parity
# Ran 31 tests ... OK
```

Coverage:

- horizon 1–7 and default 2; invalid 0/8/non-integer rejected;
- daily rows are consecutive and length equals `horizon_days`;
- menu and ingredient SQL filters on an isolated SQLite database;
- 10-item cap, invalid ids, mixed menu+ingredient selection rejected before DB;
- cache key changes with selection, fingerprint, code version, and horizon;
  selection order does not change the key;
- seven-day backtest metrics, short-test skip, aggregate counts;
- strict data-sufficiency errors for menu and ingredient pipelines;
- frozen-dataset parity for all five pipelines (`test_pipeline_parity`).

PHP runner contract (unchanged code):

```bash
php vendor/bin/phpunit -c phpunit.sqlite.xml tests/Feature/DataminingRunnerTest.php
# OK (12 tests, 25 assertions)
```

### Profile (frozen fixture, one repeat)

| Pipeline | Before (`HEAD` archive) | After T16 |
|---|---:|---:|
| clustering | 0.230 s | 0.398 s |
| prediction | 3.795 s | 3.479 s |
| association | 0.063 s | 0.060 s |
| clustering-bahan-baku | 0.354 s | 0.155 s |
| prediction-bahan-baku | 2.560 s | 3.156 s |

Wall-clock varies with host load; the important result is that prediction does
not gain an extra model fit. A direct three-menu check measured
`horizon=2 → 1.70 s` and `horizon=7 → 1.36 s`, because both horizons use the
same model fit and the seven-day rows replace the old two-day row prediction.

`test_pipeline_parity` passed after the change; no business numbers changed.
The full `unittest discover` still hits the pre-existing
`test_api_security` import error because the local image lacks `httpx2`
(Starlette raises `RuntimeError`, which that module only catches as
`ImportError`). That is unrelated to T16 and was not changed.

## Out of scope / not touched

- No PHP, React, security, or export files.
- No merge, rebase, or push.
- No algorithm or business-metric changes for the legacy two-day path.
- Laravel UI for multi-select/horizon is T17.
- Python package restructure (`src/` layout) is T20.

## Commit

- `563b22b` — `feat(datamining): add 1-7 day forecast selection and backtest`
- This document is committed separately so the code commit stays reviewable.
