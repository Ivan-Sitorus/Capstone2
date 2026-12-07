#!/usr/bin/env bash
# Documentation guard for the active MinePOS docs.
#
# Scope: README.md, CLAUDE.md, and docs/**/*.md except docs/archive/** and
# docs/plan/** (historical material). The guard checks:
#   1. relative links and in-repo anchors resolve;
#   2. inline repository paths exist (needs-review docs are link-checked but
#      their known-stale inline path refs are not enforced);
#   3. forbidden runtime database terms (pgsql/postgres/mysql/mariadb/tidb/
#      sqlsrv/mssql/SQL Server) do not appear;
#   4. stale stack versions/profiles (Bootstrap 4/5, IndexedDB, Inertia v2,
#      Laravel 10-12, PHP 8.0-8.3, Node 18/20/22, Filament 3/4, Livewire 3,
#      Tailwind 3, React 18, Vite 4-6, PHPUnit 9-12, four profiles) do not
#      appear as current claims;
#   5. docs/README.md index rows have owner/status/last_verified metadata and
#      every sensitive env template key is documented in the secret matrix;
#   6. env templates contain no real secret values.
#
# Runtime-generated paths (storage/, .omo/evidence/, SQLite files) and
# needs-review docs are intentionally skipped for the inline-path check.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

if ! command -v node >/dev/null 2>&1; then
  echo "check-docs: node is required to run the docs guard" >&2
  exit 2
fi

node - <<'NODE'
'use strict';

const { readFileSync, existsSync } = require('node:fs');
const { dirname, resolve, relative, sep } = require('node:path');
const { execFileSync } = require('node:child_process');

const root = process.cwd();
const problems = [];
const warnings = [];

function fail(message) {
  problems.push(message);
}

function warn(message) {
  warnings.push(message);
}

function posix(filePath) {
  return filePath.split(sep).join('/');
}

function rel(filePath) {
  return posix(relative(root, filePath));
}

function lineAt(text, index) {
  return text.slice(0, index).split('\n').length;
}

function mask(match) {
  return match.replace(/[^\n]/g, ' ');
}

function maskFenced(text) {
  return text.replace(/^ {0,3}(`{3,}|~{3,})[^\n]*\n[\s\S]*?^ {0,3}\1[ \t]*$/gm, mask);
}

function maskComments(text) {
  return text.replace(/<!--[\s\S]*?-->/g, mask);
}

function maskInlineCode(text) {
  return text.replace(/(`+)([^\n]*?)\1/g, (match) => mask(match));
}

