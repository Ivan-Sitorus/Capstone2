#!/usr/bin/env bash
# Fail loudly when the mandatory turso/libsql FFI autoload patch is missing.
#
# vendor/turso/libsql/src/functions.php is registered as a Composer "files"
# autoload entry, so it runs in every PHP process. Unpatched, its top level is
#
#     if (!extension_loaded('ffi')) {
#         die('FFI extension is not loaded');
#     }
#
# die(string) prints the message and exits with status 0; a bare die() prints
# nothing. Either way the process stops before artisan/phpunit runs a single
# test and still looks successful to CI. This script is meant to run after
# `composer install` and before any artisan/phpunit step so that a missing
# patch aborts the job instead.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

FUNCTIONS='vendor/turso/libsql/src/functions.php'

fail() {
  printf 'turso-install: FAIL: %s\n' "$*" >&2
  exit 1
}

[[ -f "$FUNCTIONS" ]] || fail "$FUNCTIONS is missing; run composer install first."

# The only legitimate die() left in the patched file is the in-function
# `default => die("Unsupported OS ...")` arm. An autoload-time `die(...)`
# statement always starts its own line, so anchor the match to catch the guard
# without flagging that arm.
die_lines="$(grep -nE '^[[:space:]]*die[[:space:]]*\(' "$FUNCTIONS" || true)"
if [[ -n "$die_lines" ]]; then
  printf 'turso-install: FAIL: autoload-time die() found in %s:\n' "$FUNCTIONS" >&2
  printf '%s\n' "$die_lines" >&2
  printf '  die(string) exits 0, so artisan/phpunit never run and the job can look green.\n' >&2
  printf '  The turso/libsql autoload guard patch is not applied. Run: composer install\n' >&2
  exit 1
fi

# Defence in depth: the guard must have been replaced by a return, not deleted.
if ! grep -qE '^[[:space:]]*return;[[:space:]]*$' "$FUNCTIONS"; then
  fail "the missing-ffi guard in $FUNCTIONS is neither die() nor 'return;'; patch not applied."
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

printf 'turso-install: OK - ffi autoload guard patched; %s\n' "$version_output"
