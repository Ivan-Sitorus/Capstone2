# Backend critical-path coverage (P11-05 / A5b)

Measures line coverage for the selected backend critical path and fails below
80% per directory:

| Directory | Minimum |
|---|---:|
| `app/Actions` | 80% |
| `app/Services` | 80% |
| `app/Support` | 80% |
| `app/Http/Controllers` | 80% |

`phpunit.coverage.xml` is a dedicated configuration. The reports live there,
not in `phpunit.xml` / `phpunit.memory.xml`, because PHPUnit 13 starts coverage
collection as soon as a `<report>` target is configured. Keeping reports in the
normal configs would slow every ordinary test run down.

The coverage configuration keeps the test database contract of
`phpunit.memory.xml` (`sqlite` / `:memory:`) and never touches
`database/testing.sqlite`. It does pin `SEED_START_DATE` / `SEED_END_DATE` /
`SEED_ORDERS_PER_DAY` to the same bounded window as `phpunit.xml`: the
`CashierCustomerPagesSmokeTest` seeder otherwise spans January 2025 to today.

## Local usage

PHPUnit 13 requires PCOV or Xdebug; it no longer supports phpdbg for coverage.
Check the driver first:

```bash
php -m | grep -Ei 'pcov|xdebug'
```

With PCOV available, run the critical-path suite and enforce the gate:

```bash
mkdir -p .omo/evidence/testing/coverage
php -d extension=pcov vendor/bin/phpunit -c phpunit.coverage.xml
php tools/coverage/check-coverage.php .omo/evidence/testing/coverage/clover.xml
```

Reports are written to the git-ignored `.omo/evidence/testing/coverage/`
directory (`clover.xml`, `coverage.txt`, `html/`).

To gate a specific Clover file:

```bash
php tools/coverage/check-coverage.php path/to/clover.xml
php tools/coverage/check-coverage.php path/to/clover.xml --json
```

Exit codes: `0` pass, `1` threshold failure, `2` missing/unreadable report.

## CI

`ci-coverage-job.yml` is a drop-in job for `.github/workflows/ci.yml`. It uses
`shivammathur/setup-php` with `coverage: pcov`, runs
`phpunit.coverage.xml`, enforces the gate, and uploads the report artifact.
The fragment is provided separately because `ci.yml` is owned by the CI lane.

## Gate rules

- Only executable statements (`<line type="stmt">`) count as lines; Clover
  `<line type="method">` entries are ignored.
- A selected directory with no statements fails instead of passing silently,
  which catches an accidental `<source>` exclusion.
- Every selected directory must pass; a high aggregate cannot hide a failing
  directory.
