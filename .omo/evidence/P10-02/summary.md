# P10-02 — Republish stale Livewire and Filament assets

- Date: 2026-12-09 (Asia/Jakarta)
- Repo: `C:\dev\apps\Capstone2`
- Branch: `modernization/integration`
- Base commit: `b7bb07b9` (`docs(vercel): record streamed export proof on P6-10`)
- Scope: published front-end assets only. No `composer` command, no dependency change, no `composer.json` / `composer.lock` / `vendor/` edit.

## Symptom (before)

All seven Filament `/admin/login` Playwright Chromium cases failed with the same Alpine runtime error; the page itself rendered and returned HTTP 200.

Reproduction command:

```
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts tests/playwright/qa-evidence.spec.ts --project=chromium --grep "admin-login|admin login"
```

Before result: **7 failed / 0 passed** (the same 7 cases recorded in P10-01).

| Spec | Cases |
|---|---|
| `tests/playwright/visual.spec.ts:431` (`admin-login`) | `@360px`, `@768px`, `@1024px`, `@1440px` |
| `tests/playwright/qa-evidence.spec.ts:161` (`admin login`) | `@360`, `@768`, `@1024` |

Exact error (`before-admin-login.log`):

```
Error: console errors: admin-login @360px

    expect(received).toEqual(expected) // deep equality

    - Array []
    + Array [
    +   "ReferenceError: isLoading is not defined
    +     at [Alpine] isProcessing || isLoading || isDisabled (eval at <anonymous> (http://127.0.0.1:8000/vendor/livewire/livewire.min.js?id=a964a3c8:5:749), <anonymous>:3:48)
    +     at http://127.0.0.1:8000/vendor/livewire/livewire.min.js?id=a964a3c8:5:1165
    ...
    + ]
```

The `qa-evidence` variants failed with `issues.consoleErrors` equal to `["isLoading is not defined"]`.

## Cause

Two published-asset generations were older than the installed packages. The `isLoading` error is caused by the stale **Filament** asset; the stale **Livewire** asset is the one flagged by the earlier Vercel smoke.

1. **Livewire published assets were stale.**
   - Installed: `livewire/livewire v4.4.12`.
   - Published `public/vendor/livewire/manifest.json`: `{"/livewire.js":"a964a3c8"}`.
   - Installed `vendor/livewire/livewire/dist/manifest.json`: `{"/livewire.js":"030a0116"}`.
   - Published `livewire.js` was a previous build (609,665 bytes vs 610,129 bytes in vendor): Alpine core 3.17.5 vs 3.17.6 and older CSP/nonce and navigate handling. The `?id=a964a3c8` in the browser error is exactly this stale manifest hash.

2. **Filament published assets were stale, and this is what references `isLoading`.**
   - Installed: `filament/filament v5.12.5`, `filament/support v5.12.5`.
   - Installed `vendor/filament/support/resources/views/components/button/index.blade.php:143` renders
     `x-bind:aria-disabled="isProcessing || isLoading || isDisabled"` for buttons with a form-processing indicator.
   - Installed `vendor/filament/support/resources/js/components/form-button.js` defines the matching Alpine state:
     `isLoading: false`, initialised from the `fi-disabled` class and updated by a `MutationObserver`.
   - Published `public/js/filament/support/support.js` contained **0** occurrences of `isLoading`; its `filamentFormButton` component only had the older state. Alpine therefore evaluated the new Blade expression against a scope without `isLoading` and threw `ReferenceError: isLoading is not defined`.
   - The published `public/css/filament/filament/app.css` was also from an older Tailwind build (banner `tailwindcss v4.3.0` vs `v4.3.5` in the installed Filament asset).

## Fix

Commands used (framework-supported publish commands; Livewire 4.4.12 provides `livewire:publish --assets`, which delegates to `vendor:publish --tag=livewire:assets --force`):

```
php artisan livewire:publish --assets
php artisan filament:assets
```

`filament:assets` also rewrote `public/fonts/filament/filament/inter/index.css`, which is outside this task's allowed file list. That file was reverted with `git checkout -- public/fonts/filament/filament/inter/index.css` and is not part of the commit. The seven untracked `inter-*.woff2` files under `public/fonts/filament/filament/inter/` already existed before this task started (present in the initial `git status`) and were left untouched.

### Asset versions after republish

| Asset | Before | After |
|---|---|---|
| `public/vendor/livewire/manifest.json` | `/livewire.js` → `a964a3c8` | `/livewire.js` → `030a0116` (matches vendor dist manifest) |
| `public/vendor/livewire/livewire.js` | 609,665 B, Alpine 3.17.5 | 610,129 B, Alpine 3.17.6; byte-identical to `vendor/livewire/livewire/dist/livewire.js` |
| All `public/vendor/livewire/*` dist files | older build | byte-identical to `vendor/livewire/livewire/dist/*` (verified with `cmp` for all 10 JS/map files) |
| `public/js/filament/support/support.js` | 196,304 B, 0 × `isLoading` | 201,327 B, 7 × `isLoading`; byte-identical to `vendor/filament/support/dist/index.js` |
| `public/css/filament/filament/app.css` | 692,410 B, Tailwind 4.3.0 | 706,154 B, Tailwind 4.3.5 |

Installed package versions read from `vendor/composer/installed.json`: `livewire/livewire v4.4.12`, `filament/filament v5.12.5`, `filament/forms v5.12.5`, `filament/notifications v5.12.5`, `filament/support v5.12.5`, `filament/tables v5.12.5`.

## Verification (after)

1. Failing cases only:

```
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/visual.spec.ts tests/playwright/qa-evidence.spec.ts --project=chromium --grep "admin-login|admin login"
```

**7 passed / 0 failed** — all four `visual.spec.ts` admin-login widths and all three `qa-evidence.spec.ts` admin-login widths, with no console errors.

2. Whole Chromium project:

```
PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium
```

**97 passed / 0 failed / 0 skipped** — full suite green; `admin-login` passes at 360/768/1024/1440 and the other 90 tests remain green.

## Diff scope

`git diff --name-only` outside the allowed asset paths contains only the pre-existing unrelated `.dockerignore` modification (not touched, not committed). No application code, test, `composer.json`, `composer.lock`, or `vendor/` file changed.

Changed published assets: **37 files**, 12,344,526 B → 12,447,682 B (+103,156 B):

| Group | Files | Before | After | Delta |
|---|---|---|---|---|
| `public/vendor/livewire/**` | 11 (10 dist files + manifest) | 8,093,055 B | 8,103,683 B | +10,628 B |
| `public/js/filament/**` | 25 | 3,559,061 B | 3,637,845 B | +78,784 B |
| `public/css/filament/**` | 1 | 692,410 B | 706,154 B | +13,744 B |

`public/vendor/livewire/livewire.js` etc. remain the same four large source bundles; `wc -l` after republish: `livewire.js` 17,558, `livewire.esm.js` 17,945, `livewire.csp.js` 19,766, `livewire.csp.esm.js` 18,792 (74,061 lines total).

## Evidence files

- `before-admin-login.log` — 7 failed, exact `isLoading` stack.
- `republish-livewire.log`, `republish-filament.log` — publish command output.
- `after-admin-login.log` — targeted 7/7 passed.
- `after-playwright-chromium-final.log` — full Chromium 97/97 passed.
- `after-visual-admin-login.log`, `after-qa-evidence-admin-login.log` — first targeted reruns.
- `changed-assets.txt`, `after-asset-sha256.txt` — changed asset list and post-republish hashes.
