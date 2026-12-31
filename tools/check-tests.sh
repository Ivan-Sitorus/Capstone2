#!/usr/bin/env bash
# Fail on placeholder assertions and unmanaged skipped tests (plan 21.4/21.5).
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

violations=0

# PHP: assertTrue(true) and equivalents are never meaningful.
while IFS=: read -r file line content; do
  printf 'stale-test: %s:%s: placeholder assertion: %s\n' "$file" "$line" "$content"
  violations=$((violations + 1))
done < <(grep -RInE --include='*.php' 'assertTrue[[:space:]]*\([[:space:]]*true[[:space:]]*\)' tests 2>/dev/null || true)

# PHP: every skip needs an issue reference and an expiry date in the comment
# block immediately above it (or on the same line).
check_skip_metadata() {
  local file="$1" line="$2" kind="$3"
  local start=$((line - 5))
  ((start < 1)) && start=1
  local context
  context="$(sed -n "${start},${line}p" "$file")"

  if ! grep -qiE '(issue|ref)[[:space:]]*[:#]?[[:space:]]*[A-Za-z0-9_#-]+' <<<"$context"; then
    printf 'stale-test: %s:%s: %s without issue reference (add e.g. "issue: #123")\n' "$file" "$line" "$kind"
    violations=$((violations + 1))
    return
  fi

  if ! grep -qiE 'expires?[[:space:]]*[:=]?[[:space:]]*[0-9]{4}-[0-9]{2}-[0-9]{2}' <<<"$context"; then
    printf 'stale-test: %s:%s: %s without expiry date (add e.g. "expires: 2026-12-31")\n' "$file" "$line" "$kind"
    violations=$((violations + 1))
  fi
}

while IFS=: read -r file line _content; do
  check_skip_metadata "$file" "$line" "markTestSkipped"
done < <(grep -RIn --include='*.php' 'markTestSkipped' tests 2>/dev/null || true)

# Python: unittest skips follow the same rule in datamining tests.
while IFS=: read -r file line _content; do
  check_skip_metadata "$file" "$line" "skip"
done < <(grep -RInE --include='test_*.py' '@unittest\.skip|skipTest\(' datamining 2>/dev/null || true)

if ((violations > 0)); then
  printf '\n%d stale-test violation(s): remove placeholder assertions, or add an issue reference and expiry date to skips.\n' "$violations" >&2
  exit 1
fi

echo "check-tests: OK"