function decodePart(value) {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

function isActiveDoc(file) {
  if (!file.endsWith('.md')) return false;
  if (file === 'README.md' || file === 'CLAUDE.md') return true;
  if (!file.startsWith('docs/')) return false;
  return !file.startsWith('docs/archive/') && !file.startsWith('docs/plan/');
}

function trackedDocs() {
  const output = execFileSync(
    'git',
    ['ls-files', '--cached', '--others', '--exclude-standard', '--', 'README.md', 'CLAUDE.md', 'docs'],
    { cwd: root, encoding: 'utf8' },
  );
  return output
    .split(/\r?\n/)
    .map((file) => file.trim())
    .filter((file) => file && isActiveDoc(file))
    .sort();
}

const activeDocs = trackedDocs();
if (activeDocs.length === 0) {
  fail('no active documentation files were found');
}

const activeSet = new Set(activeDocs);

// ---------------------------------------------------------------------------
// docs/README.md index metadata
// ---------------------------------------------------------------------------
const indexedDocs = new Set();
const needsReview = new Set();
const indexPath = resolve(root, 'docs/README.md');
let indexRows = 0;
let planRows = 0;

if (!existsSync(indexPath)) {
  fail('docs/README.md is missing');
} else {
  const indexLines = readFileSync(indexPath, 'utf8').split(/\r?\n/);
  const allowedStatuses = new Set(['current', 'draft', 'blocked', 'needs-review']);
  const rowPattern = /^\|\s*\[`?([^`\]]+)`?\]\(([^)]+)\)\s*\|/;

  indexLines.forEach((line, lineIndex) => {
    const match = line.match(rowPattern);
    if (!match) return;

    const target = match[2].trim();
    if (target.startsWith('plan/')) {
      planRows += 1;
      return;
    }
    if (!target.endsWith('.md')) return;

    const cells = line.split('|').map((cell) => cell.trim());
    // ['', link, owner, status, last_verified, notes, '']
    if (cells.length < 7) {
      warn(`docs/README.md:${lineIndex + 1}: index row has fewer than 5 columns`);
      return;
    }

    const owner = cells[2];
    const status = cells[3];
    const lastVerified = cells[4];
    const resolvedTarget = resolve(dirname(indexPath), decodePart(target.split('#')[0]));

    if (!owner || owner === '-') {
      fail(`docs/README.md:${lineIndex + 1}: missing owner for ${target}`);
    }
    if (!allowedStatuses.has(status)) {
      fail(`docs/README.md:${lineIndex + 1}: invalid status "${status}" for ${target}`);
    }
    if (!/^\d{4}-\d{2}-\d{2}(?:\s+\([^)]+\))?$/.test(lastVerified)) {
      fail(`docs/README.md:${lineIndex + 1}: invalid last_verified "${lastVerified}" for ${target}`);
    }
    if (!existsSync(resolvedTarget)) {
      fail(`docs/README.md:${lineIndex + 1}: index target does not exist: ${target}`);
    } else if (!activeSet.has(rel(resolvedTarget))) {
      warn(`docs/README.md:${lineIndex + 1}: index target is outside active docs: ${target}`);
    }

    if (indexedDocs.has(resolvedTarget)) {
      fail(`docs/README.md:${lineIndex + 1}: duplicate index entry for ${target}`);
    }
    indexedDocs.add(resolvedTarget);
    if (status === 'needs-review') needsReview.add(rel(resolvedTarget));
    indexRows += 1;
  });
}

const unindexed = activeDocs.filter((file) => file !== 'docs/README.md' && !indexedDocs.has(resolve(root, file)));
for (const file of unindexed) {
  warn(`${file} is not listed in the docs/README.md index (owner/status/last_verified)`);
}

// ---------------------------------------------------------------------------
// Relative links and anchors
// ---------------------------------------------------------------------------
const anchorCache = new Map();

function anchorsFor(filePath) {
  if (anchorCache.has(filePath)) return anchorCache.get(filePath);
  const text = maskComments(maskFenced(readFileSync(filePath, 'utf8')));
  const anchors = new Set();

  for (const match of text.matchAll(/<a\b[^>]*\b(?:id|name)\s*=\s*["']([^"']+)["'][^>]*>/gi)) {
    anchors.add(match[1]);
  }

  const seen = new Map();
  for (const match of text.matchAll(/^ {0,3}(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/gm)) {
    const heading = match[2]
      .replace(/<[^>]+>/g, '')
      .replace(/`/g, '')
      .trim();
    if (!heading) continue;

    const base = heading
      .toLowerCase()
      .replace(/[^\p{L}\p{N}\s_-]/gu, '')
      .trim()
      .replace(/\s+/g, '-')
      .replace(/-+/g, '-');
    if (!base) continue;

    const count = seen.get(base) || 0;
    seen.set(base, count + 1);
    anchors.add(count === 0 ? base : `${base}-${count}`);
  }

  anchorCache.set(filePath, anchors);
  return anchors;
}

function normalizeLinkTarget(raw) {
  let target = raw.trim();
  if (target.startsWith('<') && target.endsWith('>')) {
    return target.slice(1, -1).trim();
  }
  const match = target.match(/^(\S+?)(?:\s+["'(].*)?$/);
  return match ? match[1] : target;
}

let linksChecked = 0;
let fragmentsChecked = 0;
let brokenLinks = 0;

for (const file of activeDocs) {
  const absFile = resolve(root, file);
  const raw = readFileSync(absFile, 'utf8');
  const linkText = maskInlineCode(maskComments(maskFenced(raw)));
  const targets = [];

  for (const match of linkText.matchAll(/\[[^\]]*\]\(([^)\n]+)\)/g)) {
    targets.push({ raw: match[1], index: match.index });
  }
  for (const match of linkText.matchAll(/<(?:a|img|source)\b[^>]*\b(?:href|src)=["']([^"']+)["'][^>]*>/gi)) {
    targets.push({ raw: match[1], index: match.index });
  }
  for (const match of linkText.matchAll(/^ {0,3}\[[^\]]+\]:\s*(\S+)/gm)) {
    targets.push({ raw: match[1], index: match.index });
  }

  for (const entry of targets) {
    const target = normalizeLinkTarget(entry.raw);
    if (!target) continue;
    if (/^(?:[a-z][a-z0-9+.-]*:|\/\/|\/)/i.test(target)) continue;

    linksChecked += 1;

    const hashIndex = target.indexOf('#');
    let pathPart = hashIndex >= 0 ? target.slice(0, hashIndex) : target;
    const fragment = hashIndex >= 0 ? decodePart(target.slice(hashIndex + 1)) : '';
    const queryIndex = pathPart.indexOf('?');
    if (queryIndex >= 0) pathPart = pathPart.slice(0, queryIndex);

    const targetFile = pathPart
      ? resolve(dirname(absFile), decodePart(pathPart))
      : absFile;

    if (!existsSync(targetFile)) {
      brokenLinks += 1;
      fail(`${file}:${lineAt(raw, entry.index)}: missing link target ${target}`);
      continue;
    }

    if (fragment && targetFile.endsWith('.md')) {
      fragmentsChecked += 1;
      if (!anchorsFor(targetFile).has(fragment)) {
        brokenLinks += 1;
        fail(`${file}:${lineAt(raw, entry.index)}: missing anchor #${fragment} in ${rel(targetFile)}`);
      }
    }
  }
}

