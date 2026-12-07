<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/database-portability.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Database Portability

MinePOS runs on three database engines from one codebase:

| Profile | Engine | Laravel `DB_CONNECTION` | Python `DB_DRIVER` |
|---|---|---|---|
| `prod-postgres` | PostgreSQL 18 | `pgsql` | `postgres` |
| `prod-tidb` | MySQL 8.4 / TiDB Cloud Starter | `mysql` | `mysql` |
| `lite-sqlite` | SQLite 3 | `sqlite` | `sqlite` |

Laravel uses the driver configured in `config/database.php`. Python
(`datamining/src/minepos_mining/db/`) uses the same names through `DB_DRIVER` (or the
Laravel-style `DB_CONNECTION` fallback). Both layers accept the aliases
`postgresql`/`pgsql` and `mariadb`/`tidb`.

## PHP SQL dialect layer

All engine-specific SQL lives in `app/Support/DbDialect.php`. Application code
never branches on `DB::connection()->getDriverName()` itself.

| Need | PostgreSQL | MySQL / TiDB | SQLite |
|---|---|---|---|
| Date only | `(expr)::date` | `DATE(expr)` | `DATE(expr)` |
| Date format | `to_char(expr, 'YYYY-MM-DD')` | `DATE_FORMAT(expr, '%Y-%m-%d')` | `strftime('%Y-%m-%d', expr)` |
| Case-insensitive match | `LOWER(col) LIKE LOWER(?)` | same | same |
| JSON bind | `?::json` | `CAST(? AS JSON)` | `?` |
| Integer cast | `CAST(expr AS INTEGER)` | `CAST(expr AS SIGNED)` | `CAST(expr AS INTEGER)` |
| Disable FKs | `SET session_replication_role = replica` | `SET FOREIGN_KEY_CHECKS = 0` | `PRAGMA foreign_keys = OFF` |
| Enable FKs | `SET session_replication_role = origin` | `SET FOREIGN_KEY_CHECKS = 1` | `PRAGMA foreign_keys = ON` |

`DbDialect::dateFormat()` accepts portable tokens (`YYYY`, `YY`, `MM`, `DD`,
`HH24`, `HH`, `MI`, `SS`, `MON`, `MONTH`) and translates them to the native
format string.

### Replaced raw SQL

| Location | Before (PostgreSQL only) | After (portable) |
|---|---|---|
| `CashierHistoryTable` | `email ILIKE '%…%'` | `LOWER(email) LIKE LOWER(?)` |
| `PemakaianBahanBakuWidget` | `m.created_at::date` | `DbDialect::date('m.created_at')` |
| `PenjualanChartWidget` | `to_char(created_at, 'YYYY-MM-DD')` | `DbDialect::dateFormat('created_at', 'YYYY-MM-DD')` |
| `Order::generateCode()` | `CAST(SUBSTR(...) AS INTEGER)` | `DbDialect::integerCast('SUBSTR(...)')` |

## Python SQL dialect layer

`minepos_mining.db` exposes `PostgresAdapter`, `MySQLAdapter`, and
`SQLiteAdapter` plus the helpers `placeholder()`, `date_sql()`,
`float_cast_sql()`, and `json_cast_sql()`.

| Query fragment | PostgreSQL | MySQL / TiDB | SQLite |
|---|---|---|---|
| Placeholder | `%s` | `%s` | `?` |
| `o.created_at::date` | `(o.created_at)::date` | `DATE(o.created_at)` | `DATE(o.created_at)` |
| `SUM(...)::float` | `CAST(SUM(...) AS DOUBLE PRECISION)` | `CAST(SUM(...) AS DOUBLE)` | `CAST(SUM(...) AS REAL)` |
| `payload = %s::json` | plain `%s` (column type drives the cast) | plain `%s` | `?` |
| `NOW()` | `CURRENT_TIMESTAMP` | `CURRENT_TIMESTAMP` | `CURRENT_TIMESTAMP` |

`get_connection()` returns a DB-API connection whose rows are dictionaries
(`RealDictCursor`, `DictCursor`, or `sqlite3.Row`).

## Environment examples

### PostgreSQL

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=minepos
DB_USERNAME=postgres
DB_PASSWORD=secret
```

Python:

```dotenv
DB_DRIVER=postgres
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=minepos
DB_USER=postgres
DB_PASSWORD=secret
DB_TIMEZONE=Asia/Jakarta
```

### MySQL / TiDB

```dotenv
DB_CONNECTION=mysql
DB_HOST=gateway01.ap-southeast-1.prod.aws.tidbcloud.com
DB_PORT=4000
DB_DATABASE=minepos
DB_USERNAME=root
DB_PASSWORD=secret
# Optional TLS CA bundle (TiDB Cloud)
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
# Offset, not a named zone: works without MySQL timezone tables.
DB_MYSQL_TIMEZONE=+07:00
```

Python:

```dotenv
DB_DRIVER=mysql
DB_HOST=gateway01.ap-southeast-1.prod.aws.tidbcloud.com
DB_PORT=4000
DB_NAME=minepos
DB_USER=root
DB_PASSWORD=secret
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
```

MySQL connections use `utf8mb4` / `utf8mb4_unicode_ci`, strict SQL mode, and
`ONLY_FULL_GROUP_BY` (Laravel's `strict => true`). Queries group by selected
columns or by a selected alias; avoid `SELECT *` with `GROUP BY`.

### SQLite

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/database.sqlite
DB_FOREIGN_KEYS=true
DB_SQLITE_TRANSACTION_MODE=IMMEDIATE
DB_SQLITE_BUSY_TIMEOUT=5000
DB_SQLITE_JOURNAL_MODE=WAL
DB_SQLITE_SYNCHRONOUS=NORMAL
```

Python:

```dotenv
DB_DRIVER=sqlite
DB_DATABASE=/absolute/path/to/database.sqlite
```

SQLite uses WAL, a 5-second busy timeout, `synchronous=NORMAL`, and
`IMMEDIATE` transactions by default so a reader does not starve a writer.
Set `DB_SQLITE_JOURNAL_MODE=DELETE` for read-only media where WAL files cannot
be created.

## PHP extensions

Both images ship the drivers:

* `Dockerfile`: `pdo_pgsql`, `pgsql`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`.
* `Dockerfile.vercel`: same set installed with `install-php-extensions`.

## Checking without a database

```bash
php -l app/Support/DbDialect.php
php vendor/bin/phpunit tests/Unit/Support/DbDialectTest.php --no-coverage
python -m py_compile datamining/src/minepos_mining/db/*.py \
  datamining/src/minepos_mining/api/main.py
python -m unittest datamining.test_db_portability
```

Migration/seed parity is verified separately per engine; these checks do not
open a database connection.
