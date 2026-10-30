# T20 Speculation — Python package restructure (`datamining/src/minepos_mining`)

Branch: `spec/T20-from-T17` (worktree `/home/nioha/projects/wt/spec-T20`)
Base commit: `abe9f58` (same commit as `task/T17` when this work started)
Rebase target after T17 lands: **`task/T17`**
Merge policy: **do not merge, rebase, or push from this worktree.**

## What T20 changes

The flat `datamining/*.py` modules become one importable package under
`datamining/src/minepos_mining`, with the API, SQL, and pipeline layers
separated:

```text
datamining/
├── pyproject.toml                 # src layout, package metadata, pytest paths
├── requirements.txt / .in         # unchanged hashed lock (image source of truth)
├── Dockerfile                     # CMD minepos_mining.api:app
├── src/minepos_mining/
│   ├── api/
│   │   ├── __init__.py            # builds `app`; reload re-reads env
│   │   ├── main.py                # create_app(): FastAPI + CORS + routers
│   │   ├── dependencies.py        # require_api_key
│   │   └── routers/{health,run}.py
│   ├── config.py                  # env names, allowlist parsing, API key
│   ├── db/{__init__,adapters,queries}.py
│   ├── pipelines/                 # algorithm code, unchanged math
│   │   ├── clustering.py          # run_pipeline (was api.py)
│   │   ├── prediction.py, prediksibaku.py, association.py, bahanbaku.py
│   │   ├── kmeans_utils.py, backtest.py
│   │   └── __init__.py            # load("prediction") lazy importer
│   ├── repositories/{orders,ingredients,runs}.py
│   ├── schemas/{requests,responses}.py
│   └── services/{runner,selection,cache_key}.py
├── fixtures/                      # frozen golden data (unchanged)
├── test_*.py                      # unchanged assertions, new import paths
└── make_parity_*.py, profile_pipeline.py, benchmark_imports.py (dev tools)
```

Entry point: `uvicorn minepos_mining.api:app`. `import minepos_mining.api`
still loads no pandas/numpy/sklearn/Prophet/mlxtend/matplotlib, so `/health`
and startup stay cheap; pipelines are imported through `pipelines.load()` only
when a run executes.

Layer split rules applied:

- routers parse and answer; no SQL, no pipeline imports beyond `services.runner`
- `schemas/requests.py` owns the `/run` contract (validation + cache key)
- `repositories/*` own SQL; `db/*` own connections and dialect fragments
- `services/runner.py` orchestrates fetch → validate → pipeline
- `pipelines/*` hold the numeric code and nothing else

### Deliberate contract preservation

The `/run` contract is unchanged, because T17 consumes it:

- request body: `run_id`, `type`, `date_from`, `date_to`, optional
  `horizon_days`, `menu_ids`, `ingredient_ids`, `fingerprint`, `code_version`
- success `{"status": "ok", "run_id": N}`, failure
  `{"status": "error", "run_id": N, "message": "..."}`
- status codes `400 / 401 / 403 / 404 / 409 / 503` keep their current triggers
- response header `X-Datamining-Cache-Key` keeps its format

`schemas/requests.py` parses the body manually instead of using a Pydantic body
model on purpose: FastAPI would answer `422` with a different body and break
the existing tests and the Laravel runner. `schemas/responses.py` uses
`TypedDict` (erased at runtime) so it documents the payload without filtering
JSON fields.

## Assumptions about T17

1. **T17 keeps the Python `/run` request/response contract** listed above. It
   adds Filament multi-select/horizon and the Laravel cache wiring; it does not
   rename fields, change status codes, or drop the cache-key header.
2. **T17 stays on the Laravel side.** Its changes are `app/**`, Filament pages,
   `datamining_runs.parameters`, `DataMiningRunner`, and cache keys. If it adds
   PHP tests only, there is no Python conflict.
3. **T17 adds no new FastAPI endpoints.** The current service exposes only
   `GET /health` and `POST /run`; a new endpoint would be added as a new
   `api/routers/*` module after this restructure.
4. **T17 does not change pipeline math.** Forecast output stays additive
   (`horizon_days`, `backtest`) with the legacy two-day default.
5. **T17 does not move Python modules.** Any T17 Python test that imports
   `datamining.api`, `datamining.prediction`, or flat `import prediction` will
   need the new `minepos_mining.*` path after rebasing.

If assumption 1 or 4 is false, rebase against `task/T17` and copy the changed
handler logic into `api/routers/run.py` + `schemas/requests.py` before trusting
this branch; then re-run the Python suite and the PHP `DataminingRunnerTest`.

## Likely rebase conflicts

| File | Expected conflict | Resolution |
|---|---|---|
| `datamining/api.py` (deleted here) | T17 edits the handler or body parsing | Take T17's logic into `src/minepos_mining/api/routers/run.py` and `schemas/requests.py`; keep the package split |
| `datamining/prediction.py`, `prediksibaku.py` (moved here) | T17 parity/perf tweaks or import lines | Apply T17's hunks to `src/minepos_mining/pipelines/*`; keep imports package-relative (`..services.*`) |
| `datamining/test_pipeline_parity.py`, `test_forecast_*` (kept, imports changed here) | T17 adds tests or edits run instructions | Keep T17's new assertions; rewrite only import lines to `minepos_mining.*` |
| `datamining/Dockerfile` | T17 changes CMD/healthcheck | Keep `minepos_mining.api:app` and `PYTHONPATH=/app/datamining/src` |
| `.github/workflows/ci.yml` (python job) | T17 changes the pytest step | Keep `PYTHONPATH: datamining/src:.` and the package-import smoke step |
| `docs/datamining/*.md` | T17 updates perf numbers | Keep T17's numbers; keep the new module paths |
| `app/**`, `resources/**`, `tests/Feature/**` | none from T20 | untouched here |

