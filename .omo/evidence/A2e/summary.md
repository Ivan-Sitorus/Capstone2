# A2e — P11-02 P1 hotspot: Datamining decomposition

Scope: `app/Support/DataminingPayload.php`, `app/Support/DataminingSummary.php`,
`app/Services/DataMiningRunner.php`, new classes under
`app/Support/Datamining/**` and `app/Services/Datamining/**`, tests under
`tests/Feature/Datamining/**`.

Branch: `modernization/integration`.

## Result

The three P1 god classes are now thin facades/orchestrators. Public APIs used by
Filament, jobs, and existing tests are unchanged. Payload is still v2-only: no
v1/legacy fallback, same caps, same run-type summary matrix, same 44-subplot
`all_items` split into 20/20/4 panels.

### Payload parser/validator

| New class | Responsibility |
|---|---|
| `App\Support\Datamining\PayloadContract` | constants, type aliases, summary matrix |
| `App\Support\Datamining\JsonSafety` | JSON-safe/key/image/base64/depth guards |
| `App\Support\Datamining\SummaryValidator` | summary keys, ranges, per-type matrix, horizon |
| `App\Support\Datamining\TablesValidator` | named row-sets, row/column bounds |
| `App\Support\Datamining\MapName` | snake_case map/chart name guard |
| `App\Support\Datamining\ChartSpecValidator` | chart shape, dataset bounds, `all_items` split |
| `App\Support\Datamining\PayloadParser` | parse/normalize orchestration + 256 KB/1 MiB caps |
| `App\Support\Datamining\PayloadCache` | per-request run/canonical memo |
| `App\Support\Datamining\ChartSpecAccessor` | canonical chart/panel access (+ find/panels) |

`DataminingPayload` keeps all public constants and methods and delegates.

### Summary projector

| New class | Responsibility |
|---|---|
| `App\Support\Datamining\Summary\SummaryProjector` | run-type dispatch (incl. plan aliases) |
| `MenuPredictionSummary`, `IngredientPredictionSummary` | prediction summaries |
| `MenuClusteringSummary`, `IngredientClusteringSummary` | clustering summaries |
| `AssociationSummary` | association summary |
| `ForecastSummarySupport` | forecast field, weekday/weekend, MAPE confidence, details |
| `ClusterSummarySupport` | cluster labels/members/top cluster, silhouette confidence, details |
| `AssociationSummarySupport` | lift confidence, rule details |
| `TableValues` | defensive row access, sums/averages/top-N |
| `SummaryShape` | output shape, metric, empty/unsupported, number/percent |

`DataminingSummary` keeps only its cache + `for()`/`flush()` public surface.

### Runner/orchestrator

| New class | Responsibility |
|---|---|
| `App\Services\Datamining\DatasetQuery` | bounded cursor SQL for order/association/ingredient datasets |
| `App\Services\Datamining\MiningClient` | auth header, pipeline request body, `/run` HTTP + failure mapping |
| `App\Services\Datamining\RunRecorder` | create/adopt/complete/fail run + cache payload |

`DataMiningRunner` keeps `PROPHET_TYPES`, `TRAINING_TYPES`,
`DATASET_SCHEMA_VERSION`, `MAX_DATASET_ROWS`, `authHeaders()`, `dispatch()`,
`execute()`, `pipelineRequest()`, `datasetFor()`, `assertAllowed()`, and
`cacheKey()`; it now injects the three extracted collaborators.

## Before / after metrics

Measured with the read-only A1 metric script
(`php .omo/evidence/A1/metrics.php --csv`), filtered output saved at
`.omo/evidence/A2e/metrics-after.csv`.

| File | Before lines | Before rough complexity | After lines | After rough complexity |
|---|---:|---:|---:|---:|
| `app/Support/DataminingPayload.php` | 940 | 163 | 156 | 0 |
| `app/Support/DataminingSummary.php` | 858 | 109 | 59 | 1 |
| `app/Services/DataMiningRunner.php` | 573 | 34 | 291 | 11 |
| **Total (3 hotspots)** | **2,371** | **306** | **506** | **12** |

Largest new class: `ChartSpecValidator` 254 lines / complexity 56. All new
classes are <= 300 lines. Largest method after split is
`PayloadParser::normalize()` at 103 lines; the former 144-line
`validateChartSpec()` is now `ChartSpecValidator::validateDataset()` (84 lines)
plus `validateSpec()`.

Total source lines increased because responsibilities were split into separate
documented classes; per-class size and per-method complexity fell sharply.

## Tests added

All under `tests/Feature/Datamining/`:

- `PayloadParserTest.php` — canonical order for 5 run types, legacy rejection,
  256 KB/1 MiB caps, 44→20/20/4 normalization.
- `PayloadValidationComponentsTest.php` — `JsonSafety`, `SummaryValidator`
  matrix/horizon, `TablesValidator` row bounds/scalars, `MapName`.
- `ChartSpecValidatorTest.php` — 20-series cap, 44 split, dataset length,
  split collision.
- `ChartSpecAccessorTest.php` — canonical charts, find/forRun, panels, legacy [].
- `SummaryProjectorTest.php` — all 5 run types, plan aliases, unsupported,
  each extracted builder.
- `SummaryProjectionComponentsTest.php` — `TableValues`,
  `ForecastSummarySupport`, `ClusterSummarySupport`,
  `AssociationSummarySupport`, `SummaryShape`.
- `PayloadCacheTest.php` — memoization, canonical/legacy payload, flush.
- `DatasetQueryTest.php` — prediction/association/ingredient datasets, unknown
  type, empty range.
- `MiningClientTest.php` — auth headers, request body, success/cache key,
  HTTP/envelope failures, timeout mapping.
- `RunRecorderTest.php` — start/adopt/complete/fail/cache.

Existing payload/summary/chart/widget tests were not modified.

## Verification

| Check | Command | Result |
|---|---|---|
| PHP syntax | `php -l` on all changed/new PHP files | PASS, 0 errors (`php-lint.log`) |
| Pint | `vendor/bin/pint --test` on changed/new paths | PASS (`pint.log`) |
| Targeted Datamining/Admin tests | `php artisan test tests/Feature/Datamining tests/Feature/Admin/Datamining tests/Feature/Admin/DataminingSnapshotPageTest.php tests/Feature/DataminingBusinessSummaryWidgetTest.php tests/Feature/DataminingForecastSelectionTest.php tests/Feature/DataminingResourceTest.php tests/Feature/DataminingRunnerTest.php tests/Feature/DataminingSummaryTest.php tests/Unit/Support/DataminingSummaryTest.php` | **233 passed, 2024 assertions** (`targeted-tests.log`) |

Full suite was **not** run for this worker. No push/merge was performed.

Logs: `.omo/evidence/A2e/php-lint.log`, `.omo/evidence/A2e/pint.log`,
`.omo/evidence/A2e/targeted-tests.log`, `.omo/evidence/A2e/metrics-after.csv`.
