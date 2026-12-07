# P8-12c — fix the two serious axe findings from P8-12b

- Date: 2026-12-08
- Branch: `modernization/integration`
- Commit subject: `fix(a11y): focus scroll region and align cart label`
- Base commit: `a44d97f3` (`test(e2e): add axe accessibility gate`)
- Scope written: `resources/js/features/cashier/pages/Dashboard.tsx`,
  `resources/js/features/customer/components/BottomNav.tsx`,
  `.omo/evidence/P8-12c/**`.
  No backend, CSS, plan, package, or `tests/playwright/visual.spec.ts` change
  was needed (the axe assertions were already correct).

## Verdict

**Both serious findings are fixed. Chromium gate is green: 32/32 passed,
0 critical, 0 serious.** Moderate findings from P8-12b remain (29 rule-level
counts, all pre-existing and outside this task's scope). This is **Chromium
only**; Firefox/WebKit remain skipped by the existing
`browserName !== 'chromium'` guard. No cross-browser result is claimed.

## 1. `scrollable-region-focusable` on `/kasir/dashboard`

Source: `resources/js/features/cashier/pages/Dashboard.tsx:85-90` (was line 83).

The `.cashier-table-wrap` element now has:

```tsx
<div
    className="cashier-table-wrap"
    role="region"
    aria-label="Transaksi Terbaru"
    tabIndex={0}
>
```

No class, style, or structural change: visual snapshots at 360/768/1024/1440
are byte-identical. `role="region"` + `aria-label` gives the scroll container
a name, and `tabIndex={0}` makes it keyboard reachable so keyboard-only users
can scroll the overflowing table.

Direct probe (`.omo/evidence/P8-12c/probe.log`):

| Width | clientWidth / scrollWidth | tabindex | role | aria-label | `focus()` works | axe rule |
| --- | --- | --- | --- | --- | --- | --- |
| 360 | 262 / 720 (overflows) | 0 | region | Transaksi Terbaru | yes | passes |
| 768 | 410 / 720 (overflows) | 0 | region | Transaksi Terbaru | yes | passes |
| 1024 | 642 / 720 (overflows) | 0 | region | Transaksi Terbaru | yes | passes |
| 1440 | 1034 / 1034 (no overflow) | 0 | region | Transaksi Terbaru | yes | not applicable (no violation) |

## 2. `label-content-name-mismatch` on `/pelanggan/keranjang` @360

Source: `resources/js/features/customer/components/BottomNav.tsx:43-56`.

### Root cause (more subtle than the P8-12b description)

axe's `label-content-name-mismatch` compares tokenised **visible text**
(`axe.utils.visibleVirtual`) against the tokenised accessible name as a
contiguous subsequence. The count badge sits before the label in DOM order and
there was no text-node whitespace between them, so the visible text was
**`"2Keranjang"` — one `Intl.Segmenter` token `2keranjang`** — not
`"Keranjang 2"`. A temporary probe against the unfixed DOM (run before the
fix and not retained as a separate log) confirmed that
**every** candidate failed, including comma-free `"Keranjang 2"`,
`"2 Keranjang item"`, and even `"2Keranjang 2 item"`. Simply removing the
comma, as the issue suggested, would not have fixed the rule.

### Fix

Two coordinated, layout-neutral changes in `BottomNav.tsx`:

1. The label span now precedes the icon wrapper in DOM order, and the icon
   wrapper uses `style={{ order: -1 }}` so the flex-column still renders the
   icon first. A `{' '}` separator keeps the label and badge count separate
   visible-text tokens. The whitespace-only flex child and `order` do not
   change geometry: the icon wrapper and label rectangles are identical to
   the pre-fix values (111.375/747, 40×28 and 106.859/779, 49.03×10).
   The DOM now yields visible text **`"Keranjang 2"`**.
2. The existing `aria-label` is preserved exactly: `"Keranjang, 2 item"`.
   Its tokens are `[keranjang, 2, item]`, which contain the visible tokens
   `[keranjang, 2]` contiguously, so the rule passes and count semantics are
   unchanged. Keeping the comma also keeps the existing unit test
   `tests/js/components/CustomerLayout.test.tsx` (which asserts the accessible
   name `"Keranjang, 2 item"`) green without editing a non-allowed file.

Direct probe (`probe.log`): `ariaLabel: "Keranjang, 2 item"`,
`textContent: "Keranjang 2"`, rule `label-content-name-mismatch` passes,
0 violations.

## Playwright / axe results (final code)

Command: `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts --project=chromium`

- **32 passed / 0 failed, exit 0, 3.8m** (`playwright-visual.log`)
- **32/32 visual snapshots byte-identical (0 differing pixels)** (`visual-diffs.txt`)
- **axe totals over 32 runs: 0 critical, 0 serious, 29 moderate, 0 minor**
  (`axe-summaries.txt`, `axe-reports.txt`)
- Static a11y smoke: 0 findings in all 32 runs
- Horizontal overflow check: 0 findings in all 32 runs
- Console/page errors: 0 in all 32 runs

### axe matrix (critical/serious/moderate/minor)

| Surface | 360 px | 768 px | 1024 px | 1440 px |
| --- | --- | --- | --- | --- |
| `kasir-login` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |
| `kasir-dashboard` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |
| `kasir-create-order` | 0/0/1/0 | 0/0/1/0 | 0/0/1/0 | 0/0/1/0 |
| `customer-identity` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |
| `customer-menu` | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `customer-cart` | 0/0/3/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `public-receipt` | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 | 0/0/2/0 |
| `admin-login` | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 | 0/0/0/0 |

`customer-cart` at 768/1024/1440 follows the app's existing redirect to
`/pelanggan/menu`, so those cells report the menu surface.

### Remaining moderate findings (not gated, pre-existing)

- `kasir-create-order` (all widths): `page-has-heading-one` — 4 rule-counts.
- `customer-menu` (all widths): `landmark-one-main`, `region` — 8 rule-counts.
- `customer-cart` @360: `heading-order`, `landmark-one-main`, `region`;
  @768/1024/1440: `landmark-one-main`, `region` — 9 rule-counts.
- `public-receipt` (all widths): `landmark-one-main`, `region` — 8 rule-counts.

Total 29 moderate rule-counts, matching P8-12b's moderate baseline; no new
moderate finding was introduced.

## Other checks

Command results:

| Check | Command | Result |
| --- | --- | --- |
| Typecheck | `npm run typecheck` | exit 0, no output (`typecheck.log`) |
| Lint (repo) | `npm run lint` | exit 0, 0 errors, 8 pre-existing warnings in untouched files; none in the two changed files (`lint.log`) |
| Lint (changed) | `npx eslint <two changed files>` | exit 0, no output (`lint-changed-files.log`) |
| Build | `npm run build` | exit 0, 2992 modules, built in 18.95s (`build.log`) |
| Unit (related) | `npx vitest run tests/js/components/CustomerLayout.test.tsx` | 9/9 passed (`vitest-customer-layout.log`) |

Build-only warnings are pre-existing (unresolved `/images/wallpaper-botanical.*`
runtime references).

## Files changed

- `resources/js/features/cashier/pages/Dashboard.tsx` — focusable named scroll region.
- `resources/js/features/customer/components/BottomNav.tsx` — visible-text ordering
  plus whitespace separator; aria-label unchanged (`Keranjang, 2 item`).
- `.omo/evidence/P8-12c/**` — this summary and raw logs.

`tests/playwright/visual.spec.ts` was **not** modified.
