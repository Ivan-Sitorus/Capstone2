# libSQL Laravel adapter (vendored, patched)

Vendored copy of [`Ben52/libsql-laravel`](https://github.com/Ben52/libsql-laravel)
at `b787301aa639ab9319c428f4efcaf722f5b0be63` (fork of
[`tursodatabase/libsql-laravel`](https://github.com/tursodatabase/libsql-laravel)
v0.2.0), with local PHP patches applied. Package name:
`minepos/libsql-laravel`. License: MIT (see `LICENSE` and `NOTICE`).

Requires `turso/libsql` `^0.2.5` and `illuminate/database`
`^11.0 || ^12.0 || ^13.0`. The app installs it as a Composer path repository;
it is not published to Packagist.

## Patches included in this tree

| # | File | Fix |
| --- | --- | --- |
| 02 | `src/Database/LibsqlStatement.php` | UTF-8-aware TEXT/BLOB classification: valid UTF-8 without NUL binds as TEXT (`café`, `日本語`, emoji, `''`), NUL-containing or invalid UTF-8 binds as BLOB. Replaces the ASCII-only `ctype_print()` check that stored every non-ASCII string as BLOB. |
| 03 | `src/helpers.php` | `decode()` returns TEXT verbatim instead of calling `json_decode()`. JSON-shaped values (`{"a":1}`, `[1,2]`, `true`, `"x"`) are no longer turned into PHP arrays/scalars; Eloquent `json`/`array` casts still decode. |
| 04 | `src/Database/LibsqlDatabase.php`, `src/Database/LibsqlConnection.php` | Removes the native `Libsql\Transaction` handle and runs `BEGIN IMMEDIATE` / `COMMIT` / `ROLLBACK` as raw SQL on the base connection. The native C API always starts DEFERRED, which does not take the write lock until the first write. |

A fourth patch is **not** in this tree because it targets `turso/libsql`:
`patches/turso-libsql-charbox-empty.patch` (repo root) fixes zero-length
`CharBox` handling (`if ($str)` → `if ($str !== null)`), which otherwise
segfaults on `''` text and aborts on empty BLOB. It is applied at install time
with `cweagans/composer-patches`; never fetched from a remote URL.

## Transaction contract

- `beginTransaction()` executes `BEGIN IMMEDIATE` through
  `executeBatch()` on the base connection and sets a PHP `inTransaction` flag.
  There is no native transaction handle and no `Libsql\Transaction` usage.
- `prepare()` always runs on the base connection; all statements inside the
  transaction use that same connection.
- `commit()` executes `COMMIT`, `rollBack()` executes `ROLLBACK`. Both throw
  `PDOException('No active transaction')` when the flag is false.
- `BEGIN IMMEDIATE` takes the write lock at BEGIN. A second writer fails at
  BEGIN with `database is locked` instead of slipping in before the first
  write. `busy_timeout` is not set by the adapter (it inherits the connection /
  SQLite default).
- Laravel nesting is not reimplemented here. `ManagesTransactions` issues
  `SAVEPOINT transN` / `ROLLBACK TO SAVEPOINT transN` via `exec()` on the same
  base connection, around the single physical `BEGIN IMMEDIATE`.
- If SQLite reports `no transaction is active` during `commit()` / `rollBack()`
  (e.g. an `ON CONFLICT ROLLBACK` statement already ended it), the adapter
  resynchronises the flag. This is message-string matching, not a structured
  error code.

### Known limitation: external raw transaction control

`inTransaction()` is a PHP boolean, not a query of SQLite's autocommit state.
Any raw `BEGIN` / `COMMIT` / `ROLLBACK` issued outside these methods
(`DB::statement()`, `exec()` from user code, another connection wrapper) bypasses
the flag and desynchronises the adapter:

- an external `BEGIN` leaves the adapter flag `false` while a transaction is
  open; the next adapter `beginTransaction()` fails with
  `cannot start a transaction within a transaction`;
- an external `COMMIT` makes the next adapter `commit()` throw
  `cannot commit - no transaction is active` (the flag is then resynced).

Only the measured `no transaction is active` cases are recovered. Do not mix
raw transaction statements with `LibsqlDatabase::beginTransaction()` on the same
connection. Raw transactions were measured on a local file database only;
behaviour over remote/replica (Hrana) connections is unproven.
