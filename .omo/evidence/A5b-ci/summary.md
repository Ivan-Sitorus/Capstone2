# A5b-ci — Activate the backend coverage gate in CI

Date: 2026-12-08 (Asia/Jakarta)
Branch: `modernization/integration`
Base HEAD: `ecc2f732df590501efaea795ead8a0a8ce90ed45`
Scope: `.github/workflows/ci.yml`, `phpunit.sqlite.xml`, `.omo/evidence/A5b-ci/**`.
No push. **No GitHub Actions run occurred** — see "Not verified".

## Result

- `.github/workflows/ci.yml` now defines a `backend-coverage` job (PCOV) after
  `php-sqlite`. The workflow parses and has **10 jobs**.
- `phpunit.sqlite.xml` now pins the bounded seeder window, so the legacy alias
  cannot repeat the ~70k-order seed stall described in A5b.
- The job runs `phpunit.coverage.xml --testsuite CriticalPath`, then
  `tools/coverage/check-coverage.php`. A gate failure fails the job: the gate
  step has no `continue-on-error`, and a non-zero exit from the gate script
  fails the step.
- No CI result is claimed. The job has not executed on GitHub Actions.

## Job definition (as applied)

```yaml
  # Backend critical-path coverage gate (P11-05 / A5b). PCOV comes from
  # shivammathur/setup-php's `coverage: pcov` option, the same setup action the
  # other PHP jobs use, instead of a hand-copied DLL. phpunit.coverage.xml pins
  # `sqlite` / `:memory:` with force="true", so this job never reads or mutates
  # database/testing.sqlite.
  backend-coverage:
    name: Backend coverage gate (PCOV)
    if: github.event_name != 'schedule'
    runs-on: ubuntu-latest
    timeout-minutes: 30
    steps:
      - uses: actions/checkout@v4

      - name: Set up PHP with PCOV
        uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ env.PHP_VERSION }}
          extensions: mbstring, exif, pcntl, bcmath, gd, zip, intl, pdo_sqlite, sqlite3
          tools: composer:v2
          coverage: pcov

      - name: Cache Composer packages
        uses: actions/cache@v4
        with:
          path: |
            ~/.cache/composer/files
            ~/.composer/cache/files
          key: composer-${{ runner.os }}-php-${{ env.PHP_VERSION }}-${{ hashFiles('composer.lock') }}
          restore-keys: composer-${{ runner.os }}-php-${{ env.PHP_VERSION }}-

      - name: Install Composer dependencies
        run: composer install --no-interaction --prefer-dist --no-progress

      - name: Prepare application
        run: |
          cp .env.example .env
          php artisan key:generate --ansi
          mkdir -p .omo/evidence/testing/coverage

      # Explicit in-memory isolation for the gate run; phpunit.coverage.xml
      # forces the same values, this keeps the step independent of .env.
      - name: Run critical-path coverage
        env:
          APP_ENV: testing
          DB_CONNECTION: sqlite
          DB_DATABASE: ':memory:'
        run: >-
          php vendor/bin/phpunit
          --configuration=phpunit.coverage.xml
          --testsuite CriticalPath

      # Exit 1 fails the job; no continue-on-error.
      - name: Enforce 80% line gate
        run: >-
          php tools/coverage/check-coverage.php
          .omo/evidence/testing/coverage/clover.xml

      - name: Upload coverage report
        if: always()
        uses: actions/upload-artifact@v4
        with:
          name: backend-coverage
          path: .omo/evidence/testing/coverage/
          if-no-files-found: ignore
```

### Changes from the A5b fragment

- Added `--testsuite CriticalPath` to the PHPUnit invocation (the fragment ran
  the whole configuration; the config currently has only that suite, but the
  suite is now explicit).
- Aligned the extension list with the repo's existing PHP jobs
  (`mbstring, exif, pcntl, bcmath, gd, zip, intl, pdo_sqlite, sqlite3`).
  The fragment omitted `pcntl`.
- Added explicit step-level `APP_ENV`/`DB_CONNECTION`/`DB_DATABASE` isolation
  for the coverage run.

## Why this PCOV install mechanism

`shivammathur/setup-php@v2` with `coverage: pcov` is the official coverage
option of the setup action the repository already uses in every PHP job
(`php-sqlite`, `static`, `e2e`, `turso`, `security`). It avoids the
hand-downloaded DLL that A5b used locally, keeps the workflow declarative, and
selects the PCOV driver that PHPUnit 13 supports (phpdbg support was removed in
PHPUnit 10). Action versions match the existing jobs: `actions/checkout@v4`,
`shivammathur/setup-php@v2`, `actions/cache@v4`, `actions/upload-artifact@v4`.
`PHP_VERSION` is the workflow-level 8.4.

