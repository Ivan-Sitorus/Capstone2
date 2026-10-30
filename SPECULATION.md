# T21 Speculation — React feature folders (cashier, customer, receipt)

Branch: `spec/T21-from-T18` (worktree `/home/nioha/projects/wt/spec-T21`)
Base commit: `abe9f58` (same commit as `task/T18` when this work started)
Rebase target after T18 lands: **`task/T18`**
Merge policy: **do not merge, rebase, or push from this worktree.**

## What T21 changes

Domain code moves from role-bucketed `Pages/{Role}` and `Components/{Role}` into
`features/{domain}`; `Pages` keeps one thin entrypoint per Inertia component name.

```text
resources/js/
├── Pages/                         # 18 thin wrappers + untouched Auth/Errors
├── features/
│   ├── cashier/{components,pages}              # 6 components, 8 pages
│   ├── customer/{components,hooks,store,pages} # 2 components, useCart, cartStore, 9 pages
│   └── receipt/pages                           # 1 page
├── Components/{Common,Shared,ui}  # shared kit, unchanged
├── Hooks/useMediaQuery.js         # shared hook, unchanged
├── Layouts/, lib/, helpers.js, theme.js
```

Moved (28 files, all via `git mv`, content unchanged apart from imports):

| From | To | Count |
|---|---|---:|
| `Components/Cashier/*` | `features/cashier/components/*` | 6 |
| `Components/Customer/*` | `features/customer/components/*` | 2 |
| `Hooks/useCart.js` | `features/customer/hooks/useCart.js` | 1 |
| `Store/cartStore.js` | `features/customer/store/cartStore.js` | 1 |
| `Pages/Cashier/**` | `features/cashier/pages/**` | 8 |
| `Pages/Customer/**` | `features/customer/pages/**` | 9 |
| `Pages/Receipt/Show.jsx` | `features/receipt/pages/Show.jsx` | 1 |

Every wrapper is a two-line re-export, e.g.:

```jsx
// Inertia entrypoint. Implementation lives in @/features/cashier/pages/Dashboard.
export { default } from '@/features/cashier/pages/Dashboard';
```

Only import specifiers were edited inside the moved files
(`@/Components/{Cashier,Customer}/…` → `@/features/…`, `@/Hooks/useCart` →
`@/features/customer/hooks/useCart`, `@/Store/cartStore` →
`@/features/customer/store/cartStore`). `Layouts/CustomerLayout.jsx` is the only
file outside the moved set that needed an import update. Business logic, markup,
CSS classes, props, and route names are untouched.

`Auth/Login` and `Errors/Show` stay where they are: they are not part of the
cashier/customer/receipt domains, and the plan says not to mass-migrate screens.

## Assumptions about T18

1. **T18 keeps the design tokens and component APIs.** T21 moved the cashier and
   customer components without renaming props or editing styles, so T18's floral
   palette, `theme.js` exports, and `tokens.css` variables keep working.
2. **T18 does not add or rename domain components.** `features/*/components` owns
   exactly the component files that already existed at the base commit.
3. **T18's only page edit is `Pages/Customer/Menu/Index.jsx`.** Checked against
   the live `task/T18` worktree: it modifies that one page plus
   `resources/css/**`, `theme.js`, `app.blade.php`, `docs/design-system.md`, and
   `public/images/**`.
4. **T18 does not touch Inertia component names.** Routes still render
   `Cashier/…`, `Customer/…`, `Receipt/Show`, which is why the wrappers exist.
5. **No TypeScript migration now**, per the plan. Everything stays `.jsx`/`.js`.

If assumption 1, 2, or 4 is false, rebase against `task/T18` and re-run the
Playwright regression before trusting this branch.

## Likely rebase conflicts

| File | Expected conflict | Resolution |
|---|---|---|
| `resources/js/Pages/Customer/Menu/Index.jsx` | **The only direct overlap.** T18 edits the customer menu page (floral wallpaper, sold-out chip); T21 replaced that path with a wrapper and moved the page to `features/customer/pages/Menu/Index.jsx` | Keep the wrapper at `Pages/Customer/Menu/Index.jsx`; replay T18's page hunks in `features/customer/pages/Menu/Index.jsx` |
| `resources/css/system/{tokens,customer,primitives}.css`, `resources/css/app.css` | No T21 change | Take T18 as-is |
| `resources/js/theme.js`, `resources/views/app.blade.php` | No T21 change | Take T18 as-is |
| `docs/design-system.md` | T18 rewrites the customer section; T21 does not edit docs | Take T18. T21 leaves stale `Components/Customer/**` paths for T26 |
| `public/images/wallpaper-*` | T18 only | Take T18 |