// ---------------------------------------------------------------------------
// Inline repository paths
// ---------------------------------------------------------------------------
const topLevelPath = /^(?:app|bootstrap|config|database|datamining|docker|docs|k6|lang|public|resources|routes|scripts|storage|tests|tools|\.github|\.omo)\//;
const runtimePath = /^(?:storage\/|\.omo\/evidence\/|public\/build\/|node_modules\/|vendor\/|database\/[^/]+\.sqlite(?:[-.][^/]*)?$)/;
// docs/architecture.md explicitly forbids a Domain layer, so this path must not exist.
const allowedMissingPaths = new Set(['app/Domain']);

let inlinePathsChecked = 0;
let inlinePathsSkippedDocs = 0;
let missingInlinePaths = 0;

for (const file of activeDocs) {
  if (needsReview.has(file)) {
    inlinePathsSkippedDocs += 1;
    continue;
  }

  const absFile = resolve(root, file);
  const raw = readFileSync(absFile, 'utf8');
  const pathText = maskComments(maskFenced(raw));

  for (const match of pathText.matchAll(/`([^`\n]+)`/g)) {
    let token = match[1].trim();
    if (!token) continue;
    if (!token.includes('/') && !token.startsWith('./') && !token.startsWith('../')) continue;
    if (!topLevelPath.test(token) && !token.startsWith('./') && !token.startsWith('../')) continue;

    token = token
      .replace(/#L\d+(?:-L?\d+)?$/, '')
      .replace(/:\d+(?:-\d+)?$/, '')
      .replace(/[.,;:]+$/, '');

    if (!token || runtimePath.test(token)) continue;
    if (/[<>{}$*?[\]|;&='"`~^\\]/.test(token)) continue;
    if (/\s/.test(token)) continue;

    const allowKey = token.replace(/\/$/, '');
    if (allowedMissingPaths.has(allowKey)) continue;
    inlinePathsChecked += 1;

    const candidates = [resolve(root, token), resolve(dirname(absFile), token)];

    let exists = candidates.some((candidate) => existsSync(candidate));
    if (!exists && token.endsWith('.jsx')) {
      exists = candidates.some((candidate) => existsSync(candidate.replace(/\.jsx$/, '.tsx')));
    }
    if (!exists && token.endsWith('.js')) {
      exists = candidates.some((candidate) => existsSync(candidate.replace(/\.js$/, '.ts')));
    }

    if (!exists) {
      missingInlinePaths += 1;
      fail(`${file}:${lineAt(raw, match.index)}: referenced path does not exist: ${token}`);
    }
  }
}

