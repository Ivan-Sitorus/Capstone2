#!/usr/bin/env bash
# Migration guard for P2-09: the active migration path must stay create-only.
#
# Scope: database/migrations/*.php and database/migrations-archive/*.php.
# Enforced:
#   1. No data writes in database/migrations: DB::insert/update/delete/
#      statement/unprepared, DB::table(...)->insert/update/delete (or any
#      other query-builder write), and raw INSERT INTO / UPDATE ... SET /
#      DELETE FROM / REPLACE INTO / TRUNCATE TABLE statements.
#   2. No legacy data-migration names in database/migrations: file names or
#      contents matching normalize_ingredient, rebrand_persisted, or
#      backfill_menu_ingredient.
#   3. database/migrations-archive/ still contains exactly the 3 legacy data
#      migrations that must never run.
#   4. Exactly 29 migrations: 23 baseline (2026_06_28_*) + 6 additive
#      (2026_12_07_*). Every migration must use Schema::create,
#      Schema::table, or Schema::dropIfExists for DDL, with only read-only
#      Schema::hasTable/hasColumn/hasIndex introspection otherwise.
#
# Read-only DB:: whitelist (the only two allowed DB:: uses):
#   database/migrations/2026_12_07_000004_add_schema_version_and_case_insensitive_email_index.php:68
#     Duplicate case-insensitive email precheck:
#     DB::table('users')->selectRaw(...)->whereNotNull(...)->groupByRaw(...)
#     ->havingRaw(...)->first()
#   database/migrations/2026_12_07_000005_add_unique_public_id_indexes.php:89
#     NULL public_id precheck:
#     DB::table($tableName)->whereNull('public_id')->count()
# Both only read rows; neither writes. Any other DB:: usage (even read-only)
# fails, so a future read-only guard must be reviewed and added here.
#
# Run from any directory: bash tools/check-migrations.sh
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

MIGRATIONS_DIR="database/migrations"
ARCHIVE_DIR="database/migrations-archive"
EXPECTED_TOTAL=29
EXPECTED_BASELINE=23
EXPECTED_ADDITIVE=6
BASELINE_PREFIX="2026_06_28_"
ADDITIVE_PREFIX="2026_12_07_"

LEGACY_NAMES=(normalize_ingredient rebrand_persisted backfill_menu_ingredient)
ARCHIVED_FILES=(
  "2026_10_30_000001_normalize_ingredient_batch_codes.php"
  "2026_10_31_000001_rebrand_persisted_posmine_to_minepos.php"
  "2026_10_31_000002_backfill_menu_ingredient_units.php"
)

problems=0
write_count=0
whitelist_uses=0
legacy_hits=0

fail() {
  printf 'check-migrations: FAIL: %s\n' "$*" >&2
  problems=$((problems + 1))
}

if [[ ! -d "$MIGRATIONS_DIR" ]]; then
  fail "missing directory: $MIGRATIONS_DIR"
  printf 'check-migrations: FAILED (%d problem(s))\n' "$problems" >&2
  exit 1
fi
if [[ ! -d "$ARCHIVE_DIR" ]]; then
  fail "missing directory: $ARCHIVE_DIR"
fi

shopt -s nullglob
migration_files=("$MIGRATIONS_DIR"/*.php)
archive_files=("$ARCHIVE_DIR"/*.php)

total=${#migration_files[@]}
baseline_count=0
additive_count=0

for file in "${migration_files[@]}"; do
  base="${file##*/}"
  case "$base" in
    "$BASELINE_PREFIX"*) baseline_count=$((baseline_count + 1)) ;;
    "$ADDITIVE_PREFIX"*) additive_count=$((additive_count + 1)) ;;
    *) fail "unclassified migration (expected ${BASELINE_PREFIX}* baseline or ${ADDITIVE_PREFIX}* additive): $base" ;;
  esac
done

if (( total != EXPECTED_TOTAL )); then
  fail "expected $EXPECTED_TOTAL migrations, found $total"
fi
if (( baseline_count != EXPECTED_BASELINE )); then
  fail "expected $EXPECTED_BASELINE baseline migrations (${BASELINE_PREFIX}*), found $baseline_count"
fi
if (( additive_count != EXPECTED_ADDITIVE )); then
  fail "expected $EXPECTED_ADDITIVE additive migrations (${ADDITIVE_PREFIX}*), found $additive_count"
fi

