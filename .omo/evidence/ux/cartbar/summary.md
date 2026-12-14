# Customer cart-bar badge removal and desktop toast offset

- Date: 2026-12-15
- Branch: `modernization/integration`
- Commit subject: `fix(customer): drop redundant cart-bar badge and lift desktop toasts`
- Scope: mobile customer cart bar markup/CSS, shared desktop toast offset, Playwright contract test + evidence. No composer, PHP, seeders, layouts, or unrelated CSS touched. No push.

## What changed

1. **Mobile cart bar no longer renders the redundant count badge**
   - `resources/js/features/customer/pages/Menu/Index.tsx`: removed `<NavCountBadge count={count} max={9} className="cart-bar__badge" />` from `.cart-bar__icon` and removed the now-unused `NavCountBadge` import. Cart icon, `{count} item di keranjang`, total, and "Lihat Keranjang →" CTA are unchanged.
   - `resources/css/features/customer/menu.css`: deleted the now-unused `.cart-bar__badge` rule.
   - `tests/playwright/customer-menu-ux.spec.ts`: updated the "customer cart bar" test to assert `.cart-bar .nav-count-badge` count is `0`, `.cart-bar__count` is `89 item di keranjang`, and the bottom-nav Keranjang badge still shows `9+` with `aria-hidden="true"`. The `9+` cap coverage moved to `.bottom-nav .nav-count-badge`.

2. **Desktop toast region no longer reserves mobile bottom-nav space**
   - `resources/css/system/primitives.css`: added, adjacent to `.ds-toast-region`:
     ```css
     @media (width >= 768px) {
         .ds-toast-region {
             bottom: calc(var(--safe-bottom) + var(--space-4));
         }
     }
     ```
   - Mobile base value `bottom: calc(var(--bottom-nav-height) + var(--safe-bottom) + var(--space-4));` is unchanged.

## Verification

- Vitest: **27 files / 239 tests passed** (`npx vitest run`). No JS test asserted the cart-bar badge; `tests/js/features/customer/MenuIndex.test.tsx` only asserts `.cart-bar__total` and cart-bar text and stayed green.
- Typecheck: passed (`npm run typecheck`).
- Lint: passed with **0 errors**, 8 pre-existing warnings (`npm run lint`; warning in `Menu/Index.tsx:171` is pre-existing `react-hooks/set-state-in-effect`, not from this change).
- Stylelint: passed (`npm run stylelint`).
- Build: passed (`npm run build`; `public/build/assets/app-CsSQHPep.css` 129.78 kB raw, gzip 20.32 kB Vite / 20320 B gzip level 6).

### CSS gzip delta

- Before (previous lane build `app-ByzpPsww.css`): **20317 B gzip** (level 6, CSS budget total).
- After (`app-CsSQHPep.css`): **20320 B gzip** (level 6, CSS budget total).
- Delta: **+3 B gzip** (+0.04 kB raw: 129.74 kB → 129.78 kB). Budget remains far below limits (20320 B / 122880 B total).

### Toast offset browser check (`toast-offset.json`)

Injected `.ds-toast-region` into `/kasir/login` in Chromium and read computed `bottom`:

| Viewport | Computed `bottom` | Expected |
| --- | --- | --- |
| 360px | 80px (`64 + 0 + 16`) | mobile value unchanged |
| 767px | 80px (`64 + 0 + 16`) | mobile value unchanged |
| 768px | 16px (`0 + 16`) | media override active |
| 1024px | 16px (`0 + 16`) | media override active |

### Playwright Chromium

Full run (`PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium`, log `playwright-chromium-first.log`): **94 passed, 11 failed**.

- **Customer menu UX test passed**, including the updated cart-bar/bottom-nav badge contract (`customer cart bar › omits the cart-bar count badge and caps the bottom-nav badge at 9+`).
- All customer-menu, customer-cart, customer-identity, customer-typography, qa-evidence, css-budget, smoke, password-toggle, receivables, typescript-cutover tests passed.
- **8 failures: `e2e-critical.spec.ts` only** — `net::ERR_CONNECTION_REFUSED at http://127.0.0.1:8010/...`. That spec defaults to port 8010 when `BASE_URL` is unset; this is the known isolated-lane limitation noted by the previous lane. Not caused by this change.
- **3 failures: `visual.spec.ts public-receipt @360/@768/@1024`** (1440 passed within the <=1% ratio). This is **not caused by this change**: the shared worktree currently contains another lane's uncommitted `database/seeders/DemoCafeSeeder.php` (plus `app/Services/Orders/CustomerOrderPlacement.php`), and a fresh `migrate:fresh --seed` now produces a different seeded order #1 (different customer/items/payment history), so the public-receipt baseline content differs. Our selectors (`.cart-bar__badge`, `.ds-toast-region`) do not exist on the public receipt. These baselines were **not regenerated** to avoid pulling unrelated seeder-driven changes into this commit.

#### Visual/axe confirmation (run twice)

Because the public-receipt baseline drift is unrelated and seeded-data dependent, the visual spec was run twice with `--grep-invert "public-receipt"` (`visual-run1.log` / `visual-run1-junit.xml`, `visual-run2.log` / `visual-run2-junit.xml`):

- Run 1: **28/28 passed**; Run 2: **28/28 passed**.
- All 28 scenarios report **axe 0 critical, 0 serious**, static a11y smoke 0 findings, console errors 0, horizontal overflow <= 1px assertions passed.
- All 12 customer snapshots (`customer-menu`, `customer-cart`, `customer-identity` × 4 widths) plus `admin-login` and `kasir-login` are **byte-identical (0 differing pixels)** in both runs.
- `kasir-dashboard` and `kasir-create-order` (8 snapshots) reported bytes differ within the enforced <=1% pixel ratio in both runs (pre-existing seeded-data drift from the concurrent seeder change; identical result across both runs).

### Baselines changed/regenerated

- **None.** No files under `tests/playwright/__screenshots__/` were modified. The two UI changes do not alter any existing visual baseline scenario: the cart bar is only rendered on mobile menu with a non-empty cart (not present in `visual.spec.ts` scenarios), and the toast region is not captured in any baseline.