// ---------------------------------------------------------------------------
// Forbidden runtime database terms and stale stack claims
// ---------------------------------------------------------------------------
const forbiddenDatabase = /\b(?:pgsql|postgres(?:ql)?|mysql|mariadb|tidb|sqlsrv|mssql)\b|sql[ \t-]+server/gi;
const stalePatterns = [
  {
    label: 'Bootstrap 4/5',
    pattern: /\bbootstrap(?:\s*|-)(?:4|5)(?:\.\d+)?\b/i,
  },
  {
    label: 'IndexedDB',
    pattern: /\bindexeddb\b/i,
  },
  {
    label: 'Inertia v2',
    pattern: /\binertia\s*(?:v)?2(?:\.\d+)?\b/i,
  },
  {
    label: 'Laravel 10-12',
    pattern: /\blaravel\s*(?:v)?1[012](?:\.\d+)?\b/i,
  },
  {
    label: 'PHP 8.0-8.3',
    pattern: /\bphp\s*(?:v)?8\.[0-3](?:\.\d+)?\b/i,
  },
  {
    label: 'Node 18/20/22',
    pattern: /\bnode(?:\.js)?\s*(?:v)?(?:18|20|22)(?:\.\d+)?\b/i,
  },
  {
    label: 'Filament 3/4',
    pattern: /\bfilament\s*(?:v)?[34](?:\.\d+)?\b/i,
  },
  {
    label: 'Livewire 3',
    pattern: /\blivewire\s*(?:v)?3(?:\.\d+)?\b/i,
  },
  {
    label: 'Tailwind 3',
    pattern: /\btailwind(?:css)?\s*(?:v)?3(?:\.\d+)?\b/i,
  },
  {
    label: 'React 18',
    pattern: /\breact(?:dom)?\s*(?:v)?18(?:\.\d+)?\b/i,
  },
  {
    label: 'Vite 4-6',
    pattern: /\bvite\s*(?:v)?[456](?:\.\d+)?\b/i,
  },
  {
    label: 'PHPUnit 9-12',
    pattern: /\bphpunit\s*(?:v)?(?:9|1[012])(?:\.\d+)?\b/i,
  },
  {
    label: 'four deployment profiles',
    pattern: /\b(?:4|four|empat)\s+(?:profil|profiles?)\b/i,
  },
  {
    label: 'old profile document as active',
    pattern: /docs\/deployment\/(?:tidb-vercel|lan-vps|lite-sqlite)\.md/i,
  },
];

let databaseMatches = 0;
let staleMatches = 0;

for (const file of activeDocs) {
  const raw = readFileSync(resolve(root, file), 'utf8');
  const lines = raw.split(/\r?\n/);

  lines.forEach((line, lineIndex) => {
    forbiddenDatabase.lastIndex = 0;
    for (const match of line.matchAll(forbiddenDatabase)) {
      databaseMatches += 1;
      fail(`${file}:${lineIndex + 1}: forbidden runtime database term "${match[0]}"`);
    }

    for (const stale of stalePatterns) {
      if (stale.pattern.test(line)) {
        staleMatches += 1;
        fail(`${file}:${lineIndex + 1}: stale stack/profile claim (${stale.label}): ${line.trim()}`);
      }
    }
  });
}

// ---------------------------------------------------------------------------
// Environment template and secret-matrix checks
// ---------------------------------------------------------------------------
const envTemplates = ['.env.example', '.env.vercel.example', '.env.testing'].filter((file) =>
  existsSync(resolve(root, file)),
);
const envKeys = new Set();