# 3. The archive must hold exactly the three legacy data migrations.
if [[ -d "$ARCHIVE_DIR" ]]; then
  for expected in "${ARCHIVED_FILES[@]}"; do
    if [[ ! -f "$ARCHIVE_DIR/$expected" ]]; then
      fail "archived data migration missing: $ARCHIVE_DIR/$expected"
    fi
  done

  for actual in "${archive_files[@]}"; do
    base="${actual##*/}"
    found=0
    for expected in "${ARCHIVED_FILES[@]}"; do
      if [[ "$base" == "$expected" ]]; then
        found=1
        break
      fi
    done
    if (( found == 0 )); then
      fail "unexpected file in $ARCHIVE_DIR: $base"
    fi
  done

  if (( ${#archive_files[@]} != ${#ARCHIVED_FILES[@]} )); then
    fail "expected exactly ${#ARCHIVED_FILES[@]} archived *.php files, found ${#archive_files[@]}"
  fi
fi

# 2. Legacy data-migration names must not reappear in the active path.
for file in "${migration_files[@]}"; do
  base="${file##*/}"
  for legacy in "${LEGACY_NAMES[@]}"; do
    if [[ "$base" == *"$legacy"* ]]; then
      fail "legacy data-migration name in file name: $MIGRATIONS_DIR/$base (matches '$legacy')"
      legacy_hits=$((legacy_hits + 1))
    fi
  done
done

while IFS=: read -r file line content; do
  fail "legacy data-migration name in $file:$line: $content"
  legacy_hits=$((legacy_hits + 1))
done < <(grep -RInE 'normalize_ingredient|rebrand_persisted|backfill_menu_ingredient' --include='*.php' "$MIGRATIONS_DIR" 2>/dev/null || true)

# 4. Each migration must be a create/additive schema migration. DDL may only
# use create/table/dropIfExists; hasTable/hasColumn/hasIndex are read-only
# schema introspection and are allowed.
for file in "${migration_files[@]}"; do
  if ! grep -qE 'Schema::(create|table|dropIfExists)[[:space:]]*\(' "$file"; then
    fail "$file: no create/additive schema operation (Schema::create, Schema::table, or Schema::dropIfExists)"
  fi

  while IFS= read -r method; do
    [[ -z "$method" ]] && continue
    case "$method" in
      create|table|dropIfExists|hasTable|hasColumn|hasIndex) ;;
      *) fail "$file: disallowed schema operation Schema::$method (allowed: create, table, dropIfExists, hasTable, hasColumn, hasIndex)" ;;
    esac
  done < <(grep -oE 'Schema::[A-Za-z_][A-Za-z0-9_]*' "$file" | sed 's/^Schema:://' | awk '!seen[$0]++')
done

# 1. No data writes. The scanner strips PHP comments, joins multi-line
# statements, and reports any DB:: write, raw DML, or non-whitelisted DB:: use.
if (( ${#migration_files[@]} > 0 )); then
  while IFS=$'\t' read -r tag file line message; do
    case "$tag" in
      VIOLATION)
        fail "$file:$line: $message"
        ;;
      STAT)
        write_count="$file"
        whitelist_uses="$line"
        ;;
    esac
  done < <(awk '
    BEGIN {
      sq = sprintf("%c", 39)
      in_block = 0
      buf = ""
      have_stmt = 0
      stmt_line = 0
      stmt_file = ""
      write_count = 0
      whitelist_uses = 0
    }

    FNR == 1 {
      finish_statement()
      in_block = 0
      in_squote = 0
      in_dquote = 0
      buf = ""
      have_stmt = 0
      stmt_line = 0
      stmt_file = ""
    }

    {
      line = $0
      sub(/\r$/, "", line)
      n = length(line)
      i = 1

      while (i <= n) {
        c = substr(line, i, 1)

        if (in_block) {
          if (c == "*" && substr(line, i + 1, 1) == "/") {
            in_block = 0
            i += 2
          } else {
            i++
          }
          continue
        }

        if (in_squote) {
          buf = buf c
          if (c == "\\" && i < n) {
            buf = buf substr(line, i + 1, 1)
            i += 2
            continue
          }
          if (c == sq) in_squote = 0
          i++
          continue
        }

        if (in_dquote) {
          buf = buf c
          if (c == "\\" && i < n) {
            buf = buf substr(line, i + 1, 1)
            i += 2
            continue
          }
          if (c == "\"") in_dquote = 0
          i++
          continue
        }

        d = substr(line, i + 1, 1)

        if (c == "/" && d == "*") {
          in_block = 1
          i += 2
          continue
        }
        if (c == "/" && d == "/") break
        if (c == "#") break

        if (c == sq) {
          if (!have_stmt) {
            stmt_line = FNR
            stmt_file = FILENAME
            have_stmt = 1
          }
          in_squote = 1
          buf = buf c
          i++
          continue
        }

        if (c == "\"") {
          if (!have_stmt) {
            stmt_line = FNR
            stmt_file = FILENAME
            have_stmt = 1
          }
          in_dquote = 1
          buf = buf c
          i++
          continue
        }

        if (c == ";") {
          finish_statement()
          i++
          continue
        }

        if (c == "{" || c == "}") {
          finish_statement()
          i++
          continue
        }

        if (c ~ /[[:space:]]/) {
          i++
          continue
        }

        if (!have_stmt) {
          stmt_line = FNR
          stmt_file = FILENAME
          have_stmt = 1
        }
        buf = buf c
        i++
      }

      if (in_squote || in_dquote) {
        buf = buf " "
      }
    }

    END {
      finish_statement()
      printf "STAT\t%d\t%d\n", write_count, whitelist_uses
    }

    function report(message) {
      printf "VIOLATION\t%s\t%d\t%s\n", stmt_file, stmt_line, message
    }

    function finish_statement(   lower, is_db, whitelisted, wrote) {
      if (!have_stmt || buf == "") {
        buf = ""
        have_stmt = 0
        stmt_line = 0
        stmt_file = ""
        return
      }

      lower = tolower(buf)
      is_db = (lower ~ /db::/)
      whitelisted = 0
      wrote = 0

      if (lower ~ /(^|[^[:alnum:]_])insert[[:space:]]+into[[:space:]]/) {
        report("raw SQL data write (INSERT INTO)")
        wrote = 1
      }
      if (!wrote && lower ~ /(^|[^[:alnum:]_])update[[:space:]]+[^[:space:]]+[[:space:]]+set[[:space:]]/) {
        report("raw SQL data write (UPDATE ... SET)")
        wrote = 1
      }
      if (!wrote && lower ~ /(^|[^[:alnum:]_])delete[[:space:]]+from[[:space:]]/) {
        report("raw SQL data write (DELETE FROM)")
        wrote = 1
      }
      if (!wrote && lower ~ /(^|[^[:alnum:]_])replace[[:space:]]+into[[:space:]]/) {
        report("raw SQL data write (REPLACE INTO)")
        wrote = 1
      }
      if (!wrote && lower ~ /(^|[^[:alnum:]_])truncate[[:space:]]+table[[:space:]]/) {
        report("raw SQL data write (TRUNCATE TABLE)")
        wrote = 1
      }

      if (is_db) {
        if (!wrote && lower ~ /db::[[:space:]]*(insert|update|delete|statement|unprepared|affectingstatement)[[:space:]]*\(/) {
          report("data-writing DB:: call")
          wrote = 1
        }
        if (!wrote && lower ~ /->[[:space:]]*(insert|insertgetid|update|updateorinsert|upsert|delete|deleteorfail|increment|decrement|truncate)[[:space:]]*\(/) {
          report("data-writing query builder call (DB::table(...)->insert/update/delete)")
          wrote = 1
        }
        if (!wrote) {
          if (stmt_file ~ /2026_12_07_000004_add_schema_version_and_case_insensitive_email_index\.php$/ && stmt_line == 68) {
            whitelisted = 1
          }
          if (stmt_file ~ /2026_12_07_000005_add_unique_public_id_indexes\.php$/ && stmt_line == 89) {
            whitelisted = 1
          }

          if (whitelisted) {
            whitelist_uses++
          } else {
            report("DB:: usage is not whitelisted (only the 2 documented read-only guard queries may use DB::)")
          }
        }
      }

      if (wrote) write_count++

      buf = ""
      have_stmt = 0
      stmt_line = 0
      stmt_file = ""
    }
  ' "${migration_files[@]}")
fi

printf 'check-migrations: measured %d migrations (%d baseline + %d additive), %d archived, %d data-writing, %d legacy names, %d read-only guard queries\n' \
  "$total" "$baseline_count" "$additive_count" "${#archive_files[@]}" "$write_count" "$legacy_hits" "$whitelist_uses"

if (( problems > 0 )); then
  printf 'check-migrations: FAILED (%d problem(s))\n' "$problems" >&2
  exit 1
fi

archived_list=""
for archived in "${ARCHIVED_FILES[@]}"; do
  if [[ -z "$archived_list" ]]; then
    archived_list="$archived"
  else
    archived_list="$archived_list, $archived"
  fi
done
printf 'check-migrations: archived %d: %s\n' "${#ARCHIVED_FILES[@]}" "$archived_list"
printf 'check-migrations: OK — %d migrations (%d baseline + %d additive), %d data-writing, %d legacy names\n' \
  "$total" "$baseline_count" "$additive_count" "$write_count" "$legacy_hits"
