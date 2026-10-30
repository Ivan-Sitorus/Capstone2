# T14 Speculation — Receipt Preview + Datamining Narrative

Speculative branch: `spec/T14-from-T13` (based on `49222fa`, same as `task/T13`).
Do not merge until T13 lands; rebase target is `task/T13`.

## Assumptions about T13 (ExportReports Schema/live DatePicker)

1. T13 converts `app/Filament/Pages/ExportReports.php` to Filament 5
   `Page::content(Schema)` and removes `resources/views/filament/pages/export-reports.blade.php`.
2. T13 uses `EmbeddedSchema::make('form')` (or an equivalent embedded form schema)
   inside `content()` rather than overriding `getView()`. T14 mirrors that pattern
   on `ReceiptSettingsPage`.
3. T13's DatePicker work stays inside `ExportReports.php` (or its own schema/action
   classes) and does not introduce a shared base page, trait, or partial directory
   that T14 must reuse.
4. The page Blade rule is: zero custom **page** Blade. Partials are still allowed,
   with T14 consuming the two permitted partials.
5. Filament 5 remains the schema API in use (`Filament\Schemas\Schema`,
   `Filament\Schemas\Components\*`, `Filament\Infolists\Components\ViewEntry`).

If assumption 2 changes (T13 keeps a custom page view), T14 does not break:
`ReceiptSettingsPage` now relies on Filament's default
`filament-panels::pages.page` view, so it is independent of T13's page shell.

## Files changed by T14 (conflict surface)

- `app/Filament/Pages/ReceiptSettingsPage.php`
- `app/Filament/Widgets/DataminingBusinessNarrativeWidget.php`
- `resources/views/filament/partials/receipt-print.blade.php` (renamed from the old page partial)
- `resources/views/filament/partials/whatsapp-bubble.blade.php` (new)
- deleted `resources/views/filament/pages/receipt-settings.blade.php`
- deleted `resources/views/filament/widgets/datamining-business-narrative.blade.php`
- `tests/Feature/Admin/ReceiptSettingsPageTest.php` (new)
- `tests/Feature/DataminingBusinessSummaryWidgetTest.php`

T14 deliberately does **not** touch T13's files:
`app/Filament/Pages/ExportReports.php`,
`resources/views/filament/pages/export-reports.blade.php`,
`tests/Feature/Admin/ExportReportsTest.php`.

## Likely conflict risks

| Risk | Likelihood | Handling |
|---|---|---|
| T13 also edits `resources/views/filament/pages/` | Low | Different file; Git only conflicts if T13 touches the directory manifest. Rebase and keep both deletions. |
| T13 creates its own `resources/views/filament/partials/` files | Low | T14 adds `receipt-print` and `whatsapp-bubble`; no shared filenames. |
| T13 introduces a shared page base/trait under `app/Filament/Pages/` | Low | T14's page is standalone; adopt the shared base only if T13 requires it. |
| Both branches modify `tests/Feature/Admin/` | Low | T14's new test file is unique; ExportReports tests remain T13-owned. |
| T13 fails to remove ExportReports page Blade | Medium | T14 is still valid; T23 owns the final zero-custom-page-Blade sweep. |
| T13 changes Filament schema helper names (`content`, `EmbeddedSchema`, `ViewEntry`) | Very low | Filament 5 API is already pinned in `composer.lock`; T14 follows vendor classes. |

## Rebase plan

1. Wait for T13 to finish on `task/T13`.
2. `git rebase task/T13` while on `spec/T14-from-T13`.
3. Resolve only the files listed above; never overwrite T13's `ExportReports` work.
4. Re-run the focused SQLite tests and the Filament smoke tests.
5. Do not merge or push from this spec worktree.

## Local verification note (worktree vendor symlink)

Worktrees share `vendor -> /home/nioha/projects/Capstone2/vendor`, so Composer's
autoloader and `Application::inferBasePath()` point at the main checkout. To test
T14 code in this worktree, run PHPUnit with a worktree overlay bootstrap and
`APP_BASE_PATH` set to the worktree (see the T14 report). This is an environment
quirk, not a T14 code change.