function collectEnvKeys(text) {
  for (const match of text.matchAll(/^[ \t]*#?[ \t]*([A-Z][A-Z0-9_]*)[ \t]*=/gm)) {
    envKeys.add(match[1]);
  }
}

for (const file of envTemplates) {
  collectEnvKeys(readFileSync(resolve(root, file), 'utf8'));
}

let legacyDbEnvKeys = 0;
const legacyDbEnvPattern = /\b(?:DB_HOST|DB_PORT|DB_USERNAME|DB_PASSWORD|DB_SOCKET|MYSQL_[A-Z0-9_]+|MARIADB_[A-Z0-9_]+|TIDB_[A-Z0-9_]+|PGSQL_[A-Z0-9_]+|SQLSRV_[A-Z0-9_]+)\b/;

for (const file of activeDocs) {
  const raw = readFileSync(resolve(root, file), 'utf8');
  raw.split(/\r?\n/).forEach((line, lineIndex) => {
    const match = line.match(legacyDbEnvPattern);
    if (match) {
      legacyDbEnvKeys += 1;
      fail(`${file}:${lineIndex + 1}: legacy database env key "${match[0]}"`);
    }
  });
}

const sensitiveKeyPattern = /(?:SECRET|TOKEN|PASSWORD|APP_KEY|ACCESS_KEY|PRIVATE_KEY)/;
let secretTemplateValues = 0;

function isPlaceholderValue(value) {
  const cleaned = value.trim().replace(/^["']|["']$/g, '').trim();
  return (
    cleaned === '' ||
    cleaned === 'null' ||
    /^<[^>]*>$/.test(cleaned) ||
    /^\$\{[^}]+\}$/.test(cleaned)
  );
}

for (const file of ['.env.example', '.env.vercel.example']) {
  if (!existsSync(resolve(root, file))) continue;
  const lines = readFileSync(resolve(root, file), 'utf8').split(/\r?\n/);
  lines.forEach((line, lineIndex) => {
    const match = line.match(/^\s*([A-Z][A-Z0-9_]*)\s*=(.*)$/);
    if (!match) return;
    if (!sensitiveKeyPattern.test(match[1])) return;
    if (isPlaceholderValue(match[2])) return;
    secretTemplateValues += 1;
    fail(`${file}:${lineIndex + 1}: sensitive key ${match[1]} must be empty or a placeholder`);
  });
}

let secretSensitiveKeys = 0;
let undocumentedSensitiveKeys = 0;
const secretsPath = resolve(root, 'docs/security/secrets.md');
const secretsText = existsSync(secretsPath) ? readFileSync(secretsPath, 'utf8') : '';
const sensitiveTemplateKeys = [...envKeys].filter((key) => sensitiveKeyPattern.test(key));

for (const key of sensitiveTemplateKeys) {
  secretSensitiveKeys += 1;
  if (!secretsText.includes(key)) {
    undocumentedSensitiveKeys += 1;
    fail(`docs/security/secrets.md: sensitive env key ${key} is not documented`);
  }
}

const appendixKeys = new Set();
const planPath = resolve(root, 'docs/plan/minepos-sqlite-modernization.md');
if (existsSync(planPath)) {
  const planText = readFileSync(planPath, 'utf8');
  const appendixStart = planText.indexOf('### A. Environment variable matrix per profil');
  const appendixEnd = planText.indexOf('### B. Capability matrix', appendixStart);
  if (appendixStart >= 0 && appendixEnd > appendixStart) {
    const appendix = planText.slice(appendixStart, appendixEnd);
    for (const match of appendix.matchAll(/`([^`]+)`/g)) {
      for (const part of match[1].split(' / ')) {
        const key = part.trim();
        if (/^[A-Z][A-Z0-9_]{2,}$/.test(key)) appendixKeys.add(key);
      }
    }
  }
}

const envKeySuffix = /_(?:KEY|KEYS|TOKEN|SECRET|URL|HOST|PORT|DRIVER|STORE|LIFETIME|COOKIE|PROFILE|DISK|CHANNEL|LEVEL|ENCRYPT|CONNECTION|DATABASE|USERNAME|PASSWORD|MAILER|CODE|ID|QUEUE|PROXIES|TYPE|PATH|DIR|MODE)$/;
const allowedSecurityKeys = new Set(['VITE_', 'VITE_APP_KEY']);
let securityEnvKeysChecked = 0;
let unknownSecurityEnvKeys = 0;

for (const file of activeDocs.filter((entry) => entry.startsWith('docs/security/'))) {
  const raw = readFileSync(resolve(root, file), 'utf8');
  for (const match of raw.matchAll(/`([A-Z][A-Z0-9_]{2,})`/g)) {
    const key = match[1];
    if (!envKeySuffix.test(key)) continue;
    securityEnvKeysChecked += 1;
    if (allowedSecurityKeys.has(key)) continue;
    if (envKeys.has(key) || appendixKeys.has(key)) continue;
    unknownSecurityEnvKeys += 1;
    fail(`${file}:${lineAt(raw, match.index)}: env key ${key} is not in .env templates or Appendix A`);
  }
}

// ---------------------------------------------------------------------------
// Report
// ---------------------------------------------------------------------------
console.log(`check-docs: root ${root}`);
console.log(`check-docs: active docs ${activeDocs.length} (README.md, CLAUDE.md, docs/** except archive/plan)`);
console.log(`check-docs: docs index ${indexRows} active rows, ${planRows} plan row(s), ${unindexed.length} unindexed active doc(s)`);
console.log(`check-docs: links ${linksChecked} checked, ${fragmentsChecked} fragment(s), ${brokenLinks} broken`);
console.log(
  `check-docs: inline paths ${inlinePathsChecked} checked, ${inlinePathsSkippedDocs} needs-review doc(s) skipped, ${missingInlinePaths} missing`,
);
console.log(
  `check-docs: forbidden database terms ${databaseMatches}; stale stack/profile claims ${staleMatches}`,
);
console.log(
  `check-docs: env ${envKeys.size} template keys, ${secretSensitiveKeys} sensitive keys (${undocumentedSensitiveKeys} undocumented), ${securityEnvKeysChecked} security env keys checked, ${legacyDbEnvKeys} legacy DB keys, ${unknownSecurityEnvKeys} unknown security keys, ${secretTemplateValues} secret-like template values`,
);

for (const warning of warnings) {
  console.log(`check-docs: WARN ${warning}`);
}

if (problems.length > 0) {
  console.error(`check-docs: FAIL (${problems.length} problem(s))`);
  for (const problem of problems) {
    console.error(`- ${problem}`);
  }
  process.exit(1);
}

console.log('check-docs: OK');
NODE