Note on history: the 18 `Pages/**` files are seen by git as **modify + add**, not
as renames, because the old path survives as a wrapper. Only the component, hook,
and store moves are detected as renames. To follow a moved page's history use
`git log --follow` on the `features/...` path, or `--find-copies` from the
wrapper side.

## Deferred / deliberately not done

- **ESLint import boundaries are not added.** The plan makes them optional; the
  repo has no `eslint-plugin-import` (or equivalent) dependency, and adding a
  resolver plus a new dependency is more churn than T21 needs. A later task can
  add `no-restricted-imports` once path resolution is available.
- **Docs path references are not updated.** `docs/design-system.md`,
  `docs/design-system-cashier.md`, `docs/cafe-profile.md`, `docs/receipt.md`, and
  `CLAUDE.md` still name `Pages/**`/`Components/**` paths. `Pages/**` references
  remain valid (wrappers exist); `Components/{Cashier,Customer}` references are
  stale. T26 owns architecture/comment docs and depends on T21, so it is the right
  place to fix them; editing `docs/design-system.md` here would collide with T18.
- **No TypeScript, no new abstractions, no barrel `index.js` files.**
- **No PHP, route, backend, or receipt-template changes.**
- No merge, rebase, or push from this worktree.

## Verification evidence

Environment: WSL, Node 24, built assets served by `php artisan serve` on
`127.0.0.1:8011` against a throwaway SQLite database
(`/tmp/t21-playwright.sqlite`, migrated + seeded) so the shared dev Postgres and
the other worktrees' databases were not touched.

### Static

```bash
npm run build
# ✓ built in 35.52s — all 28 moved modules and 18 wrappers resolve

npm run lint
# ✖ 11 problems (0 errors, 11 warnings) — all pre-existing
#   react-hooks/set-state-in-effect in unchanged logic (CreateOrder, Cart,
#   Menu, Layouts, ui demo files). Baseline unchanged; no new warnings.

npx prettier --check "resources/js/features/**/*.{js,jsx}" ...
# 28 files warn — baseline only: untouched files such as Pages/Errors/Show.jsx
# fail the same check, so formatting is repo-wide debt, not introduced here.
```

Content identity check: `git show HEAD:resources/js/Pages/…` diffed against each
moved file shows only the intended import-line changes.

### Playwright (Chromium)

```bash
PLAYWRIGHT_BASE_URL=http://127.0.0.1:8011 npx playwright test \
  tests/playwright/smoke.spec.ts --project=chromium
# 6 passed — cashier login, 360/768 layout, customer identity, customer menu,
#   admin login

# Targeted T21 regression (temporary spec, not committed):
# 3 passed — every moved screen renders through its Pages wrapper with zero
#   client errors:
#   /kasir/dashboard, /kasir/pesanan-baru, /kasir/pesanan-aktif,
#   /kasir/riwayat-pesanan, /kasir/piutang, /kasir/pesanan/76474,
#   /kasir/profil, /kasir/tentang, /pelanggan/tentang, /pelanggan/keranjang,
#   /struk-pesanan/<receipt-token>
```

The only browser console errors were the pre-existing CSP warnings about
`http://[::1]:*` / `ws://[::1]:*` sources; they come from the security config,
appear on untouched pages too, and are unrelated to T21.

The cashier run also confirms the `areaLayouts` path in `app.jsx` still works:
`page.layout = CashierLayout` is assigned on the re-exported component function,
so the persistent cashier shell renders after the move.

PHPUnit was not run: T21 changes no PHP file. Backend routes and Inertia
component names are unchanged, which the Playwright run exercises end to end.

## Commits

- `refactor(react): move cashier, customer, and receipt code into features`
  (28 moves, 18 wrappers, import updates, `CustomerLayout` import)
- This document, committed separately so the code commit stays reviewable.
