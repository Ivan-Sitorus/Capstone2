# Customer navigation — top bar on tablet/desktop (Option A)

- Date: 2026-12-15
- Branch: `modernization/integration`
- Commit subject: `feat(customer): move navigation to a top bar on tablet and desktop`
- Scope: customer navigation only (shared tab config, top/bottom nav swap, responsive CSS, unit tests, Playwright baselines/evidence).
- No composer, backend, views, error-page, or vendor changes. No push.

## Verdict

Below 768px the mobile bottom navigation is unchanged (including the Keranjang
tab and `NavCountBadge`). At 768px and above the bottom navigation is removed
and the same three destinations (Menu, Riwayat, Tentang) render as an inline
horizontal top navigation inside the customer header area, while the cart stays
in the menu aside. All verification gates are green:

- Vitest: **26 files / 238 tests passed** (CustomerLayout file: 16 passed)
- Typecheck: passed
- Lint: **0 errors**, 8 pre-existing warnings (no new warnings from changed files)
- Stylelint: passed
- Build: passed (`app-ByzpPsww.css` 129.74 kB, 20.32 kB gzip)
- Playwright visual spec: **32/32 passed** after baseline update
- Playwright full Chromium suite: **105/105 passed** (see environment note below)

## What changed

### JavaScript / components

- **`resources/js/features/customer/components/customerNav.ts`** (new) — single
  source of truth for labels, icons, keys, order, and route names:
  `Menu`, `Keranjang`, `Riwayat`, `Tentang`. `customerNavTabs({ includeCart })`
  filters the cart tab for the top navigation; the bottom navigation keeps all
  four when mobile.
- **`resources/js/features/customer/components/TopNav.tsx`** (new) — renders
  `<div class="customer-topbar"><nav class="top-nav" aria-label="Navigasi pelanggan">`
  with inline horizontal links (icon + label), `aria-current="page"` on the
  active tab, `aria-hidden="true"` icons, no cart tab. Uses the shared config.
- **`resources/js/features/customer/components/BottomNav.tsx`** — switched from
  a local tab array to `customerNavTabs({ includeCart: isMobile })`. Markup,
  order, label/badge DOM ordering, `aria-label`, and badge behaviour are
  unchanged on mobile.
- **`resources/js/Layouts/CustomerLayout.tsx`** — uses `useIsMobile()` to render
  exactly one navigation landmark:
  - mobile (`<768px`): `<BottomNav>` after content (fixed bottom bar)
  - tablet/desktop (`>=768px`): `<TopNav>` in normal flow above
    `#main-content` (so the skip link still skips the nav)
  - `showBottomNav={false}` (identity entry) hides both navigations.

### CSS

- **`resources/css/features/customer/shell.css`** — added `.customer-topbar`
  (hidden by default; shown by the `>=768px` rule) and `.top-nav*` styles:
  inline flex list, 40px min target, `--focus-ring` on `:focus-visible`, active
  state as inverse pill matching the app's chip/nav active language, hover
  states scoped to `(hover: hover) and (pointer: fine)`.
- **`resources/css/features/customer/responsive.css`** — at `@media (width >= 768px)`:
  - removed the desktop floating-pill `.bottom-nav` / `.bottom-nav__*`
    overrides (position/width/title/radius/shadow/icon overrides);
  - `.bottom-nav { display: none; }` remains as a defensive accessibility-tree
    guard (JS also swaps the component out);
  - `.customer-topbar` becomes a flex row, right-aligned with
    `--shell-gutter-lg` and `--space-4` top padding;
  - `.app-shell__inner` bottom padding/height reservation reduced from
    `--bottom-nav-height + safe + space-6` to `--safe-bottom`
    (redundant `[data-nav='false']` override removed);
  - `.cart-aside__inner` `max-height` no longer subtracts
    `--bottom-nav-height` (viewport-locked card grows into the freed space);
  - `.menu-page__main` bottom padding reduced from
    `--bottom-nav-height + safe + space-8` to `--space-8`.
  - Mobile `@media (width >= 480px)` rules and all base mobile padding rules
    are untouched.

### Tests / harness

- **`tests/js/components/CustomerLayout.test.tsx`** — added coverage for:
  desktop renders only the top nav (3 tabs, no cart), mobile renders only the
  bottom nav (4 tabs including cart), exactly one `navigation` landmark per
  breakpoint, active tab carries `aria-current="page"`, top nav has no active
  state for `cart`, and `showBottomNav={false}` hides the top nav too.
- **`tests/playwright/visual.spec.ts`** — resolves the first seeded
  `cafe_tables.short_code` from `E2E_DB_FILE` instead of hardcoding
  `MEJA0001`. This is required because concurrent commit `e588f0f1`
  (`fix(seed): use random short codes for demo tables`) changed the demo seed
  to random 8-character short codes; without this the visual scenarios
  `/pelanggan?meja=MEJA0001` returned 404. No scenario, assertion, viewport, or
  screenshot contract changed.

## Breakpoint behaviour

