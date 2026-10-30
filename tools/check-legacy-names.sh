#!/usr/bin/env bash
# Fail when versioned or temporal naming leaks into app-owned paths.
# Scope follows plan section 21.5: app/, routes/, resources/js/, database/,
# tests/, datamining/. Vendor and build output are always excluded.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

SCAN_DIRS=(app routes resources/js database tests datamining)
INCLUDES=(--include='*.php' --include='*.js' --include='*.jsx' --include='*.ts' --include='*.tsx' --include='*.py')
EXCLUDES=(
  --exclude-dir=vendor
  --exclude-dir=node_modules
  --exclude-dir=venv
  --exclude-dir=.venv
  --exclude-dir=__pycache__
  --exclude-dir=storage
  --exclude-dir=public
)

# Files allowed to reference retired names, with the reason recorded here.
# - settings rename migration must mention the table it renames from.
ALLOWLIST_FILES=(
  "database/migrations/2026_10_29_000001_rename_settings_table_to_app_settings.php"
)

is_allowlisted() {
  local file="$1"
  local allowed
  for allowed in "${ALLOWLIST_FILES[@]}"; do
    [[ "$file" == "$allowed" ]] && return 0
  done
  return 1
}

violations=0

# Content patterns: versioned suffixes and temporal "legacy" naming.
pattern='(_v2|\bv2\b|legacy)'
while IFS=: read -r file line content; do
  if is_allowlisted "$file"; then
    continue
  fi
  printf 'legacy-name: %s:%s: %s\n' "$file" "$line" "$content"
  violations=$((violations + 1))
done < <(grep -RInE "${INCLUDES[@]}" "${EXCLUDES[@]}" -i -- "$pattern" "${SCAN_DIRS[@]}" || true)

# File-name patterns.
while IFS= read -r file; do
  is_allowlisted "$file" && continue
  printf 'legacy-name: %s (forbidden file name)\n' "$file"
  violations=$((violations + 1))
done < <(find "${SCAN_DIRS[@]}" -type f \( \
  -iname '*_v2*' -o -iname '*legacy*' -o -iname '*_old*' \
  -o -iname '*_final*' -o -iname '*_copy*' \) 2>/dev/null || true)

if ((violations > 0)); then
  printf '\n%d legacy-name violation(s). Rename to domain language (plan 21.3).\n' "$violations" >&2
  exit 1
fi

echo "check-legacy-names: OK"