Schedule behaviour matches the other heavy jobs: the job is skipped on the
nightly `schedule` event (`if: github.event_name != 'schedule'`), just like
`php-sqlite`, `static`, `docs`, `node`, and `python`. `turso` remains the only
nightly/manual PHP job.

## Database isolation

- `phpunit.coverage.xml` already pins `DB_CONNECTION=sqlite`,
  `DB_DATABASE=:memory:`, and `APP_ENV=testing` with `force="true"`.
- The coverage step repeats the same values in `env:`, so the run cannot pick up
  a file-backed database from `.env`/`.env.testing`.
- No `database/testing.sqlite` is created or touched; only the git-ignored
  `.omo/evidence/testing/coverage/` report directory is created.
- The gate consumes `.omo/evidence/testing/coverage/clover.xml`, the Clover
  target configured in `phpunit.coverage.xml`.

## `phpunit.sqlite.xml` seed values

Added three entries after `QUEUE_CONNECTION`, identical to `phpunit.xml` and
`phpunit.memory.xml` (all `force="true"`):

```diff
         <env name="QUEUE_CONNECTION" value="sync" force="true"/>
+        <env name="SEED_START_DATE" value="2026-09-01" force="true"/>
+        <env name="SEED_END_DATE" value="2026-09-05" force="true"/>
+        <env name="SEED_ORDERS_PER_DAY" value="3" force="true"/>
         <env name="SESSION_DRIVER" value="array" force="true"/>
```

The database strategy is unchanged: `DB_CONNECTION=sqlite`,
`DB_DATABASE=:memory:`, both `force="true"`.

ElementTree comparison of the whole `<php>` block shows it is now identical to
`phpunit.memory.xml` (18 entries, no differences).

## Verification (no PHPUnit / no Composer)

All commands were run from `C:\dev\apps\Capstone2`. PHPUnit, Composer, and any
PHP test suite were **not** executed.

### YAML parse

```text
$ python -c "import yaml,sys; d=yaml.safe_load(open('.github/workflows/ci.yml')); print(len(d['jobs']), sorted(d['jobs']))"
10 ['backend-coverage', 'container-scan', 'docs', 'e2e', 'node', 'php-sqlite', 'python', 'security', 'static', 'turso']
exit=0
```

### Embedded shell syntax (`bash -n`, scripts passed via stdin)

```text
Install Composer dependencies: OK exit=0
Prepare application: OK exit=0
Run critical-path coverage: OK exit=0
Enforce 80% line gate: OK exit=0
ALL SHELL OK
```

### XML well-formedness (requested command)

```text
$ python -c "import xml.etree.ElementTree as ET; ET.parse('phpunit.sqlite.xml')"
exit=0        # no output on success
```

### actionlint

```text
actionlint: NOT INSTALLED (skipped)
```

### Diff containment

```text
$ git diff --name-only -- .github/workflows/ci.yml phpunit.sqlite.xml
.github/workflows/ci.yml
phpunit.sqlite.xml
```

The worktree also shows a modified `composer.lock` from the concurrent Composer
lane. It is **not** part of this change and is excluded from the commit
(`git commit --only .github/workflows/ci.yml phpunit.sqlite.xml .omo/evidence/A5b-ci/summary.md`).
Untracked directories present before this task (`NUL`, `render2/`,
`test-results/`, `tugas-erp-iot-*`) were not touched.

## Not verified

- **No GitHub Actions run occurred.** No push, no `workflow_dispatch`, no
  `gh run`. Consequently "CI coverage" remains unverified until the first real
  workflow run, and no PASS is claimed for the new job.
- The 87.13% critical-path / 81.16% whole-`app` figures come from the A5b local
  evidence, not from this CI job.
- The actual `shivammathur/setup-php` PCOV installation and the gate outcome on
  `ubuntu-latest` cannot be verified from this worktree.
- `composer install` in CI depends on the `composer.lock` being finalized by the
  Composer lane; a lock/manifest mismatch there would fail the job for reasons
  outside this change.

## Commit

- Message: `ci(coverage): activate backend coverage gate`
- Files: `.github/workflows/ci.yml`, `phpunit.sqlite.xml`,
  `.omo/evidence/A5b-ci/summary.md`
- No push. The commit SHA is reported in the task report; it cannot be embedded
  in the file it commits.
