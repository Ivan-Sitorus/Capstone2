#!/usr/bin/env bash
# Fail loudly when the mandatory turso/libsql FFI autoload patch is missing.
#
# vendor/turso/libsql/src/functions.php is registered as a Composer "files"
# autoload entry, so it runs in every PHP process. Upstream's top level is
#
#     if (!extension_loaded('ffi')) {
#         die('FFI extension is not loaded');
#     }
#
# followed by an include-time FFI::cdef(). die(string) prints the message and
# exits with status 0; a bare die() prints nothing. Either way the process
# stops before artisan/phpunit runs a single test and still looks successful to
# CI.
#
# The patched guard must ALSO survive FFI being present but unusable: on
# Debian/Ubuntu ffi.enable defaults to "preload", so FFI::cdef() throws
# FFI\Exception ("FFI API is restricted...") during autoload of *every* request,
# even for the sqlite-only vps profile. The patch remembers that failure and
# re-throws it as a LibsqlException only when libSQL is actually used.
#
# This script is meant to run after `composer install` and before any
# artisan/phpunit step so that a missing or regressed patch aborts the job.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

FUNCTIONS='vendor/turso/libsql/src/functions.php'

fail() {
  printf 'turso-install: FAIL: %s\n' "$*" >&2
  exit 1
}

[[ -f "$FUNCTIONS" ]] || fail "$FUNCTIONS is missing; run composer install first."

# The patched file must not contain any autoload-time die(). The catch in the
# include-time setup block is the only allowed way to stop. Anchor to the start
# of a line so `default => die(...)` would also be caught: it is an
# autoload-time kill on unsupported platforms and the patch removes it.
die_lines="$(grep -nE '^[[:space:]]*die[[:space:]]*\(' "$FUNCTIONS" || true)"
if [[ -n "$die_lines" ]]; then
  printf 'turso-install: FAIL: autoload-time die() found in %s:\n' "$FUNCTIONS" >&2
  printf '%s\n' "$die_lines" >&2
  printf '  die(string) exits 0, so artisan/phpunit never run and the job can look green.\n' >&2
  printf '  The turso/libsql autoload guard patch is not applied. Run: composer install\n' >&2
  exit 1
fi

# Defence in depth: the missing-ffi branch must still be an explicit guard
# (turned into an exception at the point of use), not deleted.
if ! grep -qF "extension_loaded('ffi')" "$FUNCTIONS"; then
  fail "the missing-ffi guard in $FUNCTIONS is gone; patch not applied."
fi

# Regression gate for the Linux/ffi.enable=preload failure: the initialisation
# must catch FFI\Exception and remember it instead of letting it escape during
# autoload. Without this catch, GET /up returns 500 even though the vps profile
# never uses libSQL.
if ! grep -qE 'catch[[:space:]]*\([^)]*FFI\\Exception[[:space:]]+\$e\)' "$FUNCTIONS"; then
  fail "the FFI\\Exception initialisation catch is missing from $FUNCTIONS; restricted ffi.enable=preload would abort autoload on Linux."
fi
if ! grep -qF '$error = $e;' "$FUNCTIONS"; then
  fail "the remembered FFI failure (\$error = \$e) is missing from $FUNCTIONS; the guard would retry cdef on every call."
fi

# ...and the stored failure must be re-thrown with a clear message, so libSQL
# never silently runs with a dead FFI.
if ! grep -qF 'libSQL is unavailable' "$FUNCTIONS"; then
  fail "the descriptive libSQL-unavailable exception is missing from $FUNCTIONS; the guard regression would be silent."
fi

# The actual silent-death probe: unpatched, the process exits 0 before Laravel
# boots, whether the guard printed a message or not.
set +e
version_output="$(php artisan --version 2>&1)"
version_status=$?
set -e

if [[ $version_status -ne 0 ]]; then
  printf 'turso-install: FAIL: php artisan --version exited %s\n' "$version_status" >&2
  printf '  output: %s\n' "${version_output:-<empty>}" >&2
  exit 1
fi

if [[ -z "${version_output//[[:space:]]/}" ]]; then
  printf 'turso-install: FAIL: php artisan --version produced no output (exit 0).\n' >&2
  printf '  The process exited 0 without booting Laravel, so no test can have run.\n' >&2
  exit 1
fi

if [[ "$version_output" != *'Laravel Framework'* ]]; then
  printf 'turso-install: FAIL: php artisan --version did not print a Laravel version:\n' >&2
  printf '  %s\n' "$version_output" >&2
  exit 1
fi

printf 'turso-install: OK - ffi autoload guard patched (missing ext-ffi and restricted FFI\\Exception); %s\n' "$version_output"