| Viewport | Navigation surface | Tabs | Cart | Bottom nav space reservation |
| --- | --- | --- | --- | --- |
| `< 768px` (mobile) | Fixed bottom nav, unchanged markup/CSS | Menu, Keranjang, Riwayat, Tentang | Tab present, `NavCountBadge` unchanged (capped 9+, `aria-label="Keranjang, N item"`) | Kept exactly as before (`--bottom-nav-height` base padding) |
| `>= 768px` (tablet, shell max 960px) | Inline top nav in `.customer-topbar` above page header; bottom nav absent | Menu, Riwayat, Tentang | No tab; cart shown in the menu aside (dedicated cart route redirects to menu) | Removed; `.app-shell__inner` only `--safe-bottom`; menu main `--space-8`; aside max-height no longer subtracts nav height |
| `>= 1024px` (desktop, shell max 1200px) | Same top nav, right-aligned inside shell gutter | Menu, Riwayat, Tentang | No tab; cart aside | Same removals as 768px |
| Any width with `showBottomNav=false` (identity entry) | None | — | — | `data-nav="false"` keeps content-only layout |

Accessibility contract: a single `<nav aria-label="Navigasi pelanggan">` exists
in the DOM at any viewport; active link has `aria-current="page"`; focus is
visible via `--focus-ring`; the swapped/unmounted nav is absent from the
accessibility tree; the CSS also hides `.bottom-nav` at `>=768px` and
`.customer-topbar` below `768px` (`display: none`) as a defensive guard.

## Playwright before/after counts

| Run | Result | Details |
| --- | --- | --- |
| Visual spec before baseline update (`playwright-visual-before-update.log`) | 26 passed, **6 failed** (expected) | Failures only: `customer-menu @768/1024/1440`, `customer-cart @768/1024/1440` — all pixel-ratio diffs from the new top nav + removed floating pill/padding shift |
| Snapshot regeneration (`--update-snapshots`) | 32 passed | Exactly 6 snapshots regenerated, listed below |
| Visual spec second run (`playwright-visual-after.log`) | **32 passed** | All 32 snapshots byte-identical (0 differing pixels); static a11y smoke 0 findings in all 32; axe 0 critical / 0 serious on all 32 (customer-menu 2 pre-existing moderate, customer-cart 3 moderate @360 / 2 moderate at >=768, identity 0/0/0/0); horizontal overflow `<= 1px` assertions passed in all 32; console errors 0 |
| Full Chromium suite (`playwright-full-chromium.log`) | **105 passed** | Includes css-budget, customer-menu-ux, customer-typography (menu/cart/history/about × 4 widths), e2e-critical, password-toggle, qa-evidence, receivables, smoke, typescript-cutover, visual (32) |

### Baseline files changed (6)

- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-menu-768.png`
- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-menu-1024.png`
- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-menu-1440.png`
- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-cart-768.png`
- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-cart-1024.png`
- `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-cart-1440.png`

Unchanged, byte-identical baselines: `customer-menu-360`, `customer-cart-360`,
`customer-identity` (all 4 widths), `public-receipt` (all 4), all cashier
surfaces, `admin-login` (all 4). The 360px mobile nav rendering is unchanged.

### Environment notes (not product regressions)

- `tests/playwright/e2e-critical.spec.ts` defaults to
  `http://127.0.0.1:8010` and `E2E_TABLE_CODE=MEJA0001`, while
  `playwright.config.ts` manages `http://127.0.0.1:8000`. For the full 105-test
  run a separate local server was started on `127.0.0.1:8010` with its own
  seeded SQLite database (first table short code set to `MEJA0001`), so
  e2e-critical did not mutate the 8000 database used by the visual snapshots.
  Without that separate 8010 server the 8 e2e-critical tests fail with
  `ERR_CONNECTION_REFUSED` (pre-existing harness default, outside this change).
- The visual baseline update and second run were also executed with the
  standard `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts --project=chromium`
  (managed 8000 server, fresh seed) and passed 32/32.

## CSS budget impact

From the Playwright CSS budget gate (`css-budget.spec.ts`, gzip level 6,
non-Filament):

- Total non-Filament CSS: **20,317 B gzip (19.84 KB)** / 122,880 B budget
  (`assets/app-ByzpPsww.css`)
- Every non-Filament route (customer + cashier + receipt): **20,317 B gzip
  (19.84 KB)** / 61,440 B per-route budget
- Filament theme (excluded): 71,340 B gzip (69.67 KB)

Vite build output: `app-ByzpPsww.css` = 129.74 kB raw / 20.32 kB gzip. Compared
with the pre-task P8-12c build log (`app-CB_kYmjk.css` = 129.02 kB raw / 20.27 kB
gzip): **+0.72 kB raw, +0.05 kB gzip (~51 B)**. Both budgets remain far below
their limits.

## Visual review notes / residual risks

- The top bar is in normal flow (not sticky) and right-aligned; it adds ~56px
  above the page header on tablet/desktop, pushing the menu greeting/search and
  centered History/About titles down. It does not overlap the greeting, search
  box, chips, menu grid, cart aside, or history/about content.
- Mobile baselines at 360px are byte-identical, confirming no mobile regression.
- Receipt pages use their standalone `.app-shell.receipt-page` (not
  `CustomerLayout`); their baselines are unchanged and unaffected. The history
  receipt modal is also unaffected.
- Customer payment/order pages inherit the same top nav; payment pages pass
  `activeTab="cart"` which intentionally has no active top tab because cart is
  not part of the top navigation. No payment-page visual baseline exists.
- `resources/css/system/primitives.css` still offsets `.ds-toast-region` from
  the bottom by `--bottom-nav-height` globally; on customer tablet/desktop the
  toast therefore floats slightly higher above the viewport bottom than a
  zero-nav layout needs. It does not overlap or clip the top navigation or
  page content; the file is outside this lane's allowed CSS scope.