`datamining/fixtures/**` is byte-identical to the base commit, so the parity
golden files cannot conflict.

## Parity and test evidence

Image used: `minepos-datamining:latest` (Python 3.15.1) plus `pytest`/`httpx`,
with the worktree mounted. Command:

```bash
docker run --rm -v "$PWD:/app" -w /app/datamining \
  -e PYTHONPATH=/app/datamining/src:/app minepos-datamining:t20-test \
  python -m pytest . -q
# 68 passed, 30 subtests passed, 295 warnings in 163.23s
```

- **Zero skipped tests.** In particular `test_pipeline_parity`'s clustering
  case runs `minepos_mining.pipelines.clustering.run_pipeline`; it is not
  skipped.
- Parity golden JSON and the five pipeline snapshot tests are unchanged;
  only import lines moved (`git diff --stat datamining/fixtures` is empty).
- `test_lazy_imports` proves `minepos_mining.api` still imports no heavy
  library and each pipeline module still defers its own dependency.
- `test_api_security` and `test_forecast_selection` now patch the repository /
  runner modules (`repositories.runs`, `services.runner`) instead of the old
  monolithic `api` module; assertions are unchanged.
- `python -m pytest datamining --collect-only` with no `PYTHONPATH` collects
  all 68 tests, so `pyproject.toml`'s `pythonpath = ["src", ".."]` is enough
  for local runs.

Packaging and deployment checks:

```bash
python -m build --wheel          # minepos_mining-2.0.0-py3-none-any.whl
# subpackages: api, db, pipelines, repositories, schemas, services, config
# requires: fastapi==0.162.0 (statically read from requirements.in)
docker build -t minepos-datamining:t20 -f datamining/Dockerfile .
# container runs as uid 10001; GET /health -> {"status":"ok",...}
```

## Deviations from the plan target tree

1. **Tests stay in `datamining/` rather than `datamining/tests/`.** The plan
   tree shows `tests/`, but moving them would rewrite every fixture-relative
   path and the golden writer. Keeping them in place means the parity files
   differ only in import lines and their `fixtures/` path still resolves.
2. **Only `health` and `run` routers exist.** The plan lists
   `preview/clustering/prediction/association` routers, but those endpoints do
   not exist in the current API (T15/T16 removed per-type endpoints; the
   Laravel runner uses `/run` only). Empty routers would be dead code.
3. **Docker/CI resolve the package with `PYTHONPATH`, not `pip install .`.**
   `python:3.15.1-slim` ships without `setuptools`, so installing the local
   package would add a build-backend fetch to every image build. The package
   itself does build cleanly (wheel check above); `pyproject.toml` is the
   packaging source of truth and `requirements.txt` stays the image lock.
4. **`db.py` split into `queries.py` + `adapters.py`.** The dialect fragments
   (`resolve_driver`, `placeholder`, `date_*`, `*_cast_sql`) live in
   `queries.py`; connection classes live in `adapters.py`; `db/__init__.py`
   re-exports both so callers import `minepos_mining.db`.
5. **No compatibility shims.** `import prediction`, `import datamining.api`,
   and `from db import ...` no longer resolve. Laravel talks HTTP only, so the
   runtime contract is unaffected; in-repo Python callers were updated.
6. **Known debt carried, not fixed:** `pipelines/prediction.py` is 427 pure
   LOC (above the 250-line guideline). T20 forbids algorithm changes, so the
   file moved as-is; splitting it belongs to a dedicated follow-up (T26-era
   cleanup), not to a parity-critical move.

## Blockers

1. **T17 has not landed yet.** `task/T17` is still at `abe9f58`, so the
   contract above is an assumption, not a verified diff. After T17 lands,
   rebase and re-run the Python suite plus
   `php vendor/bin/phpunit -c phpunit.sqlite.xml tests/Feature/DataminingRunnerTest.php`.
2. **T16's Laravel cache blocker is still open.** `DataMiningRunner::cacheKey()`
   does not include `menu_ids` / `ingredient_ids` / `horizon_days` and
   `RunDataMiningJob` does not forward them, so a different selection on the
   same date range can be served from the old cached payload. Python returns
   `X-Datamining-Cache-Key`; adopting it is T17 work, not T20.
3. **Deploy images must be rebuilt.** The container command changed to
   `minepos_mining.api:app`; compose files need no edit because they build
   `datamining/Dockerfile`, but a stale `minepos-datamining:latest` will keep
   serving the old module path.
4. **Hash lock unchanged.** `requirements.txt` / `requirements.in` were not
   touched; re-locking without network would break the hashed install.

## Out of scope / not touched

- No PHP, React, security, or export files.
- No merge, rebase, or push.
- No algorithm, metric, or payload-field changes; no golden fixture change.
- Laravel forecast UI/cache wiring is T17.

## Commits

- `refactor(datamining): split service into minepos_mining src package`
  (package, pyproject, tests, dev scripts, Dockerfile, CI)
- `docs(datamining): update module paths after the src package move`
- `docs(datamining): record T20 assumptions and rebase target`
