# Release Acceptance Record — MinePOS SQLite Modernization

> **Status: ACCEPTANCE RECORD ONLY — NOT A RELEASE APPROVAL.** This document
> records the measured evidence, explicit waivers, and open risks for the
> `vps`, `vercel`, and `android` profiles. It was rewritten after review finding
> M14 so that no claim relies on a file that is absent from the repository. The
> owner signature block in §9 is intentionally blank. No name, date, or decision
> is pre-filled, and no release is claimed until the owner signs.

| Item | Value |
|---|---|
| Record date | 2026-12-10 (hardening note and final local verification 2026-12-17; latest local PHPUnit measurement 2026-12-31 at `4c2486fd`) |
| Branch | `modernization/integration` |
| Plan | [`docs/plan/minepos-sqlite-modernization.md`](plan/minepos-sqlite-modernization.md) — 121 tasks |
| Profiles in scope | Three: `vps`, `vercel`, `android` |
| Overall verdict | **NOT RELEASED — owner decision pending** |
| Gates PASS | **G0, G1, G2, G3, G4, G9** |
| Gates WAIVED | **G5, G6, G7, G8** (§6) |
| Gates with FAIL | **0** |
| Explicit waivers | **6** (§6) |
| Review findings | **23** — 19 round-1 findings + 4 round-2 follow-ups (§5) |
| Open risks | **12** (§7) |
| Last code commit in acceptance scope | `a19552f0` (`test(e2e): stabilise post-seed receipt baseline and isolate critical flows`); post-acceptance hardening sampai `4c2486fd` tercatat di §12 (termasuk review-fix round: 1 Medium QRIS kill-switch + 9 Low, seeder password konstan, hardening env isolation/fallback seeder, QRIS deferred submit, bottom-only receipt navigation, label **Kembali ke Riwayat**, QRIS deferred-flow review fixes, canonical customer session identity, dan customer session low fixes: validasi phone kanonik, table mismatch guard, invalid cache/checkout validation, trim sync, exact discount fallback) |
| Last full-suite measurement (final local) | `4c2486fd` — 1728 tests / 21345 assertions / 0 failures / 0 errors / 6 skipped (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`): memory at `4c2486fd` 06:27.829, final file-DB clean rerun alone at `4c2486fd` 05:17.365 (run paralel sempat transient `AndroidBootstrapTest` 500 yang tidak terulang di isolasi/clean rerun), memory 232.50 MB, PHP 8.4.27 on Debian; targeted customer suite 69 tests / 741 assertions, 13 new phone/invalid-session tests. Evidence `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md` and `.omo/evidence/final-suite-customer-session-lows-rerun/` (gitignored); local evidence only, not a release approval |
| Historical full-suite measurements | `490eea64` — 1715 tests / 21207 assertions / 0 failures / 0 errors / 6 skipped, memory 06:15.446, final file-DB 06:19.664 (ran while Playwright spec edits uncommitted; backend unchanged), memory 230.50 MB, PHP 8.4.27 on Debian (historical; targeted identity 48/404, customer/order/payment/receipt 263/2815); `af876b6e` — 1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped, memory 04:29.898, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `4d566515`/`70b0f382` — 1697 tests / 20989 assertions / 0 failures / 0 errors / 6 skipped, memory 05:21.203 at `4d566515`, file-DB 12:02.052 at `70b0f382`, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `3dad9df7` — 1690 tests / 20832 assertions / 0 failures / 0 errors / 6 skipped, memory 04:44.708, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `54499965` — 1688 tests / 20784 assertions / 0 failures / 0 errors / 6 skipped, memory 04:20.540, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `c92ff373` — 1686 tests / 20724 assertions / 0 failures / 0 errors / 6 skipped, memory 05:47.382, file-DB 07:28.716 (diukur saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`), memory 228.50 MB, PHP 8.4.27 on Debian (historical); `757de2e4` / `4f782c77` — 1684 tests / 20642 assertions / 0 failures / 0 errors / 6 skipped, file-DB 05:35.029, memory 230.50 MB, full memory suite ±5m03s, PHP 8.4.27 on Debian (historical); `0afef8de` — 1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped, 06:16.911, memory 228.50 MB, PHP 8.4.27 on Debian (historical); `6819403b` — 1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped, 10:08.255, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `1af814f9` — 1667 tests / 20069 assertions / 0 failures / 0 errors / 6 skipped, 04:21.285, memory 230.50 MB, PHP 8.4.27 on Debian (historical); `47cc7266` — 1663 tests / 20025 assertions / 0 failures / 0 errors / 6 skipped, 06:26.618, memory 228.50 MB, PHP 8.4.27 on Debian (historical); `a19552f0` — 1614 tests / 18999 assertions / 0 failures / 0 errors / 19 skipped, 12:44.708 (PHP 8.5, historical) |
| Post-acceptance hardening | 59 recorded commits `b4100f3c`..`4c2486fd` (§12); no gate verdict changed |

Post-acceptance hardening changes after `7467de67` are recorded in §12; they do
not change any gate verdict or waive any criterion.

## 0. How to read the verdicts

- **PASS** — the criterion is met, the cited measurement was reproduced from
  committed code at the cited commit, and ordinary failure paths are covered by
  a test or a recorded manual check. A PASS is not valid if its evidence path is
  the only proof and that path is absent from a clean checkout.
- **WAIVED** — the criterion is not met or not executed, and is explicitly
  accepted with a reason and a closure condition. A waiver does not convert a
  failed criterion into a PASS.
- **FAIL** — the criterion is not met and no waiver exists; this blocks release.
- The numbers in this record are measured values from the cited evidence. They
  are not rounded up, and unmeasured scenarios are marked as such.
- **Evidence is not in this repository.** Every `.omo/evidence/**` path is on
  the operator's machine and is gitignored; see §3 before relying on any number.

## 1. Gate table

| Gate | Criterion | Evidence | Verdict |
|---|---|---|---|
| G0 Baseline & contracts | Branch, profile/DB contracts, lock map, and the 121-task plan are frozen | P0-01..P0-08; plan §15 | **PASS** |
| G1 DB & driver | SQLite/libSQL driver; transaction state recovery now ends a stale server transaction before retrying `BEGIN IMMEDIATE`; failed `COMMIT`/`ROLLBACK` clear local state; 2-worker gate 3/3; fault injection 3/3; no client request timeout, mitigated by process supervision | P1-10; P6-02b..P6-02e; P6-06b; review fix `b6816ae4` (`tests/Unit/Database/LibsqlTransactionStateTest.php`) | **PASS** (residual risk RK-01) |
| G2 Schema & migrations | 29 migrations applied = 23 create-only + 6 additive; 0 data-writing migrations; `check-migrations` exit 0 | P2-09; P10-01 | **PASS** |
| G3 Profiles & capability | Three profiles and 13 capability keys; Android cuts return 404; vps snapshot page returns 404; route gates tested | P3-01..P3-12; P10-02b | **PASS** |
| G4 Storage & mining | Payload v2 data-only contract; 22 mining widgets render; synchronous mining; streamed exports; no chart files. Failure paths now covered: QRIS proof validates `signed:relative` and streams from the profile disk; mid-stream export failure marks the audit row failed; the raised PHP execution limit is restored on every path; feature flag, `LimitGuard`, and completed-row overwrite are guarded; mining enforces a 20 MiB body cap, 411 without a declared length, 10 requests/60 s per instance, and reaps orphaned `running` rows | P4-01..P4-13; P6-10; P6-12; P6-15; review fixes `b134a717`, `4bd3533c`, `3312b802`, `805a5e06`, `b6816ae4` | **PASS** (P6-04 live object storage waived, §6 waiver 1; residual risks RK-06, RK-08) |
| G5 VPS | Compose app + worker + scheduler healthy; TLS; backup/restore drill with row counts + integrity checks; rollback image | P5-01..P5-09; [`docs/deployment/vps.md`](deployment/vps.md) | **WAIVED** — no server provisioned; live TLS/deploy/restore never executed (`UNVERIFIED LIVE`); see RK-09 |
| G6 Vercel | Pro daemons, object storage, PITR/branch restore, rollback; Hobby smoke has Turso persistence, exports, synchronous mining, 200 login/admin | P6-07; P6-08; P6-10; P6-12; P6-15 | **WAIVED** — Hobby smoke PASS only; production use not approved (Hobby non-commercial, no paid Pro, storage needs S3/R2 credentials, scheduler jobs do not run, single Turso region, no failover/PITR drill); see RK-07, RK-08 |
| G7 Android | Signed release APK, PHP 8.4.28 artifact, 16 KB alignment verified on the installed artifact, performance gate, cut list 404, no-login risk sign-off | P7-05; P7-08; P7-09b | **WAIVED** — measured release PASS; kiosk/DPC, production keystore, and tested lost-device procedure missing; several scale scenarios not measured; testing only; see RK-10 |
| G8 Final acceptance | Owner name, date, and go/no-go decision | This record, §9 | **WAIVED** — signature block blank; owner signs |
| G9 Quality audit | P11-01..P11-07 complete; architecture tests; full suite; coverage gate; docs guard; final ADR/docs | A1; A2b..A2e; A3; A4; A5a; A5b; A6; A6b; A7; P10-01; P10-02; P10-02b; P6-14; `review-fixes-h` | **PASS** |

G1 and G4 were marked PASS in the previous record while their failure paths were
still unproven. They remain PASS after the review-fix round only because the
failure paths are now covered by the tests and commits cited above; if those
tests are removed or fail, the gates return to unproven. G5–G8 are not PASS.

## 2. Release profile readiness

| Profile | Verdict | Basis |
|---|---|---|
| `vps` | **WAIVED — `UNVERIFIED LIVE`** | Runbooks and scripts exist, but no host was provisioned; deploy, TLS, backup/restore, rollback, and the real scheduler have never been executed live. |
| `vercel` | **WAIVED — Hobby smoke only** | Live smoke proves Turso persistence, streamed exports, synchronous mining, and 200 login/admin. Production criteria (Pro plan, S3/R2 credentials, failover, PITR drill, scheduler jobs, global rate limits) are not met. |
| `android` | **WAIVED — testing only** | Signed release APK and device gate measured. Kiosk/DPC, production keystore, and a tested lost-device procedure are not in place. |

## 3. Where the evidence lives

Every `.omo/evidence/**` path in this record is **gitignored** (`.gitignore`
lines 36–37) and is **absent from a clean checkout**. A fresh clone cannot
verify any measured number, deployment log, APK measurement, or review summary
from the files committed to this repository. The evidence exists only on the
operator's machine at `C:\dev\apps\Capstone2\.omo\evidence\**`.

To audit a number, use the operator's copy or re-run the command below against a
checkout of the cited commit. A clean clone can reproduce local numbers, but it
cannot inspect the original raw logs.

### 3.1 Local numbers

| Claim | Evidence path (operator machine only) | How to reproduce |
|---|---|---|
| PHP 1728 tests / 21345 assertions / 0 failures / 0 errors / 6 skipped, memory 06:27.829, final file-DB clean rerun 05:17.365, memory 232.50 MB, PHP 8.4.27 on Debian (`4c2486fd` latest local; run paralel sempat transient `AndroidBootstrapTest` 500 yang tidak terulang; targeted customer 69/741, 13 test phone/invalid-session baru) | `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/summary.txt`, `junit.xml` | `php vendor/bin/phpunit -c phpunit.memory.xml`; fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml` |
| PHP 1715 tests / 21207 assertions / 0 failures / 0 errors / 6 skipped, memory 06:15.446, final file-DB 06:19.664, memory 230.50 MB, PHP 8.4.27 on Debian (`490eea64` previous local, historical; file-DB berjalan saat spec Playwright uncommitted, backend unchanged; targeted identity 48/404, customer/order/payment/receipt 263/2815) | `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`, `.omo/evidence/final-suite-customer-session/summary.md`, `junit.xml` | `php vendor/bin/phpunit -c phpunit.memory.xml`; fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml` |
| PHP 1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped, memory 04:29.898, memory 230.50 MB, PHP 8.4.27 on Debian (`af876b6e` previous local final, historical; file-DB last at `70b0f382` 12:02.052 1697/20989 historical; targeted `QrisProofUploadTest` 11/78) | `.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `summary.md` | `php vendor/bin/phpunit -c phpunit.memory.xml` on Debian; file-DB last at `70b0f382` (`php vendor/bin/phpunit -c phpunit.xml`) |
| PHP 1697 tests / 20989 assertions / 0 failures / 0 errors / 6 skipped, memory 05:21.203, final file-DB 12:02.052, memory 230.50 MB, PHP 8.4.27 on Debian (`4d566515` memory / `70b0f382` file-DB previous local final, historical; file-DB paralel dengan Playwright) | `.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`, `.omo/evidence/final-suite-qris-defer/phpunit.out`, `junit.xml` | `php vendor/bin/phpunit -c phpunit.memory.xml` on Debian; fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml` for file-DB |
| PHP 1690 tests / 20832 assertions / 0 failures / 0 errors / 6 skipped, memory 04:44.708, memory 230.50 MB, PHP 8.4.27 on Debian (`3dad9df7` previous local final, historical; file-DB not re-run after `3dad9df7`) | `.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log` | `php vendor/bin/phpunit -c phpunit.memory.xml` on Debian (file-DB rerun pending; last file-DB `c92ff373` historical) |
| PHP 1688 tests / 20784 assertions / 0 failures / 0 errors / 6 skipped, memory 04:20.540, memory 230.50 MB, PHP 8.4.27 on Debian (`54499965` previous local final, historical; file-DB not re-run after `54499965`) | `.omo/evidence/ux/demo-password-constant/phpunit-memory.log` | `php vendor/bin/phpunit -c phpunit.memory.xml` on Debian (file-DB rerun pending; last file-DB `c92ff373` historical) |
| PHP 1686 tests / 20724 assertions / 0 failures / 0 errors / 6 skipped, memory 05:47.382, file-DB 07:28.716, memory 228.50 MB, PHP 8.4.27 on Debian (`c92ff373` previous local final, historical; file-DB diukur saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`) | `.omo/evidence/final-suite-uuid-fixes/junit.xml`, `phpunit.log`; `.omo/evidence/ux/review-fix-backend/summary.md` (memory) | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-uuid-fixes/junit.xml` on Debian (memory: `php vendor/bin/phpunit -c phpunit.memory.xml`) |
| PHP 1684 tests / 20642 assertions / 0 failures / 0 errors / 6 skipped, file-DB 05:35.029, memory 230.50 MB, PHP 8.4.27 on Debian (`757de2e4`/`4f782c77`, historical; full memory suite at `4f782c77` ±5m03s with same counts) | `.omo/evidence/final-suite-uuid/junit.xml`, `phpunit.log`, `phpunit.exit`; `.omo/evidence/ux/uuid-unify-backend/summary.md` (memory) | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-uuid/junit.xml` on Debian (memory: `php vendor/bin/phpunit -c phpunit.memory.xml`) |
| PHP 1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped, 06:16.911, memory 228.50 MB, PHP 8.4.27 on Debian (`0afef8de`, previous local final, historical) | `.omo/evidence/final-suite-batch2-low/junit.xml` and `phpunit.log` | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-batch2-low/junit.xml` on Debian |
| PHP 1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped, 10:08.255, memory 230.50 MB, PHP 8.4.27 on Debian (`6819403b`, previous local final, historical) | `.omo/evidence/final-suite-batch2/junit.xml` and `phpunit.log` | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-batch2/junit.xml` on Debian |
| PHP 1667 tests / 20069 assertions / 0 failures / 0 errors / 6 skipped, 04:21.285, memory 230.50 MB, PHP 8.4.27 on Debian (`1af814f9`, previous local, historical) | `.omo/evidence/final-suite-debian-4/junit.xml` and `phpunit.log` | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-debian-4/junit.xml` on Debian |
| PHP 1663 tests / 20025 assertions / 0 failures / 0 errors / 6 skipped, 06:26.618, memory 228.50 MB, PHP 8.4.27 on Debian (`47cc7266`, previous local, historical) | `.omo/evidence/final-suite-debian-2/junit.xml` and `phpunit.log` | fresh `database/testing.sqlite`, then `php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-debian-2/junit.xml` on Debian |
| PHP 1614 tests / 18999 assertions / 0 failures / 0 errors / 19 skipped, 12:44.708 (`a19552f0`, historical) | `.omo/evidence/final-suite/junit.xml` and `phpunit.log` | `touch database/testing.sqlite` then `php vendor/bin/phpunit -c phpunit.xml` (the measured run added `--log-junit .omo/evidence/final-suite/junit.xml`) |
| PHP 8.4.28 pre-review matrix: 1495 / 17970 / 0 failures / 6 skipped | `.omo/evidence/P10-01/junit-84.xml` and `summary.md` | `php vendor/bin/phpunit -c phpunit.memory.xml` with the 8.4.28 toolchain; not re-run after the review fixes or hardening |
| Vitest 390 tests in 34 files pass (latest at `4c2486fd`, 58.87s; parallel final run 81.08s historical; typecheck pass; includes identity server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard, invalid/corrupt/empty-phone cache rejection, checkout name+phone validation, trim helpers, hydration/sync Identity/Menu/Cart/History/Layout, `customerSession`, QRIS defer/upload/back/skip, bottom-only receipt navigation, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, `Receipt/Show` public/owner with flags, server history filters, `Pagination` DS, and loading guards; eslint/stylelint/prettier pass per lane (pre-existing ignored-file warnings only); React `preserveScroll` stderr warning pre-existing/non-failing); coverage 79.83% lines last measured at `b7bb07b9`; previous 367 tests / 34 files at `490eea64` 50.42s historical (frontend lane prior run 58.39s historical/parallel), 333 tests / 32 files at `af876b6e` 67.66s historical, 74.24s at `1a26a4af`; full at `70b0f382` parallel lane 88.74s historical/parallel; previous 328 tests / 32 files at `452ba01e` (historical), 323 / 32 at `757de2e4` (historical), 317 / 33 at `0afef8de` (historical), 313 / 33 at `6819403b` (historical), 299 / 32 at 2026-12-15 (historical) | `.omo/evidence/ux/customer-session-lowfix/vitest.log`, `summary.md`, `typecheck.log`; previous `.omo/evidence/final-suite-customer-session/vitest.log`, `summary.md`, `.omo/evidence/ux/customer-session-frontend/summary.md`; previous `.omo/evidence/ux/qris-defer-lowfix/vitest.log`, `summary.md`, `.omo/evidence/ux/qris-defer-submit-frontend/summary.md`, `.omo/evidence/ux/receipt-bottom-back/summary.md`, `.omo/evidence/final-suite-qris-defer/vitest.log`, `typecheck.log`; historical `.omo/evidence/final-suite-uuid-fixes/vitest.log`, `.omo/evidence/ux/review-fix-frontend/summary.md`, `.omo/evidence/ux/uuid-unify-frontend/summary.md`, `.omo/evidence/final-suite-batch2-low/vitest.log`; `.omo/evidence/P10-01/vitest.log` (coverage, historical) | `npx vitest run` and `npm run typecheck` (coverage with `npx vitest run --coverage`) |
| Playwright Chromium 116/116 at `4c2486fd` (latest local; 0 failed / 0 skipped, 8.3m final rerun clean; run paralel pertama 115/116 timeout screenshot visual 5000ms baseline byte-identical; targeted subset 9 passed; no spec/baseline changes); termasuk 2 regresi identity server-canonical (returning customer via Identity; cache-only sync di Riwayat; order lama muncul tanpa POST order baru) + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; axe 0 critical / 0 serious across 32 visual scenarios (29 moderate); console errors empty; CSS budget 20,540 B gzip (20.06 KB / 120 KB total, 20.06 KB / 60 KB per route); Filament theme excluded 71,340 B gzip (69.67 KB); build succeeded; previous local 116/116 at `4391f76e` (5.7m; 2 regresi identity server-canonical, 7 spec berubah, CSS 20,540 B gzip, no baseline changed, historical); previous local 114/114 at `67f3921a` (7.7m; QRIS defer/upload + bottom-only nav, CSS 20,540 B gzip, historical); previous local 114/114 at `987b0b7b` (366.19 s / 6.1m; 1 baseline changed `customer-cart-360.png`; CSS 20,602 B gzip, historical); previous local 114/114 at `757de2e4` (340 s / 5.6m; 8 baselines refreshed; CSS budget 20,601 B gzip, historical); previous local 114/114 at `0afef8de` (415 s / 6.9m; no spec/baseline changes; CSS budget 20,544 B gzip, historical); previous local 114/114 at `6819403b` (~490 s / 8.1m; 8 baselines refreshed; CSS budget 20,573 B gzip, historical); historical 107/107 at `d09e9103` and `201e01ed`, 105/105 at `a19552f0` | `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` (final); previous `.omo/evidence/ux/playwright-customer-session/summary.md` and `full-chromium.log` (historical); `.omo/evidence/ux/playwright-qris-defer/summary.md` and `full-chromium-final.log` (previous historical); `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-batch2-final/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-batch2/summary.md` and `full-chromium.log` (historical `6819403b`); `.omo/evidence/ux/playwright-final/summary.md` and `full-chromium-run4.log` (historical `d09e9103`); `.omo/evidence/ux/playwright-post-seed/full-chromium.log` and `full-chromium-junit.xml` (historical `a19552f0`) | `PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium` |
| E2E critical flows in full Chromium run at `4c2486fd` (latest local; no spec changes; targeted subset 9 passed): 2 regresi identity server-canonical — (a) returning customer membuat order tunai lama via kasir dengan phone unik, fresh context membuka `/pelanggan?meja=...`, mengisi Identity dengan phone sama → menu → Riwayat menampilkan order lama (1 kartu, nol POST `/api/pesanan*`, DB count tetap); (b) cache-only identity di `sessionStorage` tanpa cookie membuka `/pelanggan/riwayat` → JSON POST `/pelanggan/identitas` + Inertia reload → order lama muncul (nol POST order, DB tetap) — plus regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, primary awaiting **Kembali ke Riwayat** → `/pelanggan/riwayat`, dan riwayat filter server; historical `67f3921a` run: regresi QRIS deferred submit (draft-before-upload/back ke Choose) + bottom-only receipt nav + Kembali ke Riwayat; historical `987b0b7b` run: QRIS-first upload page → upload success → owner unified `/pesanan/{uuid}` (Kembali, waiting banner, proof-submitted note, 15s polling hint, no "Bukti Dikirim!", no optional upload button) → riwayat filter server; previous final run at `0afef8de` includes unified QRIS/payment flow (choose → status → optional proof upload → status → Kembali ke Riwayat → history → Detail receipt, including disabled-during-navigation guard); historical `6819403b` includes 8/8 adapted to unified QRIS status flow and History receipt link; historical isolated 8/8 at `a19552f0`; `d09e9103` run also 8/8 | `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` (final); previous `.omo/evidence/ux/playwright-customer-session/summary.md` and `full-chromium.log` (historical); `.omo/evidence/ux/playwright-qris-defer/summary.md` and `full-chromium-final.log` (previous historical); `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-batch2-final/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-batch2/summary.md` and `full-chromium.log` (historical `6819403b`); `.omo/evidence/ux/playwright-post-seed/e2e-critical-isolated.log`; `.omo/evidence/ux/playwright-final/summary.md` (historical) | `PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium` (harness boots port 8010 with `database/playwright-critical.sqlite`) |
| Guards exit 0: `check-tests`, `check-docs` (60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked), `check-migrations` (29 migrations = 23 baseline + 6 additive, 0 data-writing, 0 legacy names), `turso/check-install` (exit 0) | at `4c2486fd`: `check-tests` OK, `check-migrations` OK, `check-docs` pre-docs-sync 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; `turso/check-install` exit 0; docs sync 2026-12-31 di `4c2486fd`: 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; previous at `490eea64`: `check-tests`/`check-migrations` OK, `check-docs` 455 inline paths pre-docs-sync, `turso/check-install` exit 0; previous docs sync 2026-12-31 at `4391f76e`: 453 inline paths; previous docs sync 2026-12-31 at `af876b6e`: 60 active docs, 374 links, 0 broken, 455 inline paths; previous docs sync 2026-12-31 at `67f3921a`: `.omo/evidence/ux/docs-qris-defer/summary.md`; pre-docs-sync at `70b0f382`: `.omo/evidence/final-suite-qris-defer/guard-*.log` (454 inline paths); previous docs sync 2026-12-31 at `3dad9df7` 454 inline paths and `54499965` 452 inline paths; previous 2026-12-17 at `987b0b7b` pre-docs-sync 439 inline paths; previous `.omo/evidence/final-suite-uuid-fixes/guard-*.log`; docs sync re-run `.omo/evidence/ux/docs-review-fixes/summary.md`; previous `.omo/evidence/ux/docs-final/summary.md` (historical); `.omo/evidence/final-suite-batch2-low/check-*.log` (historical); historical `.omo/evidence/final-suite-batch2/guards.log`, `.omo/evidence/final-suite-debian-4/tools_check-*.log`, `.omo/evidence/final-suite-debian-2/tools_check-*.log` and `.omo/evidence/final-suite/check-*.log`; evidence `4c2486fd` `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/` | `bash tools/check-tests.sh`, `bash tools/check-docs.sh`, `bash tools/check-migrations.sh`, `bash tools/turso/check-install.sh` |
| 29 migrations = 23 create-only + 6 additive, 0 data-writing, 0 legacy names; `create_orders_table` tanpa `receipt_token`; `public_id` UUID v4 `string(36)`; database existing wajib `migrate:fresh --seed` tanpa data migration/legacy | `.omo/evidence/final-suite-uuid-fixes/guard-check-migrations.log` (measured 2026-12-17 at `987b0b7b`); `.omo/evidence/ux/docs-final/summary.md` (historical); `tools/check-migrations.sh` output | `bash tools/check-migrations.sh` |
| Review round 1: 2 blockers, 6 high, 6 medium, 5 low | `.omo/evidence/review-fixes-a` … `review-fixes-h`, one `summary.md` per lane | Re-run the targeted PHPUnit/Pytest command recorded in each summary |
| Review round 2: 4 follow-ups (H3/H6 residual, customer fallback, silent mail, business time) | `.omo/evidence/review-fixes-j`, `review-fixes-k`, `review-fixes-l` | Re-run the targeted commands in those summaries; final full suite is recorded in §4.1 |

### 3.2 Environment-specific numbers

These numbers cannot be reproduced from a clean clone without the deployment
account, credentials, or physical device. The reproduction steps are in the
cited operator-side summaries.

| Claim | Evidence path (operator machine only) | Prerequisite |
|---|---|---|
| Vercel Hobby smoke: cold start, exports, mining, HTTP 200 | `.omo/evidence/P6-07`, `P6-08`, `P6-10`, `P6-12`, `P6-15` | Vercel project + Turso credentials; deployment procedure in [`docs/deployment/vercel.md`](deployment/vercel.md) |
| k6 read load and local order burst | `.omo/evidence/P10-03/summary.md`, `scenario-a-raw.json`, `scenario-b-raw.json` | `k6/read-load.js` against the deployment; `k6/order-burst.js` against a seeded local server |
| Android SM-T225 performance, install, 16 KB, cut list | `.omo/evidence/P7-05`, `P7-08`, `P7-09b` | The physical device and the signed APK; procedure in [`docs/deployment/android.md`](deployment/android.md) |
| VPS live | none — never executed | A provisioned host; procedure in [`docs/deployment/vps.md`](deployment/vps.md) |

### 3.3 How to reproduce from a clean clone

Run from the repository root. The first command creates the SQLite file the
PHPUnit configuration expects; the optional JUnit path is gitignored like the
rest of `.omo/evidence/`.

```bash
# Full PHP suite (latest local memory 1728/21345 at 4c2486fd / final file-DB clean rerun 1728/21345 05:17.365 on Debian PHP 8.4.27; previous local 1715/21207 at 490eea64 (memory 06:15.446 / final file-DB 06:19.664) historical; previous local final 1697/20990 at af876b6e, 1697/20989 at 4d566515/70b0f382, 1690/20832 at 3dad9df7, 1688/20784 at 54499965, 1686/20724 at c92ff373, 1684/20642 at 757de2e4 / 4f782c77, 1674/20148 at 0afef8de, 1674/20148 at 6819403b, 1667/20069 at 1af814f9, 1663/20025 at 47cc7266 and 1614/18999 at a19552f0 historical)
# Existing DB from before the UUID batch must be reset with `php artisan migrate:fresh --seed` (no data migration/legacy).
touch database/testing.sqlite
php vendor/bin/phpunit -c phpunit.xml
# optional raw JUnit:
# php vendor/bin/phpunit -c phpunit.xml --log-junit .omo/evidence/final-suite-uuid-fixes/junit.xml

# PHP 8.4.28 cross-version matrix (needs an 8.4.28 CLI)
php vendor/bin/phpunit -c phpunit.memory.xml

# Vitest + coverage
npx vitest run --coverage

# Playwright Chromium (boots the app via PLAYWRIGHT_WEB_SERVER)
PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium

# Critical E2E (isolated server on port 8010 + own database via PLAYWRIGHT_WEB_SERVER)
PLAYWRIGHT_WEB_SERVER=1 npx playwright test tests/playwright/e2e-critical.spec.ts --project=chromium

# Guards (all must exit 0)
bash tools/check-tests.sh
bash tools/check-docs.sh
bash tools/check-migrations.sh
bash tools/turso/check-install.sh
```

Deploy verification (requires Vercel credentials and a Turso database; this is
the P6-16 procedure):

```bash
npx -y vercel@latest deploy --prod --yes
curl -sS -o /dev/null -w '%{http_code}\n' https://<deployment>/kasir/login
curl -sS https://<deployment>/mining/health
# Then log in as admin, export one XLSX report, and repeat POST /mining/run
# 11 times with the X-API-Key to observe 200/400 then 429 + Retry-After.
```

The exact smoke scripts used for P6-16 are operator-local under
`.omo/evidence/P6-16/`; the deployment procedure and manual checks are in
[`docs/deployment/vercel.md`](deployment/vercel.md). A clean clone can re-run the
commands above but cannot read the original logs.

## 4. Measured release evidence

### 4.1 Tests and quality

| Check | Result | Measured at | Evidence |
|---|---|---|---|
| PHP 8.4.27 full suite (latest local, Debian) | **1728 tests / 21345 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **06:27.829** (387,829 s), memory **232.50 MB**; final file-DB clean rerun alone at `4c2486fd` **05:17.365** (317,365 s), memory **232.50 MB** (run paralel sempat transient `AndroidBootstrapTest` 500 yang tidak terulang); targeted customer suite 69 tests / 741 assertions, 13 test phone/invalid-session baru | `4c2486fd` (memory/file-DB) | `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md`; `.omo/evidence/final-suite-customer-session-lows-rerun/summary.txt`, `junit.xml` |
| PHP 8.4.27 full suite (previous local, historical, Debian) | **1715 tests / 21207 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **06:15.446** (375,446 s), memory **230.50 MB**; final file-DB at `490eea64` **06:19.664** (379,664 s), memory **230.50 MB** (berjalan saat spec Playwright uncommitted, backend unchanged); targeted identity suite 48 tests / 404 assertions, targeted customer/order/payment/receipt 263 tests / 2815 assertions | `490eea64` (memory/file-DB) | `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`; `.omo/evidence/final-suite-customer-session/summary.md`, `junit.xml` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **04:29.898** (269,898 s), memory **230.50 MB**; file-DB last measured at `70b0f382` **12:02.052** (1697/20989, historical/previous); targeted `QrisProofUploadTest` 11 tests / 78 assertions | `af876b6e` (memory) | `.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `summary.md` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1697 tests / 20989 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **05:21.203** (321,203 s), memory **230.50 MB**; final file-DB at `70b0f382` **12:02.052** (722,052 s), memory **230.50 MB** (paralel dengan Playwright; commit setelahnya JS/spec/docs only); targeted QRIS/Owner 280 tests / 3044 assertions | `4d566515` (memory) / `70b0f382` (file-DB) | `.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`; `.omo/evidence/final-suite-qris-defer/phpunit.out`, `junit.xml` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1690 tests / 20832 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **04:44.708** (284,708 s), memory **230.50 MB**; file-DB not re-run after `3dad9df7`; targeted seeding PHPUnit 20 tests / 346 assertions / 0 failures / 0 errors / 0 skipped (3 consecutive runs; external env leak `DEMO_PASSWORD=External-Leak-Pass` 5/128 passed); `SecretsEnvMatrixTest` 8 tests / 2284 assertions OK | `3dad9df7` | `.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1688 tests / 20784 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **04:20.540** (260,540 s), memory **230.50 MB**; file-DB not re-run after `54499965`; targeted seeding PHPUnit 18 tests / 314 assertions / 0 failures / 0 errors / 0 skipped | `54499965` | `.omo/evidence/ux/demo-password-constant/phpunit-memory.log` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1686 tests / 20724 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), memory **05:47.382**, file-DB **07:28.716** (diukur saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`), memory **228.50 MB** | `c92ff373` | `.omo/evidence/final-suite-uuid-fixes/junit.xml`, `phpunit.log`; `.omo/evidence/ux/review-fix-backend/summary.md` (memory) |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1684 tests / 20642 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), file-DB **05:35.029**, memory **230.50 MB**; full memory suite at `4f782c77` ±5m03s with same counts | `757de2e4` / `4f782c77` | `.omo/evidence/final-suite-uuid/junit.xml`, `phpunit.log`, `phpunit.exit`; `.omo/evidence/ux/uuid-unify-backend/summary.md` (memory) |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), **06:16.911**, memory **228.50 MB** | `0afef8de` | `.omo/evidence/final-suite-batch2-low/junit.xml` and `phpunit.log` |
| PHP 8.4.27 full suite (previous local final, historical, Debian) | **1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), **10:08.255**, memory **230.50 MB** | `6819403b` | `.omo/evidence/final-suite-batch2/junit.xml` and `phpunit.log` |
| PHP 8.4.27 full suite (previous local, historical, Debian) | **1667 tests / 20069 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), **04:21.285**, memory **230.50 MB** | `1af814f9` | `.omo/evidence/final-suite-debian-4/junit.xml` and `phpunit.log` |
| PHP 8.4.27 full suite (previous local, historical) | **1663 tests / 20025 assertions / 0 failures / 0 errors / 6 skipped** (all `Tests\Feature\Concurrency\CodeGenerationRaceTest`, opt-in `RUN_RACE_TESTS=1`), **06:26.618**, memory **228.50 MB** | `47cc7266` | `.omo/evidence/final-suite-debian-2/junit.xml` and `phpunit.log` |
| PHP 8.5.12 full suite (round-1 history) | **1540 tests / 18153 assertions / 0 failures / 0 errors / 19 skipped**, **08:23.488** wall time | `3312b802` | `.omo/evidence/review-fixes-h/junit.xml`; JUnit total 495.594 s |
| PHP 8.5.12 full suite (historical) | **1614 tests / 18999 assertions / 0 failures / 0 errors / 19 skipped**, **12:44.708** wall time | `a19552f0` | `.omo/evidence/final-suite/junit.xml` and `phpunit.log` |
| PHP 8.4.28 matrix (pre-review) | **1495 tests / 17970 assertions / 0 failures / 6 skipped** | `b7bb07b9` | `.omo/evidence/P10-01/junit-84.xml` |
| Vitest | **390 tests** in 34 files pass (latest at `4c2486fd`, 58.87s; parallel final run 81.08s historical; `npm run typecheck` pass; eslint/stylelint/prettier pass per lane (pre-existing ignored-file warnings only); React `preserveScroll` stderr warning pre-existing/non-failing; includes identity server/cache sync, phone 10–15 digit, `hasCachedTableMismatch` guard, invalid/corrupt/empty-phone cache rejection, checkout name+phone validation, trim helpers, hydration/sync Identity/Menu/Cart/History/Layout, `customerSession`, QRIS defer/upload/back/skip, bottom-only receipt navigation, primary awaiting **Kembali ke Riwayat**, helper cue `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`, `Receipt/Show` public/owner flags, history filters, `Pagination` DS, loading guards; previous 367/34 at `490eea64` 50.42s historical (frontend lane prior run 58.39s historical/parallel), 333/32 at `af876b6e` 67.66s historical, 74.24s at `1a26a4af`; full at `70b0f382` parallel lane 88.74s historical/parallel; previous 328/32 at `452ba01e` historical, 323/32 at `757de2e4` historical, 317/33 at `0afef8de` historical, 313/33 at `6819403b` historical, and 299/32 on 2026-12-15 historical; coverage last measured at `b7bb07b9`: lines **79.83%**, design-system lines **100%** (not re-measured) | 2026-12-31 (`4c2486fd`); `b7bb07b9` (coverage) | `.omo/evidence/ux/customer-session-lowfix/vitest.log`, `summary.md`, `typecheck.log`; previous `.omo/evidence/final-suite-customer-session/vitest.log`, `summary.md`, `.omo/evidence/ux/customer-session-frontend/summary.md`; previous `.omo/evidence/ux/qris-defer-lowfix/vitest.log`, `summary.md`, `.omo/evidence/ux/qris-defer-submit-frontend/summary.md`, `.omo/evidence/ux/receipt-bottom-back/summary.md`, `.omo/evidence/final-suite-qris-defer/vitest.log`, `typecheck.log`; historical `.omo/evidence/final-suite-uuid-fixes/vitest.log`, `.omo/evidence/ux/review-fix-frontend/summary.md`, `.omo/evidence/ux/uuid-unify-frontend/summary.md`, `.omo/evidence/final-suite-batch2-low/vitest.log`; `.omo/evidence/P10-01/vitest.log` (coverage, historical) |
| Playwright Chromium (latest local) | **116 passed / 0 failed / 0 skipped**, **8.3m** final rerun clean (run paralel pertama 115/116 karena satu timeout screenshot visual 5000ms dengan baseline byte-identical; targeted subset 9 passed; no spec/baseline changes); termasuk 2 regresi identity server-canonical + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; axe **0 critical / 0 serious** across 32 visual scenarios (29 moderate); console errors empty; CSS budget **20,540 B gzip** (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded **71,340 B gzip** (69.67 KB); build succeeded | `4c2486fd` | `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` |
| Playwright Chromium (previous local final, historical) | **116 passed / 0 failed / 0 skipped**, **5.7m**; termasuk 2 regresi identity server-canonical + regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; 7 spec Playwright berubah; tidak ada baseline berubah (`visual diff` kosong); axe **0 critical / 0 serious** across 32 visual scenarios (29 moderate); console errors empty; CSS budget **20,540 B gzip** (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded **71,340 B gzip** (69.67 KB) | `4391f76e` | `.omo/evidence/ux/playwright-customer-session/summary.md` and `full-chromium.log` |
| Playwright Chromium (previous local final, historical) | **114 passed / 0 failed / 0 skipped**, **7.7m**; termasuk regresi QRIS draft-before-upload/back ke Choose, bottom-only receipt nav, dan primary awaiting **Kembali ke Riwayat**; spec berubah `e2e-critical.spec.ts` + `customer-menu-ux.spec.ts`; tidak ada baseline berubah (`public-receipt` 4/4 byte-identical); axe **0 critical / 0 serious** across 32 visual scenarios (29 moderate); console errors empty; CSS budget **20,540 B gzip** (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route), Filament theme excluded **71,340 B gzip** (69.67 KB); build manifest `Show-CiBElHJ6.js`, CSS `app-BpA7Ysuo.css` | `67f3921a` | `.omo/evidence/ux/playwright-qris-defer/summary.md` and `full-chromium-final.log` |
| Playwright Chromium (previous local final, historical) | **114 passed / 0 failed / 0 skipped**, **366.19 s (6.1m)**; e2e-critical **8/8** (dalam full run); spec `customer-menu-ux.spec.ts` +11 baris (computed margin-bottom `4px`, gap nama→harga 3.5–4.5px pada 360px, tinggi ≤100px); baseline berubah tepat 1: `customer-cart-360.png`; axe **0 critical / 0 serious** across 32 visual scenarios; console errors empty; CSS budget **20,602 B gzip** (20.12 KB / 120 KB total; 20.12 KB / 60 KB per route), Filament theme excluded **71,340 B gzip** (69.67 KB) | `987b0b7b` | `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` |
| Playwright Chromium (previous local final, historical) | **114 passed / 0 failed / 0 skipped**, **340 s (5.6m)**; e2e-critical **8/8** (QRIS-first → upload page → unified owner page → Kembali ke Riwayat → history server filters; Detail link same-tab); 8 baselines refreshed: `customer-cart-{360,768,1024,1440}.png` and `public-receipt-{360,768,1024,1440}.png`; axe **0 critical / 0 serious** across 32 visual scenarios; CSS budget **20,601 B gzip** (20.12 KB / 120 KB total; 20.12 KB / 60 KB per route) | `757de2e4` | `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` |
| Playwright Chromium (previous local final, historical) | **114 passed / 0 failed / 0 skipped**, **415 s (6.9m)**; no spec or baseline changes; axe **0 critical / 0 serious** across 32 visual scenarios; CSS budget **20,544 B gzip** (20.06 KB / 120 KB total; 20.06 KB / 60 KB per route); e2e-critical unified QRIS/payment flow passed (including disabled-during-navigation guard) | `0afef8de` | `.omo/evidence/ux/playwright-batch2-final/summary.md` and `full-chromium.log` |
| Playwright Chromium (previous local final, historical) | **114 passed / 0 failed / 0 skipped**, ~**490 s (8.1m)**; axe **0 critical / 0 serious** across 32 visual scenarios incl. `customer-cart` and `public-receipt` widths; CSS budget **20,573 B gzip** (20.09 KB / 120 KB total; 20.09 KB / 60 KB per route); 8 baselines refreshed: `customer-cart-{360,768,1024,1440}.png` and `public-receipt-{360,768,1024,1440}.png`; new tests cover mobile cart compact/no overflow/price order, coarse menu card height stability, session table fallback, History/About header alignment, public receipt no-note/No. Pesanan size/padding; e2e-critical adapted to unified QRIS status flow | `6819403b` | `.omo/evidence/ux/playwright-batch2/summary.md` and `full-chromium.log` |
| Playwright Chromium (historical) | **107/107** passed at `d09e9103`; **107/107** refresh at `201e01ed` (menu specs + visual baselines); **105/105** at `a19552f0` | `d09e9103`, `201e01ed`, `a19552f0` | `.omo/evidence/ux/playwright-final/summary.md` and `full-chromium-run4.log`; `.omo/evidence/ux/playwright-post-seed/full-chromium.log` and `full-chromium-junit.xml` (`a19552f0`) |
| E2E critical flows | **Regresi identity server-canonical + QRIS deferred submit + receipt bottom-only** at `4c2486fd` (latest local; no spec changes; targeted subset 9 passed): returning customer via Identity melihat order lama tanpa POST order baru; cache-only identity di `sessionStorage` sync JSON di Riwayat + reload → order lama muncul tanpa order baru; historical `67f3921a` run: first arrival `/pembayaran/qris` asserts SQLite order `status=draft`, `payment_method IS NULL`; back ke `/pembayaran` (Draft); pilih QRIS lagi ke `/pembayaran/qris` (Draft); upload bukti submit ke `/pesanan/{uuid}`; owner tanpa top back, primary awaiting **Kembali ke Riwayat** → `/pelanggan/riwayat`; riwayat server filters (`?status=pending\|completed`, Semua `/pelanggan/riwayat`, empty state Selesai) → Detail link same-tab `/pesanan/{uuid}`; historical `987b0b7b` run: QRIS-first upload page → upload success → unified owner page (Kembali, waiting banner, proof-submitted note, 15s polling hint, no "Bukti Dikirim!", no optional upload button) → riwayat server filters; historical isolated run **8/8** on port 8010 at `a19552f0`; previous final run at `6819403b` includes **8/8** adapted to unified QRIS status flow and History receipt link; previous final Chromium run at `0afef8de` includes unified QRIS/payment flow (choose → status → optional proof upload → status → Kembali ke Riwayat → history → Detail receipt) with disabled-during-navigation guard | `4c2486fd` (latest), `4391f76e` (previous), `67f3921a` (historical), `987b0b7b` (historical), `757de2e4` (historical), `a19552f0` (historical), `6819403b` (previous), `0afef8de` (previous) | `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` (final); previous `.omo/evidence/ux/playwright-customer-session/summary.md` and `full-chromium.log` (historical); `.omo/evidence/ux/playwright-qris-defer/summary.md` and `full-chromium-final.log` (previous historical); `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-post-seed/e2e-critical-isolated.log`; `.omo/evidence/ux/playwright-batch2/summary.md` and `full-chromium.log` (previous); `.omo/evidence/ux/playwright-batch2-final/summary.md` and `full-chromium.log` (previous) |
| Guards | `tools/check-tests.sh`, `tools/check-docs.sh`, `tools/check-migrations.sh`, `tools/turso/check-install.sh` all exit **0**; at `4c2486fd`: `check-tests` OK, `check-migrations` OK, `check-docs` pre-docs-sync 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked; `turso/check-install` exit 0; docs sync 2026-12-31 di `4c2486fd`: 60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked | at `4c2486fd`; previous at `490eea64`: `check-tests`/`check-migrations` OK, `check-docs` 455 inline paths pre-docs-sync, `turso/check-install` exit 0; previous docs sync 2026-12-31 at `4391f76e`: 453 inline paths; previous docs sync 2026-12-31 at `af876b6e` (455 inline paths; `.omo/evidence/ux/qris-defer-lowfix/summary.md`); previous 2026-12-31 at `67f3921a` (450 inline paths; `.omo/evidence/ux/docs-qris-defer/summary.md`); pre-docs-sync `70b0f382` (454 inline paths; `.omo/evidence/final-suite-qris-defer/guard-*.log`); previous docs sync 2026-12-31 at `3dad9df7` (454 inline paths) and `54499965` (452 inline paths); previous 2026-12-17 at `987b0b7b` (pre-docs-sync, 439 inline paths) | `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/`; previous `.omo/evidence/final-suite-customer-session/summary.md`, `guard-*.log`; previous `.omo/evidence/ux/qris-defer-lowfix/summary.md`; previous `.omo/evidence/ux/docs-qris-defer/summary.md`; previous `.omo/evidence/final-suite-qris-defer/guard-*.log`; previous `.omo/evidence/ux/demo-password-constant/summary.md`; previous `.omo/evidence/final-suite-uuid-fixes/guard-*.log`; docs sync re-run `.omo/evidence/ux/docs-review-fixes/summary.md`; previous `.omo/evidence/ux/docs-final/summary.md` (historical); `.omo/evidence/final-suite-batch2-low/check-tests.log`, `check-docs.log`, `check-migrations.log`, `check-install.log` (historical); historical `.omo/evidence/final-suite-batch2/guards.log`, `.omo/evidence/final-suite-debian-4/tools_check-*.log`, `.omo/evidence/final-suite-debian-2/tools_check-*.log` and `.omo/evidence/final-suite/*.log` |
| Migrations | **29** applied = 23 create-only + 6 additive; **0** data-writing migrations; **0** legacy names; `create_orders_table` tanpa `receipt_token`; `public_id` UUID v4 `string(36)`; database existing wajib `migrate:fresh --seed` tanpa data migration/legacy | `987b0b7b` (tanpa perubahan skema sejak `4f782c77`/`757de2e4`) | `.omo/evidence/final-suite-uuid-fixes/guard-check-migrations.log`; `.omo/evidence/ux/docs-final/summary.md` (historical); `.omo/evidence/P10-01` (historical); `tools/check-migrations.sh` |

The 1540/18153 run at `3312b802` is retained as the round-1 history. The latest
local full suite at `4c2486fd` (1728 tests / 21345 assertions / 0 failures / 0
errors / 6 skipped; memory 06:27.829, final file-DB clean rerun alone 05:17.365,
memory 232.50 MB, PHP 8.4.27 on Debian; run paralel sempat transient
`AndroidBootstrapTest` 500 yang tidak terulang) supersedes the previous local
final `490eea64` run (1715 tests / 21207 assertions / 0 failures / 0 errors / 6
skipped; memory 06:15.446, final file-DB 06:19.664, memory 230.50 MB, PHP 8.4.27
on Debian; berjalan saat spec Playwright uncommitted, backend unchanged;
historical), the previous local final `af876b6e` run
(1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped; memory
04:29.898, memory 230.50 MB, PHP 8.4.27 on Debian; file-DB last `70b0f382`
12:02.052 historical), the previous local final `70b0f382`/`4d566515` run
(1697 tests / 20989 assertions / 0 failures / 0 errors / 6 skipped; memory
05:21.203 at `4d566515`, final file-DB 12:02.052 at `70b0f382`, memory 230.50
MB, PHP 8.4.27 on Debian; commit setelahnya JS/spec/docs only), the previous
local final `3dad9df7` run (1690 tests / 20832 assertions / 0 failures / 0 errors / 6
skipped; memory 04:44.708, memory 230.50 MB, PHP 8.4.27 on Debian; file-DB not
re-run), the previous local final `54499965` run (1688 tests / 20784 assertions
/ 0 failures / 0 errors / 6 skipped; memory 04:20.540, memory 230.50 MB, PHP
8.4.27 on Debian; file-DB not re-run), the previous local final `c92ff373` run
(1686 tests / 20724 assertions / 0 failures / 0 errors / 6 skipped; memory
05:47.382, file-DB 07:28.716 diukur saat CSS-only `452ba01e` mendarat di
tengah run dengan Vitest/typecheck di `452ba01e`; memory 228.50 MB, PHP 8.4.27
on Debian), the previous local final `757de2e4` / `4f782c77` run
(1684 tests / 20642 assertions / 0 failures / 0 errors / 6 skipped; file-DB
05:35.029, memory 230.50 MB; full memory suite at `4f782c77` ±5m03s), the
previous local final `0afef8de` run (1674 tests / 20148 assertions / 0
failures / 0 errors / 6 skipped, 06:16.911, memory 228.50 MB), the previous
local final `6819403b` run (1674 tests / 20148 assertions / 0 failures / 0
errors / 6 skipped, 10:08.255, memory 230.50 MB), the previous local final
`1af814f9` run (1667 tests / 20069 assertions / 0 failures / 0 errors / 6
skipped, 04:21.285, memory 230.50 MB), the previous local `47cc7266` run (1663
tests / 20025 assertions / 0 failures / 0 errors / 6 skipped, 06:26.618, memory
228.50 MB), and the historical `a19552f0` run (1614 tests / 18999 assertions /
0 failures / 0 errors / 19 skipped, 12:44.708); all of those previous runs are
kept as historical. The run at `4c2486fd` includes the customer session low
fixes: canonical phone validation (`CustomerSession::isValidPhone`, trim,
`^[0-9]{10,15}$`; `hasIdentity()` requires name + valid phone; invalid legacy
session renders Identity without redirect loop; history treats invalid phone as
null; shared `customer.has_identity=false`), frontend table mismatch guard
(`hasCachedTableMismatch`: no POST/reload, clear cache+cart, redirect once to
`customer.entry` with server table), invalid/corrupt/empty-phone cache rejection
(Cart redirects entry and does not checkout; `CustomerCartPanel` requires valid
name + phone before checkout; History uses `hasServerCustomerIdentity`), trim
helpers, and the exact discount fallback rule (server name/phone always win when
`hasIdentity()`; payload `has_discount_access` overridden only when
`discountAccess() !== null`; identity present + discount null uses payload
fallback and binds it; no identity uses payload identity/discount and binds
them), on top of the canonical customer session identity fixes at `490eea64`
(server Laravel session canonical; `sessionStorage`
cache/prefill only; phone 10–15 digit; shared `customer` prop hanya route
`customer.*`; checkout server override; history phone + `rememberedOrderIds`
fallback; cache sync di Identity/Menu/Cart/History) and the QRIS
deferred-flow review fixes (diagram/TTL docs, bottom label, resubmit TTL
regression test, Draft lifespan docblocks, Choose helper cue) and the QRIS
deferred submit (Option A), bottom-only receipt navigation, and primary awaiting
label **Kembali ke Riwayat** on top of the demo seed
env-isolation/password-constant changes and the `c92ff373` baseline: round-2
fixes, post-acceptance hardening,
Low-fix commits, the latest UI batch, single-UUID unified order page, receipt
footer removal, Indonesian routes, server history filters, pagination DS, cart
spacing, the review-fix round (1 Medium QRIS kill-switch + 9 Low) through
`987b0b7b`, and the docs sync; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in tests gated by
`RUN_RACE_TESTS=1`. The PHP 8.4.28 row is the last cross-version matrix and
**predates** the review-fix round and hardening; it was not re-run. The 13
additional skips on PHP 8.5 are sodium-dependent tests that run on 8.4.28
because the host 8.5 lacks `ext-sodium`.

Round 2 was also verified with targeted suites: exports + mining **212 tests /
1511 assertions** (`7ea8a98e`), auth + customer **160 / 1223** (`b2919f8e`),
and admin + datamining **352 / 2755** (`44570e6d`). The round-2 full-suite
re-run was completed at `a19552f0` (historical); the previous local
verification after the later hardening commits completed at `47cc7266`, the
previous local final after the Low-fix commits completed at `1af814f9`, the
previous local final after the latest UI batch completed at `6819403b`, the
previous local verification after the `0afef8de` Low review fixes completed at
`0afef8de`, the previous local verification after the single-UUID/unified order
page batch completed at `757de2e4`, the previous local final verification after
the review-fix round completed at `c92ff373` (file-DB/memory), the previous
local verification after the seeder-only commit completed at `54499965`
(memory; file-DB not re-run), the previous local verification after the demo
seeder hardening completed at `3dad9df7` (memory; file-DB not re-run), the
previous local verification after the QRIS deferred submit + bottom-only receipt
navigation batch completed at `67f3921a` (PHPUnit final file-DB `70b0f382`,
memory `4d566515`; Vitest `1a26a4af`; Playwright `67f3921a`), the local
verification after QRIS deferred-flow review fixes completed at
`af876b6e` (memory; file-DB last `70b0f382`; Vitest `af876b6e`; Playwright last
`67f3921a`), the previous local verification after the canonical customer
session fixes completed at `4391f76e` (PHPUnit `490eea64` memory/file-DB;
Vitest `490eea64`; Playwright `4391f76e`; historical), and the latest local
verification after the customer session low fixes completed at `4c2486fd`
(PHPUnit `4c2486fd` memory/file-DB clean rerun; Vitest `4c2486fd`; Playwright
`4c2486fd`; §12).

### 4.2 Vercel (Hobby smoke)

The smoke deployment predates the review-fix commits. The QRIS proof, password
reset delivery, queue/scheduler, and storage fixes were verified locally; no
live Vercel acceptance matrix was recorded after them. A later redeploy log
exists at `.omo/evidence/P6-16/deploy.log`, but it has no acceptance
measurements.

| Item | Measurement |
|---|---|
| URL | `https://capstone2-p604-smoke.vercel.app` |
| Region | `sin1` |
| Container sizes | web **275 MB**; mining **155 MB** |
| Database | Turso/libSQL; data survives cold start |
| Cold start | **5.1–5.4 s** |
| Exports | XLSX streamed in **2.6 s**; no file written; audit `path=null` |
| Mining | synchronous; association **6 s cold / 0–1 s warm**; Prophet **2–3.9 s**; `jobs=0` after every run |
| HTTP | `/kasir/login` **200**; admin dashboard **200** |
| Storage | Logical `media`/`private`/`exports` map to `media-s3`/`private-s3`/`exports-s3`; S3/R2 credentials are required for uploads (RK-08) |
| Queue / scheduler | `vercel.queue=false`, `vercel.scheduler=false` (`afc6d6b9`); password reset uses `notifyNow()`; five daily scheduler commands are still registered but do **not** run on Vercel (RK-07). Stale export/mining rows are reaped opportunistically from the request path (`7ea8a98e`), but that is not scheduler execution. |

### 4.3 Android (SM-T225, Android 14 / SDK 34)

| Item | Measurement |
|---|---|
| Artifact | signed release APK **222 MB**; `minSdk 33`; `arm64-v8a` |
| 16 KB page size | aligned and verified on the **installed** artifact |
| Cold starts | **10/10**; median **562 ms**; first content **~2.0 s** |
| Memory (PSS) | **191 MB** after dashboard; **237 MB** after the heaviest admin table |
| ANR | **0** |
| Cut list | verified **404** on the device |
| Risk acceptance | 12 risks **R-01..R-12** accepted through **S-01..S-13**, valid until **2027-06-09** |

### 4.4 Load

| Check | Measurement |
|---|---|
| Vercel read load (771 reads, 0% errors) | p50 **177 ms** / p95 **559 ms** / p99 **5.05 s**; 8 login requests over 5 s, consistent with cold starts |
| Earlier Turso WAN run | p99 **11.49 s** (P6-06, 100 sequential `SELECT 1` over TLS) |
| Local 100-order burst | **100/100** orders; 0 errors; no `SQLITE_BUSY`; local server is single-process, ≈**5 s/order**, total **10m45.3s**, serialized |

### 4.5 VPS

| Item | Status |
|---|---|
| Runbooks and scripts | exist under `docs/deployment/` and `scripts/` |
| Live TLS / deploy / restore | never executed — **`UNVERIFIED LIVE`** |

## 5. Review findings and closure

Two post-acceptance review rounds were run. Round 1 found **19 findings**:
2 blockers, 6 high, 6 medium, and 5 low. Round 2 re-checked the fixes and found
that **H3 and H6 were only partially closed** at `7467de67`, plus four follow-up
items: the residual stale-row gap, a customer rate-limit fallback bypass, a
silent password-reset mail failure, and business-time drift outside the
exporters. The original review artifact was never committed; this section is the
in-repo record.

**Status vocabulary.** CLOSED = fixed and pinned by a test or an explicit
recorded check. PARTIAL = fixed on some paths but a named gap remains. OPEN =
not fixed by this review-fix series.

### 5.1 Round-1 findings (19)

| ID | Severity | Finding | Status | Closed by |
|---|---|---|---|---|
| B1 | Blocker | QRIS proof links always returned 403 on Vercel because the absolute signed URL was validated against the HTTPS→HTTP hop. | **CLOSED** | `b134a717` |
| B2 | Blocker | Excel exports used UTC for date bounds, display, and grouping instead of the business timezone. | **CLOSED** | `4bd3533c`, `f9f9bc4a` |
| H3 | High | Mid-stream export failure could leave the audit row `processing`; the raised PHP execution limit was never restored. | **CLOSED** — partial at `7467de67`, completed by `7ea8a98e` | `4bd3533c`, `3312b802`, `7ea8a98e` |
| H4 | High | libSQL retried `BEGIN IMMEDIATE` without ending the stale server transaction. | **CLOSED** | `b6816ae4` |
| H5 | High | Vercel QRIS proof viewing read the wrong (local) disk and called `path()` on an S3-capable disk. | **CLOSED** | `b134a717` |
| H6 | High | Mining failures before `execute()` or process death left `running` rows forever. | **CLOSED** — partial at `7467de67`, completed by `7ea8a98e` | `b6816ae4`, `7ea8a98e` |
| H7 | High | Empty `TRUSTED_PROXIES` turned per-IP throttles into one global bucket on Vercel. | **CLOSED** — audit IP attribution remains RK-05 | `ba8e93a0` |
| H8 | High | VPS mining was silently capped at 60 s despite the 900 s VPS configuration. | **CLOSED** | `b6816ae4` |
| M9 | Medium | `FEATURE_EXPORTS=false` did not stop export generation or signed downloads. | **CLOSED** | `4bd3533c` |
| M10 | Medium | Vercel advertised queue/scheduler capabilities it did not run; password reset was queued forever. | **CLOSED** | `afc6d6b9` |
| M11 | Medium | `APP_URL` was required by the HTTPS-forcing code but not validated at container start. | **CLOSED** | `afc6d6b9` |
| M12 | Medium | Public mining `/run` was protected only by a shared key, with no body cap or rate limit. | **CLOSED** | `805a5e06` |
| M13 | Medium | Streamed exports reached through a signed URL bypassed `LimitGuard`. | **CLOSED** | `4bd3533c` |
| M14 | Medium | Acceptance record claimed in-repo evidence and overstated queue/scheduler/upload coverage. | **CLOSED** | `7467de67`; this commit |
| L15 | Low | `k6/read-load.js` did not threshold response-content checks, so a 200 with a wrong body could pass. | **OPEN** | — |
| L16 | Low | E2E did not exercise a synchronous mining run or reservation expiry. | **OPEN** — `c3ea683e` strengthened the vps surface assertion only | — |
| L17 | Low | A failed re-download of a completed streamed export overwrote its audit row as failed. | **CLOSED** | `4bd3533c` |
| L18 | Low | libSQL package kept stale duplicate classes and a duplicate `strict_types` declaration. | **OPEN** | — |
| L19 | Low | Operational hygiene: ignored `set_time_limit` result, non-HTTPS `DATAMINING_URL`, tag-pinned base images, stale queue comments, scratch artifacts. | **PARTIAL** — timeout comments corrected in `b6816ae4`; other items remain | `b6816ae4` |

### 5.2 H3/H6 correction (round 2)

The earlier record said all blockers and highs were fixed at `7467de67`. That
was only true for the paths covered by the round-1 tests: a process killed
before the export shutdown handler ran, or a Vercel deployment with
`scheduler=false`, could still leave stale `processing`/`running` rows forever.
`7ea8a98e` closes the residual gap with opportunistic sweeps invoked from the
normal request path, so a scheduler is not required to repair stale rows:

- **Exports:** `processing` rows older than **600 s** since `started_at`
  (falling back to `created_at`) are marked `failed`, at most 100 rows per
  request, with a **60 s** per-process throttle.
- **Mining:** `running` rows older than
  **`MiningClient::pipelineTimeoutSeconds() + 300 s`** since `created_at` are
  marked `failed`, at most 100 rows per request, with a **60 s** per-process
  throttle.
- The scheduled commands (`exports:cleanup`, `datamining:prune`) call the same
  units in 500-row batches. The sweeps make the stale-row state self-healing
  under normal traffic; they do **not** make the scheduler run on Vercel.

### 5.3 Round-2 follow-ups (4)

| ID | Severity | Finding | Status | Closed by |
|---|---|---|---|---|
| R2-01 | High (H3/H6 residual) | Stale export and mining rows were still not reaped where the scheduler is disabled (Vercel). | **CLOSED** | `7ea8a98e` |
| R2-02 | Medium | Customer rate-limit fallback used a rotatable session id, so an anonymous caller could mint unbounded buckets. | **CLOSED** | `b2919f8e` |
| R2-03 | Medium | Synchronous password-reset mail failure returned 500 for a known email while an unknown email returned success, and skipped the audit row. | **CLOSED** | `b2919f8e` |
| R2-04 | Medium | Export UI defaults, dashboard widgets, and mining datasets still used UTC calendar days. | **CLOSED** | `44570e6d` |

**Customer fallback (`b2919f8e`).** `RateLimitKey::customer()` now uses the
constant key **`customer|no-table`** when no table and no bound customer identity
exist; a bare session id is no longer treated as identity. Table-bound
(`customer-table|<id>`) and identified-session (`customer-session|<hash>`)
buckets are unchanged. Tests prove a rotating session cookie still hits 429 on
the 61st request.

**Silent mail failure (`b2919f8e`).** `PasswordResetService::deliver()` catches
`Throwable`, logs `auth.password_reset.mail_failed` with the recipient address
redacted, still records `password.reset_link_sent`, and returns the same generic
302/status as an unknown email. A Vercel-profile test throws a
`TransportException` and asserts no 500, the audit row, and no email in the log.

**Business time (`44570e6d`).** The export page defaults/max date, the mining
`DatasetQuery` bounds and grouping, and the `PenjualanChartWidget` /
`PemakaianBahanBakuWidget` ranges/grouping now use `BusinessTime`
(`Asia/Jakarta`, UTC+7). Boundary tests cover 17:00 UTC as 00:00 WIB.

### 5.4 What the M14 rewrite changed (retained history)

- **Evidence location.** The record no longer says the evidence "exists in this
  repository". §3 states plainly that `.omo/evidence/**` is gitignored and
  absent from a clean checkout, and gives reproduction commands.
- **Waiver 2 (P6-05).** The old claim that "no queue path remains" was false:
  `CashierPasswordReset` was still queued. It is now true only because
  `afc6d6b9` set `vercel.queue=false` and the notification uses `notifyNow()`.
- **Waiver 3 (P6-06).** Only expired-reservation release is replaced by the
  request-path conditional update. `exports:cleanup`, `datamining:prune`,
  `ops:prune`, `qris:prune`, and `backup:verify` are still scheduled and do
  **not** run on Vercel; that is listed as RK-07, not hidden in a waiver.
- **Uploads.** Uploads are not "lost on the ephemeral filesystem".
  `config/filesystems.php` maps the Vercel logical disks to `media-s3`,
  `private-s3`, and `exports-s3`; without S3/R2 credentials uploads **fail**,
  and with them they persist (RK-08).
- **G1/G4.** Both gates are PASS only after their failure paths were covered by
  the review fixes; the previous PASS was not supported by failure-path
  evidence.
- **Numbers and audit.** The 1540/18153 suite was measured at `3312b802`; the
  final all-fixes full suite at `a19552f0` is recorded in §4.1. This table
  records all 19 round-1 findings and the 4 round-2 follow-ups so the review is
  auditable from a clean clone.

**Verification.** Round-1 fixes were verified by targeted tests, Pint, PHP lint,
and the literal full PHP suite at `3312b802`. Round-2 fixes were verified by
targeted suites: exports + mining **212 tests / 1511 assertions** (`7ea8a98e`),
auth + customer **160 / 1223** (`b2919f8e`), and admin + datamining
**352 / 2755** (`44570e6d`). No live Vercel re-run of QRIS proof delivery, SMTP
password reset, or S3/R2 uploads was performed; those remain part of the waived
Vercel production gate (G6) and the risks in §7.

## 6. Waivers

Each waiver records the reason and the condition that would close it. Waivers
1–5 have no expiry date in this record; the owner must set one when signing.
Waiver 6 is bounded by the Android risk acceptance expiry of **2027-06-09**.
A waiver does not convert a failed criterion into a PASS.

| # | Waiver | Reason | What would close it |
|---|---|---|---|
| 1 | **P6-04** — R2/S3 object storage for exports | **Superseded.** Exports stream synchronously to `php://output` and store nothing; the audit row is `path=null` and no export file exists. Uploaded proofs and media are a separate path and do use S3/R2 on Vercel. | If a persisted export or object-storage export path is reintroduced, run P6-04: upload `media`/`private`/`exports`, verify signed downloads, redeploy persistence, no local file, and no chart bucket. |
| 2 | **P6-05** — Vercel worker daemon | **Superseded for the current paths, with a correction.** `vercel.queue=false` since `afc6d6b9`; exports and mining are synchronous. `CashierPasswordReset` still implements `ShouldQueue`, but `PasswordResetService::deliver()` uses `notifyNow()` when the queue capability is false, so no job is dispatched on Vercel. The earlier claim that no queue path remained was false before that fix. | If any queued job path is reintroduced (export, mining, notification), deploy and verify a worker daemon or external worker, or make the path synchronous; check `jobs`/`failed_jobs` and the `DATAMINING_URL` binding. |
| 3 | **P6-06** — Vercel scheduler daemon | **Partially replaced, not eliminated.** `stock:release-expired-reservations` is replaced by an idempotent conditional `UPDATE` per row on cashier/customer request paths. `7ea8a98e` also reaps stale export and mining rows opportunistically from the request path. The scheduled commands — `exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`, `backup:verify` — are registered in `routes/console.php` but **do not run on Vercel** (`scheduler=false`, no Vercel Cron), so retention deletion and backup verification remain inactive. This is an open limitation, RK-07, not a claim that scheduling is fully replaced. | If those jobs are required on Vercel, implement and verify Vercel Cron or an external cron/worker that runs `schedule:run` (or the individual commands), inspect `schedule:list`, and record job/command evidence. |
| 4 | **VPS live** — TLS, deploy, restore | No server was provisioned; runbooks and scripts exist but were never exercised live. | Provision a host; execute deploy, TLS, backup/restore drill (row counts + `PRAGMA integrity_check` + `PRAGMA foreign_key_check`), scheduler run, and rollback; record evidence and remove `UNVERIFIED LIVE`. |
| 5 | **Vercel production use** | Hobby is **non-commercial**; commercial use requires Pro. Also: no S3/R2 credentials or verified object storage, no failover, no PITR restore drill, five daily scheduler jobs do not run, the mining rate limit is per instance, and audit IPs show the ingress address. | Pro plan; provision and verify S3/R2 for all three logical disks; add external cron or accept the missing jobs in writing; add a global edge/WAF mining limit; pin trusted-proxy/real-IP configuration or accept ingress IPs; multi-region/failover and a PITR restore drill; monitoring; re-run cold-start and load evidence on Pro. |
| 6 | **Android release** | Kiosk/DPC, a production keystore, and a tested lost-device procedure are **not in place**; the app is **testing only**. | Meet and verify the three blocking preconditions in [`docs/security/risk-acceptance-android.md`](security/risk-acceptance-android.md): OS lock + kiosk/DPC; production keystore + secret manager + `versionCode` policy; tested remote wipe or explicit written data-breach acceptance. Then re-run the device gate and re-sign. |

## 7. Open risks

These are residual risks, not waivers. Several are also reasons a gate remains
WAIVED; they are listed here so they are not hidden behind a gate label. The list
was re-checked after `7ea8a98e`: all **12** remain open, and none was closed by
either review round. RK-07 is narrower because stale rows are now reaped
opportunistically, but the scheduled commands themselves still do not run.

| # | Risk | Measurement / impact | Mitigation / owner |
|---|---|---|---|
| RK-01 | **Turso `TRANSACTION_TIMEOUT`** | A write transaction held **>~5 s** under contention is force-rolled back by Turso. `PRAGMA busy_timeout` is unsupported over Hrana, so a client busy timeout cannot bound a server-side transaction. Measured: a competing `BEGIN IMMEDIATE` blocked **4.5–4.9 s** and the holder was force-rolled back at ~5 s. | Keep write transactions short; retry on a fresh connection; supervise the process because there is no client request timeout. Owner: DB Engineer. |
| RK-02 | **WAN tail latency** | Read p99 is **5.05 s** (P10-03: 771 reads, 0% errors; p50 177 ms / p95 559 ms). An earlier Turso run observed p99 **11.49 s** (P6-06: 100 sequential `SELECT 1` over TLS). | Monitor tail latency; keep compute and Turso regions close; do not claim a tail-latency SLA. Owner: DevOps. |
| RK-03 | **FFI teardown segfault** | Observed intermittently after successful output (exit 139 after JSON/OK was written). Mitigated by explicit statement teardown, but still a risk and not proven eliminated. | Unset statements explicitly before connection teardown; treat exit 139 after flushed output as a teardown defect, verify the output separately, and rerun. Owner: DB Engineer. |
| RK-04 | **Local order creation ≈5 s/order** | 100/100 orders succeeded in **10m45.3s** on a single-process harness (≈**5 s/order**, 9.3 orders/min, serialized). Not re-measured under FrankenPHP. | Measure order creation under FrankenPHP on the real VPS before café use; keep transactions short and re-run the k6 burst on the host. Owner: DevOps + Backend. |
| RK-05 | **Audit IPs show the ingress address** | With `TRUSTED_PROXIES` empty on Vercel, audit and log IP columns record the Vercel ingress address, not the client. Identity-based rate limits (`ba8e93a0`, `b2919f8e`) no longer depend on IP, but attribution is still wrong. | Pin trusted proxies/real-IP headers at the edge, or explicitly accept ingress-only audit IPs. Owner: Security + DevOps. |
| RK-06 | **Mining rate limit is per instance** | The 10 requests/60 s limit lives in the mining process; a fleet of N instances allows N×10/min and a restart/cold start resets the window. | Add a Vercel edge/WAF rule for `/mining/run` if a global limit is required. Owner: DevOps + Security. |
| RK-07 | **Vercel scheduler jobs do not run** | `vercel.scheduler=false` and no Vercel Cron is configured. `exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`, and `backup:verify` never execute on Vercel; only expired-reservation release is replaced in the request path. `7ea8a98e` reaps stale export rows (600 s) and stale mining rows (pipeline timeout + 300 s) opportunistically, so orphaned status rows no longer persist under normal traffic — but the scheduled commands themselves (`exports:cleanup`, `ops:prune`, `qris:prune`, `backup:verify`) remain inactive, and `datamining:prune` retention still does not run. | External cron/worker, or an explicit written acceptance of the retention/verification gap. Owner: DevOps. |
| RK-08 | **Vercel storage requires S3/R2 credentials** | `config/filesystems.php` maps Vercel `media`/`private`/`exports` to `media-s3`/`private-s3`/`exports-s3`. Without credentials, uploads (QRIS proof, images) **fail**; with them, objects persist. This is not "lost on the ephemeral filesystem". | Provision buckets + credentials, configure CORS/lifecycle/signed URLs, and verify upload/read on the deployment. Owner: DevOps + Backend. |
| RK-09 | **VPS live is `UNVERIFIED`** | No host was provisioned. Deploy, TLS, scheduler, backup/restore, and rollback have never been executed on a real server. | Close waiver 4 with live evidence. Owner: DevOps. |
| RK-10 | **Android release controls are missing** | Kiosk/DPC, a production keystore, and a tested lost-device procedure are not in place; several scale scenarios are unmeasured. The app is testing only. | Close waiver 6 with the three blocking preconditions and a re-signed release. Owner: Android + Security. |
| RK-11 | **Owner password was rotated during smoke testing** | The current value is stored outside the repository on the operator's machine; it is not in any committed file. The credential has been rotated once but is not in a production secret manager. | Move the credential into the owner's secret manager and rotate it again before production. Owner: Security + DevOps. |
| RK-12 | **Smoke orders in the Turso database** | Three smoke orders **`P615-SMOKE-01..03`** exist in Turso. P6-15 `db-final.json` counts **5 orders total**, which also includes the earlier P6-07/P6-08 smoke orders `ORD-091226-0001..0002`. | Delete the smoke orders or explicitly retain them with an owner decision; do not treat the live database as clean production data. Owner: Backend + DevOps. |

## 8. What would make this production-ready

### 8.1 `vps`

- Provision a host per the plan (minimum 2 vCPU / 4 GB / 40 GB SSD; recommended
  4 vCPU / 8 GB / 80 GB NVMe; Ubuntu 24.04; Docker).
- Execute [`docs/deployment/vps.md`](deployment/vps.md): deploy app + worker +
  scheduler, terminate TLS, and prove health checks.
- Run the backup/restore drill with row counts plus `PRAGMA integrity_check` and
  `PRAGMA foreign_key_check`; verify the rollback image.
- Verify the real scheduler runs all six registered commands, including
  `exports:cleanup`, `datamining:prune`, `ops:prune`, `qris:prune`, and
  `backup:verify`.
- Re-measure order creation under FrankenPHP and run the k6 order burst on the
  real host; confirm p95 targets and zero `SQLITE_BUSY`.
- Pin proxy/ingress settings so audit IPs are client IPs, enable monitoring and
  alerts, and set backup retention/offsite policy.
- Run the full acceptance matrix against the live VPS and record the evidence;
  change the status from `UNVERIFIED LIVE`.

### 8.2 `vercel`

- Move to a paid Pro plan; Hobby is non-commercial.
- Provision S3/R2 buckets and credentials for `media-s3`, `private-s3`, and
  `exports-s3`; verify QRIS proof upload/read, image persistence, signed URLs,
  CORS, lifecycle, and redeploy persistence. Without credentials uploads fail.
- Add Vercel Cron or an external cron/worker for `exports:cleanup`,
  `datamining:prune`, `ops:prune`, `qris:prune`, and `backup:verify`; verify
  `schedule:list` and the job logs. Retain `vercel.scheduler=false` only if the
  jobs are accepted as missing in writing. The opportunistic stale-row sweeps
  from `7ea8a98e` repair export/mining status on the request path, but they do
  not perform retention deletion, pruning, or backup verification.
- Add a global edge/WAF limit for `/mining/run` if the per-instance limit is not
  sufficient.
- Pin trusted-proxy/real-IP configuration so audit IPs are client IPs, or
  explicitly accept ingress-only attribution.
- Add failover and recovery: multi-region Turso or a documented restore path;
  run a PITR/branch restore drill.
- Keep write transactions under ~5 s and add retry/backpressure for
  `TRANSACTION_TIMEOUT`; test authenticated write load, not only reads.
- Verify password reset mail delivery with `vercel.queue=false` and
  `notifyNow()` against the real SMTP provider; verify `APP_URL` is set and
  migrations are a release step, not a container boot step.
- Clean smoke data (`P615-SMOKE-01..03` and the earlier orders), move the owner
  password into a secret manager, and re-run cold-start/load tests on Pro.
- Re-run the review-fix verification (QRIS proof, exports, mining limits) on
  the live deployment; local tests are not a live acceptance record.

### 8.3 `android`

- Configure and test kiosk/DPC: device owner/lock task, home/back/recents blocked,
  OS lock with ≤5-minute auto-lock, lock on boot, idle returns to OS lock.
- Generate an owner production keystore (4096-bit RSA, validity 10,000 days),
  store it in a secret manager, sign in CI, define a monotonic `versionCode`
  policy, and escrow the certificate.
- Test a lost-device procedure: remote lock/erase, backup-key rotation, and
  terminal identity re-issue — or record explicit written acceptance that a lost
  device is treated as a data breach.
- Run a full 8-hour shift without ANR and exercise the unmeasured scale
  scenarios: 100 menus, 5-item order, 100-row Filament list, 100k-order database.
- Re-run the performance gate on a 4 GB target device; the test device is
  2.82 GB, below the plan assumption.
- Re-check the one-off Livewire 404 modal if it recurs, then update
  [`docs/deployment/android.md`](deployment/android.md) and the risk acceptance;
  the owner re-signs.

## 9. Owner signature

**Blank by design.** This record does not fill in the owner's name, date, or
decision. The owner (or an authorised representative) must complete this block
before any release claim is made.

| Field | Value |
|---|---|
| Owner name (Nama pemilik) | ______________________________________ |
| Date (Tanggal) | ______________________________________ |
| Decision (Keputusan) | ☐ Approve without waivers (Setuju tanpa waiver)<br>☐ Approve with waivers (Setuju dengan waiver)<br>☐ Reject (Tolak) |
| Conditions / notes (Catatan) | ______________________________________ |
| Signature (Tanda tangan) | ______________________________________ |

## 10. Evidence index

All paths below are under `.omo/evidence/` on the operator's machine and are
**not committed** (gitignored). They are cited for traceability, not as files a
clean clone can open.

| Area | Evidence |
|---|---|
| Local verification matrix (PHP, Vitest, guards) | `.omo/evidence/P10-01/summary.md` |
| Playwright 97/97 after asset republish | `.omo/evidence/P10-02/summary-republish-assets.md` |
| E2E critical flows 8/8 and vps datamining assertion | `.omo/evidence/P10-02b/summary.md` |
| k6 read load and local order burst | `.omo/evidence/P10-03/summary.md` |
| Turso transaction recovery and timeout decision | `.omo/evidence/P6-06b/summary.md` |
| Vercel deployment, migration, persistence | `.omo/evidence/P6-07/summary.md` |
| Vercel redeploy without wildcard proxy | `.omo/evidence/P6-08/summary.md` |
| Streamed exports on Vercel | `.omo/evidence/P6-10/summary.md` |
| Mining container deployment | `.omo/evidence/P6-12/summary.md` |
| Synchronous web → mining end-to-end | `.omo/evidence/P6-15/summary.md` |
| Post-review Vercel deploy and smoke | `.omo/evidence/P6-16/summary.md` |
| Pre-review 1504-test PHP suite | `.omo/evidence/P6-14/summary.md` |
| Last completed 1540-test PHP suite (round 1, `3312b802`) | `.omo/evidence/review-fixes-h/summary.md` and `junit.xml` |
| Latest local PHP suite (1728 tests / 21345 assertions, `4c2486fd`, Debian PHP 8.4.27, 2026-12-31; memory 06:27.829, final file-DB clean rerun 05:17.365, memory 232.50 MB; run paralel sempat transient `AndroidBootstrapTest` 500, tidak terulang; targeted customer 69/741, 13 test phone/invalid-session baru) | `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`, `.omo/evidence/ux/customer-session-lowfix/summary.md`, `.omo/evidence/final-suite-customer-session-lows-rerun/summary.txt`, `junit.xml` |
| Previous local PHP suite (1715 tests / 21207 assertions, `490eea64`, historical, Debian PHP 8.4.27, 2026-12-31; memory 06:15.446, final file-DB 06:19.664, memory 230.50 MB; targeted identity 48/404, customer/order/payment/receipt 263/2815) | `.omo/evidence/ux/customer-session-backend/phpunit-memory.log`, `.omo/evidence/final-suite-customer-session/summary.md`, `junit.xml` |
| Previous local PHP suite (1697 tests / 20990 assertions, `af876b6e`, historical, Debian PHP 8.4.27, 2026-12-31; memory 04:29.898, memory 230.50 MB; file-DB last `70b0f382` 12:02.052 1697/20989 historical; targeted `QrisProofUploadTest` 11/78) | `.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `summary.md` |
| Previous local PHP suite (1697 tests / 20989 assertions, `70b0f382`/`4d566515`, historical, Debian PHP 8.4.27, 2026-12-31; memory 05:21.203 at `4d566515`, final file-DB 12:02.052 at `70b0f382` paralel dengan Playwright, memory 230.50 MB; targeted QRIS/Owner 280/3044) | `.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`, `.omo/evidence/ux/qris-defer-submit-backend/summary.md`, `.omo/evidence/final-suite-qris-defer/phpunit.out`, `junit.xml` |
| Previous local PHP suite (1690 tests / 20832 assertions, `3dad9df7`, historical, Debian PHP 8.4.27, 2026-12-31; memory 04:44.708, memory 230.50 MB; file-DB not re-run after `3dad9df7`; targeted seeding 20/346, `SecretsEnvMatrixTest` 8/2284) | `.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log`, `summary.md` |
| Previous local PHP suite (1688 tests / 20784 assertions, `54499965`, historical, Debian PHP 8.4.27, 2026-12-31; memory 04:20.540, memory 230.50 MB; file-DB not re-run after `54499965`) | `.omo/evidence/ux/demo-password-constant/phpunit-memory.log`, `summary.md` |
| Previous local PHP suite (1686 tests / 20724 assertions, `c92ff373`, historical, Debian PHP 8.4.27, 2026-12-17; file-DB diukur saat CSS-only `452ba01e` mendarat di tengah run; Vitest/typecheck di `452ba01e`) | `.omo/evidence/final-suite-uuid-fixes/junit.xml`, `phpunit.log`, `vitest.log`, `typecheck.log`, `guard-*.log`; `.omo/evidence/ux/review-fix-backend/summary.md`, `.omo/evidence/ux/review-fix-frontend/summary.md`, `.omo/evidence/ux/playwright-review-fixes/summary.md`, `.omo/evidence/ux/docs-review-fixes/summary.md` |
| Previous local PHP suite (1684 tests / 20642 assertions, `757de2e4`/`4f782c77`, historical, Debian PHP 8.4.27, 2026-12-17) | `.omo/evidence/final-suite-uuid/junit.xml`, `phpunit.log`, `phpunit.exit`, `vitest.log`, `typecheck.log`, `vitest.exit`; `.omo/evidence/ux/uuid-unify-backend/summary.md` and `.omo/evidence/ux/uuid-unify-frontend/summary.md` |
| Previous local PHP suite (1674 tests / 20148 assertions, `0afef8de`, historical, Debian PHP 8.4.27, 2026-12-17) | `.omo/evidence/final-suite-batch2-low/junit.xml`, `phpunit.log`, `vitest.log`, `typecheck.log`, and `check-*.log` |
| Previous local PHP suite (1674 tests / 20148 assertions, `6819403b`, historical, Debian PHP 8.4.27) | `.omo/evidence/final-suite-batch2/junit.xml`, `phpunit.log`, `vitest.log`, `typecheck.log`, and `guards.log` |
| Previous local PHP suite (1667 tests / 20069 assertions, `1af814f9`, historical, Debian PHP 8.4.27) | `.omo/evidence/final-suite-debian-4/junit.xml`, `phpunit.log`, and guard logs `tools_check-*.log` |
| Previous local PHP suite (1663 tests / 20025 assertions, `47cc7266`, historical, Debian PHP 8.4.27) | `.omo/evidence/final-suite-debian-2/junit.xml`, `phpunit.log`, and guard logs `tools_check-*.log` |
| Historical full PHP suite (1614 tests / 18999 assertions, `a19552f0`) | `.omo/evidence/final-suite/junit.xml` and `phpunit.log` |
| Review-fix lanes A–H (exports, QRIS, libSQL/mining, Vercel, rate limits, tests, mining bound, execution limit) | `.omo/evidence/review-fixes-a/` … `.omo/evidence/review-fixes-h/` |
| Round-2 lanes J–L (customer fallback + mail, stale-row sweeps, business time) | `.omo/evidence/review-fixes-j/`, `review-fixes-k/`, `review-fixes-l/` |
| This audit update | `.omo/evidence/review-fixes-m/summary.md` |
| Latest local Vitest 390 tests / 34 files (`4c2486fd`, 2026-12-31; 58.87s; parallel final run 81.08s historical; typecheck pass; previous 367/34 at `490eea64` 50.42s historical) | `.omo/evidence/ux/customer-session-lowfix/vitest.log`, `summary.md`, `typecheck.log`; previous `.omo/evidence/final-suite-customer-session/vitest.log`, `summary.md` |
| Latest local Playwright Chromium 116/116 (`4c2486fd`, 2026-12-31; 8.3m final rerun clean; run paralel pertama 115/116 timeout screenshot visual 5000ms baseline byte-identical; targeted subset 9 passed; no spec/baseline changes; CSS 20,540 B gzip; no baseline changed; 2 regresi identity server-canonical + QRIS defer-upload + bottom-only receipt nav + Kembali ke Riwayat) | `.omo/evidence/ux/playwright-customer-session-lowfix/summary.md`, `full-chromium.log`, `junit.xml` |
| Previous local Playwright Chromium 116/116 (`4391f76e`, historical, 2026-12-31; 5.7m; CSS 20,540 B gzip; no baseline changed; 2 regresi identity server-canonical + QRIS defer-upload + bottom-only receipt nav + Kembali ke Riwayat) | `.omo/evidence/ux/playwright-customer-session/summary.md` and `full-chromium.log` |
| Previous local Playwright Chromium 114/114 (`67f3921a`, historical, 2026-12-31; 7.7m; CSS 20,540 B gzip; no baseline changed; QRIS defer-upload + bottom-only receipt nav + Kembali ke Riwayat) | `.omo/evidence/ux/playwright-qris-defer/summary.md` and `full-chromium-final.log` |
| Previous local Playwright Chromium 114/114 (`987b0b7b`, historical, 2026-12-17; 366.19 s; 1 baseline changed) | `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` |
| Previous local Playwright Chromium 114/114 (`757de2e4`, historical, 2026-12-17) | `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` |
| Previous local Playwright Chromium 114/114 (`0afef8de`, historical, 2026-12-17) | `.omo/evidence/ux/playwright-batch2-final/summary.md` and `full-chromium.log` |
| Previous local Playwright Chromium 114/114 (`6819403b`, historical, 2026-12-17) | `.omo/evidence/ux/playwright-batch2/summary.md` and `full-chromium.log` |
| Historical Playwright Chromium 107/107 (`d09e9103`) | `.omo/evidence/ux/playwright-final/summary.md` and `full-chromium-run4.log` |
| Historical Playwright Chromium 105/105 and post-seeder evidence (`a19552f0`; refresh 107/107 at `201e01ed` recorded separately) | `.omo/evidence/ux/playwright-post-seed/summary.md` |
| E2E critical 8/8 (full run `987b0b7b` and `757de2e4`; historical isolated `a19552f0`; `d09e9103` also 8/8; previous `6819403b` includes 8/8 adapted to unified QRIS status flow; previous `0afef8de` includes unified QRIS/payment flow) | `.omo/evidence/ux/playwright-review-fixes/summary.md` and `full-chromium.log` (final); `.omo/evidence/ux/playwright-final-unify/summary.md` and `full-chromium.log` (previous historical); `.omo/evidence/ux/playwright-post-seed/e2e-critical-isolated.log`; `.omo/evidence/ux/playwright-batch2/summary.md` (previous); `.omo/evidence/ux/playwright-batch2-final/summary.md` (previous) |
| Seeder audit final counts (0 High / 1 Medium, factory-only M11) | `.omo/evidence/ux/seed-audit/report.md` |
| Request-free order services and demo seeder rewrite | `.omo/evidence/seq-refactor/phase1/summary.md`, `phase2/summary.md`, `phase3/summary.md` |
| Post-acceptance hardening documentation reconciliation | `.omo/evidence/final-docs/summary.md` |
| Previous post-review verification documentation update (2026-12-15), UI batch docs reconciliation, final low-fix verification docs update, and single-UUID/unified order page/Indonesian routes/history filter docs sync (2026-12-17) | `.omo/evidence/ux/docs-final/summary.md` |
| Review-fix round documentation sync: feature flags on order page, neutral pagination/shared nav, mobile cart spacing/padding, k6/README smoke alignment, final verification at `c92ff373`/`452ba01e`/`987b0b7b` (2026-12-17) | `.omo/evidence/ux/docs-review-fixes/summary.md` |
| Seeder password-constant documentation sync: local PHPUnit at `54499965` and demo credential note (2026-12-31) | `.omo/evidence/ux/demo-password-constant/summary.md` |
| Demo seeder hardening documentation sync: local PHPUnit at `3dad9df7`, env isolation/fallback tests, and updated guard/env counts (2026-12-31) | `.omo/evidence/ux/demo-password-constant/summary.md`, `phpunit-memory-lows.log` |
| QRIS defer-submit + bottom-only receipt navigation documentation sync: local PHPUnit at `70b0f382`/`4d566515`, Vitest at `1a26a4af`, Playwright at `67f3921a`, and receipt action label **Kembali ke Riwayat** (2026-12-31) | `.omo/evidence/ux/docs-qris-defer/summary.md` |
| QRIS deferred-flow review fixes documentation sync: local PHPUnit at `af876b6e`, Vitest at `af876b6e`, Playwright last at `67f3921a` (2026-12-31) | `.omo/evidence/ux/qris-defer-lowfix/summary.md` |
| Canonical customer session identity documentation sync: local PHPUnit at `490eea64`, Vitest at `490eea64`, Playwright at `4391f76e` (2026-12-31) | `.omo/evidence/ux/docs-customer-session/summary.md` |
| Customer session low fixes documentation sync: latest local PHPUnit at `4c2486fd`, Vitest at `4c2486fd`, Playwright at `4c2486fd` (2026-12-31) | `.omo/evidence/ux/customer-session-lowfix/summary.md` |
| Android release performance gate | `.omo/evidence/P7-05/summary.md` |
| Android install/upgrade/16 KB/stability | `.omo/evidence/P7-08/summary.md` |
| Android risk acceptance | [`docs/security/risk-acceptance-android.md`](security/risk-acceptance-android.md) |
| Phase 11 architecture/test audit | `.omo/evidence/A1/` through `.omo/evidence/A7/` |

## 11. Not claimed

- This document is **not** a release approval; the owner signs.
- `vps` is **not** live-verified; it remains `UNVERIFIED LIVE`.
- `vercel` is **not** production-ready; the live site is a Hobby smoke
  deployment and Hobby is non-commercial.
- `android` is **testing only**; it is not claimed secure and must not be used
  for real café/customer data until the blocking preconditions are met.
- No waiver in this record converts a failed criterion into a PASS.
- The latest local verification is measured at `4c2486fd` (PHPUnit memory and
  final file-DB clean rerun alone at `4c2486fd`: 1728 tests / 21345 assertions /
  0 failures / 0 errors / 6 skipped, memory 06:27.829, final file-DB 05:17.365,
  memory 232.50 MB, PHP 8.4.27 on Debian; run paralel sempat transient
  `AndroidBootstrapTest` 500 yang tidak terulang; targeted customer 69 tests /
  741 assertions, 13 test phone/invalid-session baru; all 6 skips are
  `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
  `RUN_RACE_TESTS=1`), with Vitest **390 tests / 34 files** with `npm run
  typecheck` pass (latest `4c2486fd`, 58.87s; parallel final run 81.08s
  historical; previous 367/34 at `490eea64` 50.42s historical, 333/32 at
  `af876b6e` 67.66s historical; identity server/cache sync, phone 10–15 digit,
  `hasCachedTableMismatch` guard, invalid/corrupt/empty-phone cache rejection,
  checkout name+phone validation, trim helpers, hydration/sync
  Identity/Menu/Cart/History/Layout, `customerSession`; eslint/stylelint/prettier
  pass per lane with pre-existing ignored-file warnings only; React
  `preserveScroll` stderr warning pre-existing non-failing), and Playwright
  Chromium **116 passed / 0 failed / 0 skipped** at `4c2486fd` (8.3m final rerun
  clean; run paralel pertama 115/116 timeout screenshot visual 5000ms baseline
  byte-identical; targeted subset 9 passed; no spec/baseline changes; 2 regresi
  identity server-canonical: returning customer via Identity dan cache-only sync
  di Riwayat, order lama muncul tanpa POST order baru; no baseline changed; axe
  0 critical / 0 serious across 32 visual scenarios (29 moderate); console errors
  empty; CSS budget 20,540 B gzip; Filament excluded 71,340 B gzip; build
  succeeded). It is local operator evidence, not a live deployment or release
  approval. Previous local runs remain `490eea64` (PHPUnit 1715 tests / 21207
  assertions, 0 failures / 0 errors, 6 skipped, memory 06:15.446, final file-DB
  06:19.664, memory 230.50 MB; historical), `4391f76e` (Playwright 116/116,
  5.7m; historical), `af876b6e` (PHPUnit 1697 tests / 20990 assertions,
  0 failures / 0 errors, 6 skipped, memory 04:29.898, memory 230.50 MB;
  historical),
  `70b0f382`/`4d566515` (PHPUnit 1697 tests / 20989 assertions, 0 failures / 0
  errors, 6 skipped, memory 05:21.203, final file-DB 12:02.052, memory 230.50
  MB; historical), `3dad9df7` (PHPUnit 1690 tests / 20832 assertions,
  0 failures / 0 errors, 6 skipped, memory 04:44.708, memory 230.50 MB; file-DB
  not re-run; historical), `54499965` (PHPUnit 1688 tests / 20784 assertions, 0
  failures / 0 errors, 6 skipped, memory 04:20.540, memory 230.50 MB; file-DB
  not re-run; historical), `c92ff373` / `987b0b7b` (PHPUnit 1686 tests / 20724
  assertions, 0 failures / 0 errors, 6 skipped, memory 05:47.382, file-DB
  07:28.716 diukur saat CSS-only `452ba01e` mendarat di tengah run;
  Vitest/typecheck di `452ba01e`, memory 228.50 MB; Vitest 328/32; Playwright
  114/114), `757de2e4` / `4f782c77` (PHPUnit 1684 tests / 20642
  assertions, 0 failures / 0 errors, 6 skipped, file-DB 05:35.029 / memory
  suite ±5m03s, memory 230.50 MB; Vitest 323/32; Playwright 114/114 340 s, 8
  baselines refreshed, CSS 20,601 B gzip), `0afef8de` (PHPUnit 1674 tests /
  20148 assertions, 0 failures / 0 errors, 6 skipped, 06:16.911, memory 228.50
  MB; Vitest 317/33; Playwright 114/114 415 s, CSS 20,544 B gzip), `6819403b`
  (PHPUnit 1674 tests / 20148 assertions, 0 failures / 0 errors, 6 skipped,
  10:08.255, memory 230.50 MB; Vitest 313/33; Playwright 114/114 ~490 s with 8
  baselines refreshed; CSS 20,573 B gzip), `1af814f9` (PHPUnit 1667 tests /
  20069 assertions, 0 failures / 0 errors, 6 skipped, 04:21.285, memory 230.50
  MB), `47cc7266` (PHPUnit 1663 tests / 20025 assertions, 0 failures / 0 errors,
  6 skipped, 06:26.618, memory 228.50 MB), and `a19552f0` (PHPUnit 1614 tests /
  18999 assertions, 0 failures / 0 errors, 19 skipped, 12:44.708; Playwright
  105/105), plus `d09e9103` and `201e01ed` (Playwright 107/107); the 1540/18153
  result at `3312b802` remains round-1 history. All previous runs are
  historical.
- Post-acceptance hardening (§12) changes implementation and local test counts
  through `4c2486fd` (including the review-fix round: 1 Medium QRIS kill-switch
  + 9 Low, the seeder password-constant/env-isolation work, QRIS deferred
  submit, bottom-only receipt navigation, the awaiting label **Kembali ke
  Riwayat**, QRIS deferred-flow review fixes, canonical customer session
  identity, and customer session low fixes: valid phone canonical, table
  mismatch guard, invalid cache/checkout validation, trim sync, exact discount
  fallback); gate verdicts are unchanged (G5, G6, G7, G8 remain WAIVED, and
  `vps`, `vercel`, and `android` remain waived) and no release is claimed.
- Four low findings remain open or partial (L15, L16, L18, L19); they are recorded
  honestly in §5 and are test/cleanup debt, not blocker/high closures.
- No `.omo/evidence/**` file is present in a clean checkout; the numbers are
  reproducible only by re-running the commands in §3.

## 12. Post-acceptance hardening (Dec 2026)

Fifty-nine recorded commits after `7467de67` hardened order checkout, cashier
acceptance, menu catalog/cache, customer UI, cart/menu/table refinements,
unified payment status/receipt/header flow, single-UUID public id/unified order
page, Indonesian URLs, server history filters, pagination DS, seeding, backend
QRIS/TTL hardening, feature flags on the order pages, mobile cart spacing, k6
smoke paths, and E2E isolation, closed review low findings and the review-fix
round (1 Medium QRIS kill-switch + 9 Low), added canonical customer session
identity phone validation/table mismatch guards/final verification, and
reconciled active documentation without changing any gate verdict or waiver in
this record. Commit descriptions on older rows are historical; paths or
components they mention may have been replaced or removed by later rows
(`4f782c77`, `07b120c3`, `757de2e4`, `a71cceb6`, `c92ff373`, `54499965`,
`3dad9df7`, `67f3921a`, `af876b6e`, `4391f76e`, `5c924832`, `4c2486fd`):

| Commit | Change |
|---|---|
| `b4100f3c` | Turso FFI autoload guard tolerates restricted `ffi.enable`; `turso/check-install` guard tightened. |
| `812e2c2f` | Neutral error page with area-aware CTAs (admin/kasir/customer/unknown, capability-aware); "Coba Lagi" for 419/429/500/503. |
| `f6f57a8a` | Customer navigation: bottom nav <768px, top nav ≥768px; single tab source `customerNav.ts`. |
| `f33d2132` | Removed redundant cart-bar count badge; fixed desktop toast offset. |
| `f9b98f9e` | Customer order **Draft** state: order created as draft at checkout; `ChooseCash`/`ChooseQris` transition draft→submitted (superseded by `f161e85d`, which adds cashier acceptance `submitted → pending` and TTL); drafts hidden from history, dashboards, exports, active lists, and Filament; `DraftOrderReaper` deletes stale drafts after reservation TTL + 5 min and releases reservations; repeated checkout replaces the session's previous draft; state machine `draft → submitted\|cancelled`. |
| `e588f0f1` | Demo cafe table `short_code` random (no `MEJA%04d`). |
| `fe78d3c9` | Request-free order use-case services `CustomerOrderPlacement`, `CashierOrderPlacement`, `OrderPaymentChoice`; actions are thin JSON adapters. |
| `fa098df6` | ProductionSeeder/SettingSeeder/AndroidSeeder non-clobbering + Android profile guard; factories fixed (OrderFactory code format via generator, required columns). |
| `a3548832` | DemoCafeSeeder rewritten to drive application use cases with `Carbon::setTestNow`; default 90 days × 12 orders/day (measured ≈1.214 orders, ≈88 s); seeder audit now 0 High / 1 Medium remaining (factory-only M11). |
| `a19552f0` | Playwright **105/105** Chromium (historical); e2e-critical isolated on port 8010 + own database; 4 `public-receipt` baselines refreshed. |
| `f161e85d` | Customer lifecycle `draft → submitted → pending → processing → completed` (cancelled from draft/submitted/pending/processing; `unpaid → completed\|cancelled`). Cash `acceptSubmitted` (`submitted → pending`; QRIS ditolak); QRIS `acceptQris` (`submitted`/`pending → pending`, `qris_status=accepted`); `startProcessing` requires accepted QRIS. TTL `limits.customer_acceptance_ttl_minutes` default 15 / `LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES`; stale submitted cannot be accepted before reaper; `SubmittedOrderReaper` cancels with note `Tidak diterima kasir (kedaluwarsa)` and releases reservations, running opportunistically on placement, menu availability reads, cashier active orders, dashboard, pending count/badge, and scheduled command. Submitted excluded from dashboard sales and Penjualan/Pendapatan & Laba exports; shown in customer history and cashier active/pending lists. |
| `f199e6c0` | Removed duplicate sold-out pill from customer menu card. |
| `30f1a490` | Dropped dead positioning CSS on customer menu card media. |
| `c5fc6213` | Server-side customer menu catalog: pagination/filter/snapshot endpoints, category metadata cache, 200-ID snapshot, client snapshot refresh for loaded menu/cart; malformed Inertia query sanitized and JSON validation 422. |
| `ce96170b` | Shared `FilterChips` DS (`role=group`/`aria-pressed`, keyboard navigation, `equal` layout for History and `scroll` layout for Menu, canonical chip style) replaces `Tabs`. |
| `79671eee` | DemoCafeSeeder drives the new lifecycle through cashier acceptance; `DemoScenarioTest` covers fresh submitted cash/QRIS pinned near `runNow` surviving reaper and a customer menu request. |
| `fd8152ed` | Restored cashier login theme (`Pages/Auth/Login.tsx` imports `cashier.css`/`login.css`, `.app-shell[data-interface='cashier']`, no botanical backdrop) and button-styled customer top nav. |
| `c1147e1b` | Hid native Edge password reveal/clear icons via `::-ms-reveal`/`::-ms-clear`. |
| `de9dae6e` | PasswordField toggle hover surface inset via padding/`background-clip: content-box` (inline `backgroundClip` for cashier layer), 44px hit target. |
| `201e01ed` | Playwright menu specs and Debian visual baselines refreshed (historical **107/107** Chromium run). |
| `e391d32b` | Frontend review fixes: compact `<480px` customer cart card (48px thumb + info, actions below, 44px steppers; superseded by the single-row compact card in `fd2c4a67`), shared price hierarchy on page/aside, menu group-head reserved height to stop aside flicker, QRIS cancelled branch/poll stop, receipt `submitted` warning tone, and `BadgeStatus` includes `submitted`. |
| `9a96ed6e` | Hardened QRIS acceptance (stale/expired TTL guards, accepted proof upload rejected 409, max 3 resubmits preserving TTL), opportunistic `SubmittedOrderReaper` hooks, and `customer_menu_meta_v2` cache key with legacy `customer_menu` invalidation alongside `menu_categories_cashier`. |
| `90657cd0` | Customer menu page size configurable via `limits.customer_menu_per_page` / `LIMIT_CUSTOMER_MENU_PER_PAGE` default **50** (non-positive clamped to 1); E2E env override **30** for 44-menu load-more coverage. |
| `6277f098` | In-memory menu pool + result cache per filter key (no storage persistence), complete-scope fast path (`Semua` total from unfiltered server response, category via `menu_count`), cached incomplete scopes, load-more server `page + 1` append/cache, and 60s snapshot refresh of loaded/pool/cached with generation race guard. |
| `1942e41b` | Scoped cashier `.cart-item*` CSS selectors in `pos.css`/`responsive.css` under `.cashier-shell` so they cannot override customer `.cart-item*`. |
| `aca582cc` | Documentation reconciliation for lifecycle, menu cache/page-size, UI, and hardening changes across active docs; gate verdicts, waivers, and signature block unchanged. |
| `d09e9103` | Playwright customer menu fast-path specs adapted to local cached scope behavior; 4 `customer-cart-{360,768,1024,1440}.png` visual baselines refreshed; Chromium run **107/107** (historical, superseded by `6819403b` and `0afef8de` 114/114). |
| `47cc7266` | QRIS init critical-path coverage aligned with submitted lifecycle (test-only change). |
| `c9bed1de` | `fix(cashier): guard pending QRIS status menu and refresh QRIS copy` — `OrderCard` blocks `Diproses` (`processing`) while QRIS awaits acceptance (`isQrisAwaitingAcceptance`); `QrisStatus` copy says auto-update every **15 detik** (historical; `QrisStatus` removed in `65c21680`); `QrisProofResponse` adds `proof_url: string \| null`; History page-local filter comment; Vitest **299 tests / 32 files** (historical). |
| `7e7420b0` | `fix(customer): close review lows and resolve menu image URLs` — removed dead `showQrisStatus`, `Order::isQrisResubmitable()`, and `UploadQrisProofAction::DISK` (tests migrated to `disk()`); customer menu relative `image` storage paths resolved via `StorageUrl::public()` while preserving absolute paths/URLs; initial reaper request guard (superseded by `1af814f9`); docs updated for customer table binding and History page-local filter limitation. |
| `1af814f9` | `refactor(cashier): reap submitted orders once per request via middleware` — reaper moved into `TrackCashierHistory` once per authenticated cashier GET (excluding `kasir.order.create`, handled via menu service); removed `app()` request locator from `SubmittedOrderReaper` service; LayerBoundary test passes. |
| `fd2c4a67` | `fix(customer): refine cart prices/layout, menu card stability, and table number` — urutan harga cart: harga efektif bold di kiri, meta qty setelahnya, harga asli dicoret di kanan; kartu mobile `<480px` ringkas satu baris (`42px minmax(0,1fr) auto`, padding 12px, gap 8/10px, thumb 42px, tombol stepper 36px di kolom 3 lewat `.cart-item__actions { display: contents; }`, ±68px, tanpa overflow 320/360/390; aturan kartu mobile lama dihapus, override aside desktop tetap); stabilitas kartu menu coarse pointer (`padding-block: 0` pada stepper 44px); fallback meja sesi di `CustomerMenuController` `index`/`data` dan UI menyembunyikan segmen meja bila tidak diketahui; CSS `cash-modal*` dihapus. |
| `65c21680` | `refactor(customer): unify payment status and receipt views` — pembayaran terpadu: `Choose` tanpa badge belum dikonfirmasi/modal tunai → `/pelanggan/pesanan/{public_id}/status`; `QrisStatus` (entrypoint, halaman, `CustomerQrisStatusPageProps`) dihapus dan state-nya digabung ke `Order/Status` (`showStatus` payload `items`, `table_number`, `qris_status`, `rejection_note`; `status($code)` dihapus; polling 15 detik berhenti terminal/rejected; **Kembali ke Riwayat** → Riwayat, upload opsional → `/payment/qris`, tolak → Upload Ulang); `QrisUpload` tanpa layar sukses "Bukti Dikirim!" dan sukses → status kanonik (`orderData()` dihapus); riwayat tanpa modal struk (`history()` → `receipt_url`, Detail = tautan struk publik satu tab, CSS `receipt-modal*` dihapus); struk publik WhatsApp hanya bila `cafe.whatsapp_number` diatur, `No. Pesanan` sama ukuran, padding `.receipt-row` 5px; header History/About disejajarkan; CSS `qris-success*` dihapus. |
| `6819403b` | `test(playwright): cover unified payment/receipt flow and refresh storefront baselines` — e2e-critical diadaptasi ke alur status QRIS terpadu dan tautan struk riwayat; spec `customer-menu-ux` baru untuk cart mobile ringkas/tanpa overflow/urutan harga, stabilitas tinggi kartu menu coarse, fallback meja sesi, perataan header Riwayat/Tentang, struk publik (tanpa catatan WhatsApp, ukuran `No. Pesanan`, padding 5px); 8 baseline disegarkan (`customer-cart-{360,768,1024,1440}.png`, `public-receipt-{360,768,1024,1440}.png`); suite **114/114**. |
| `494d4055` | `docs: record unified payment/receipt UI batch and final verification` — sinkronisasi docs aktif untuk batch UI pembayaran/struk terpadu dan verifikasi final di `6819403b`; verdict gate, waiver, dan blok tanda tangan tidak berubah. |
| `0afef8de` | `fix(customer): close review lows in payment flow and styles` — padding responsif About dipindah dari `identity.css` ke `responsive.css` (computed layout sama); `Choose`/`QrisUpload` menjaga kontrol submit/upload tetap loading dan nonaktif selama navigasi setelah sukses (reset hanya saat error); menghapus tipe respons tak terpakai (`ChooseCashResponse`, `ChooseQrisResponse`, `PaymentActionResponse`), field `CustomerHistoryRow.customer_name`, dan selector CSS mati (`.qris-banner__title`, `.receipt__section--flush`); 4 test loading-guard ditambahkan. |
| `0ad93598` | `docs: record final low-fix verification at 0afef8de` — sinkronisasi docs aktif untuk verifikasi final low-fix `0afef8de` (PHPUnit 1674/20148, Vitest 317/33, Playwright 114/114); verdict gate, waiver, dan blok tanda tangan tidak berubah. |
| `4f782c77` | `refactor(core): use single UUID public id and unified order page` — `public_id` UUID v4 36 karakter untuk 14 tabel (`App\Support\PublicId::generate()` = `Str::uuid()`, `isValid()` = `Str::isUuid()`); ULID diganti; `receipt_token` dihapus dari schema/model/fillable/retry/routes/seed/factory/tests/offline/ops; `Order::receipt_url` = `/pesanan/{public_id}`; seeder UUID deterministik via `Str::createUuidsUsing(fn () => nextUuid())`; `public_ids:backfill`/`verify` UUID; Manifest/offline export/import validasi UUID; migrasi edit `create_orders_table` tanpa `receipt_token` dan additive `public_id` length 36; tetap 29 migrasi (23+6), 0 data-writing, `check-migrations` exit 0; database existing wajib `migrate:fresh --seed` (tanpa data migration/legacy); halaman terpadu `GET /pesanan/{order}` (`order.show` → `ReceiptController@show` → `Receipt/Show`, capability `profile.capability:receipt`), payload `order` (tanpa `receipt_token`, plus `qris_status`/`rejection_note`), `cafe` (tanpa `receipt_footer`), `receiptUrl`, `isOwner`; draft pemilik redirect pilih pembayaran, publik 404; `/struk-pesanan/{token}` dan `/pelanggan/pesanan/{order}/status` + `showStatus` + `Customer/Order/Status` dihapus tanpa legacy; footer struk dihapus end-to-end; alur QRIS memilih QRIS → halaman unggah `/pelanggan/pesanan/{order}/pembayaran/qris` dulu, tunai → `/pesanan/{order}`, unggah/lewati → `/pesanan/{order}`; URL Indonesia tanpa alias (`/pelanggan/pesanan/{order}/pembayaran`, `/pembayaran/qris`, `/api/pesanan/{order}/bayar/tunai`, `/bayar/qris`, `/bukti-qris`, `/kasir/dasbor`, `/kasir/pesanan/{order}/qris/bukti\|terima\|tolak`, `/kasir/pesanan/{order}/batal`, `/kasir/autentikasi-tidak-tersedia`), nama route internal sebagian besar tetap (`customer.payment.*`, `customer.order.store`, `kasir.*`), `receipt.show-by-token` diganti `order.show`; filter riwayat server-side `status=all/pending/processing/completed` (`pending` = `submitted`+`pending`, draft dikecualikan, total/pagination terfilter, query string dipertahankan), 10/halaman, `filters.status`; tes backend baru/update (UUID, unified page, draft, history pagination/filter, route contract, offline UUID, migration). |
| `07b120c3` | `refactor(customer): unify order receipt/status page and history filters` — frontend halaman terpadu `Receipt/Show`: publik read-only (tanpa back/aksi/polling/navigasi); pemilik back `Kembali` → `/pelanggan/riwayat`, banner/aksi kondisional (`Kembali ke Riwayat`; upload opsional/re-upload QRIS; `Lihat Riwayat`; `Pesan Lagi`), polling 15 detik hanya pemilik aktif non-rejected, tanpa banner menunggu/polling pada completed/cancelled, baris Status selalu ada, catatan luar tetap, footer 2 baris dihapus; halaman/entrypoint/komponen/tipe/test `Customer/Order/Status`, `QrisStatus`, `OrderStatus` dihapus; `Choose` menuju upload QRIS-first/tunai unified, `QrisUpload` sukses/lewati → `/pesanan/{order}`; riwayat dikendalikan `filters.status` via `router.get` partial reload `orders`,`filters`, 10/halaman, query string dipertahankan; batasan filter page-local dihapus; `Pagination` direfaktor ke `.ds-pagination*` DS/token netral (tanpa inline style/tema biru; kasir mengomposisi `cashier-pagination`); CSS mati `.order-status*`, `.receipt__foot*`, `.receipt__code`, `.receipt__footer-text`, `.receipt__section--flush` dihapus; cart name→price margin/gap 4px (halaman+aside), kartu mobile ringkas satu baris dipertahankan; Vitest 323/32. |
| `757de2e4` | `test(playwright): update specs and baselines for UUID order page and Indonesian routes` — e2e-critical diadaptasi ke QRIS-first → halaman unggah → halaman terpadu pemilik (`Kembali`, banner menunggu, catatan bukti terkirim, hint polling 15s, tanpa Bukti Dikirim/tombol upload opsional) → Kembali ke Riwayat → riwayat filter server (`?status=pending/completed`, Semua, empty state Selesai) → Detail same-tab `/pesanan/{uuid}`; spec publik read-only (tanpa back/aksi/polling/footer, catatan luar tetap), helper `public_id` UUID, redirect login `/kasir/dasbor`, cashier proof `/qris/bukti`; 8 baseline disegarkan (`customer-cart-{360,768,1024,1440}.png`, `public-receipt-{360,768,1024,1440}.png`); full Chromium **114/114** (340 s / 5.6m), axe 0 critical/0 serious (32 visual), CSS budget 20,601 B gzip (20.12 KB/120KB total; 20.12 KB/60KB per route), e2e-critical 8/8. |
| `a71cceb6` | `fix(customer): respect feature flags and fix mobile cart/pagination spacing` — `Receipt/Show` memakai prop top-level `qrisProofEnabled`/`whatsappShareEnabled`: share WhatsApp disembunyikan bila flag false; tombol opsional Upload Bukti Pembayaran dan Upload Ulang Bukti disembunyikan bila `qrisProofEnabled=false`; owner rejected mendapat fallback **Kembali ke Riwayat** dengan banner `Hubungi kasir untuk bantuan lebih lanjut.`, heading/alasan penolakan tetap tampil untuk publik/pemilik; `Payment/Choose` memakai `qrisProofEnabled` (QRIS tetap POST `qris-init`, lalu langsung ke `/pesanan/{order}` bila flag false tanpa menyentuh route unggah); `<Pagination>` di `ActiveOrders`/`Receivables/Index` tidak lagi mengoper `cashier-pagination` (nav DS netral `.ds-pagination`, dikelompokkan kiri, tanpa `justify-content: space-between` warisan); `Pagination.test` memakai kelas caller arbitrer `custom-pagination`; override `<480px` `.cart-item__name { margin-bottom: 0 }` dihapus sehingga jarak 4px nama→harga berlaku di halaman mobile + aside; kontrak `ReceiptPayment.payment_method`, `ReceiptOrder.table_number` number\|null tanpa `phone`, `CustomerPaymentChoosePageProps.qrisProofEnabled` + `table_number` number\|null; komentar `ULID` di `resources/js` diganti `UUID`. |
| `c92ff373` | `fix(backend): honor QRIS and WhatsApp feature flags on order pages` — `ReceiptController::show()` menghapus `order.phone` dari payload publik dan mengirim top-level `qrisProofEnabled` (`Feature::enabled('qris_proof')`) serta `whatsappShareEnabled` (`Feature::enabled('receipt_whatsapp')`) bersama `receiptUrl`/`isOwner`; `CustomerPaymentController::showChoose()` mengirim `qrisProofEnabled` top-level di luar cache plus `table_number` integer\|null; route `GET /pelanggan/pesanan/{order}/pembayaran/qris` tetap digate `feature:qris_proof` (404 saat flag mati); `FEATURE_RECEIPT_WHATSAPP=false` membuat `/pesanan/{uuid}` tetap 200 (capability `receipt` saja) dengan share disembunyikan; partial preview WhatsApp admin memakai sampel `https://minepos.com/pesanan/a1b2c3d4-e5f6-4a7b-8c9d-ef1234567890` (bukan `/struk/...`); `k6/cashier/smoke.js` memakai `/kasir/dasbor` + detail `/kasir/pesanan/{public_id}` hanya bila `K6_ORDER_PUBLIC_ID` diisi; `k6/customer/smoke.js` memakai `/pelanggan?meja=` dan `/pesanan/{public_id atau order_id}` (tanpa route status lama); test backend mencakup flag-low, default props true, dan missing `order.phone`. |
| `452ba01e` | `fix(customer): keep compact mobile cart height with name-price spacing` — padding `<480px` `.cart-item` menjadi `var(--space-2) var(--space-3)` (vertikal 8px/horizontal 12px), mempertahankan kartu mobile ringkas satu baris dengan tinggi ~95.84px untuk diskon qty=2 (≤100px test) dan jarak nama→harga 4px; hanya `resources/css/features/customer/cart.css` yang berubah. |
| `987b0b7b` | `test(playwright): assert mobile cart spacing and refresh 360 baseline` — `tests/playwright/customer-menu-ux.spec.ts` (+11 baris) menguji pada 360px computed `.cart-item__name` `margin-bottom` `4px` dan gap nama→harga 3.5–4.5px dengan tinggi kartu ≤100; hanya baseline `tests/playwright/__screenshots__/chromium/visual.spec.ts/customer-cart-360.png` yang berubah; full Chromium **114/114** (366.19 s / 6.1m), axe 0 critical/0 serious (32 visual scenario), console errors kosong, CSS budget 20,602 B gzip (20.12 KB/120KB total; 20.12 KB/60KB per route), Filament theme excluded 71,340 B gzip (69.67 KB). |
| `54499965` | `fix(seeding): keep demo accounts on a constant password` — `UserSeeder::DEFAULT_PASSWORD = 'password'`; default demo seed (`migrate:fresh --seed`, local/testing only) gives all 4 demo accounts (`admin@minepos.com`, `kasir@minepos.com`, `siti@minepos.com`, `budi@minepos.com`) constant password `password`; `DEMO_PASSWORD` env override still wins; rerunning `UserSeeder` is idempotent (same target → same hash), explicit override changes update the hash, and rerunning default resets existing old random demo hashes to `password`; `DemoCafeSeeder` standalone fallback users use `DEMO_PASSWORD ?? UserSeeder::DEFAULT_PASSWORD` (no `Str::password`); `ProductionSeeder` unchanged (still requires explicit `MINE_OWNER_PASSWORD`, refuses default); demo seeders remain local/testing-only; `gc_collect_cycles()` before DemoCafeSeeder RNG seeding keeps replay RNG deterministic against Faker destructor race with the new seeding tests; README demo seed note updated; targeted seeding PHPUnit **18 tests / 314 assertions / 0 failures / 0 errors / 0 skipped**; full memory suite **1688 tests / 20784 assertions / 0 failures / 0 errors / 6 skipped** (04:20.540, 230.50 MB) at `54499965`. |
| `3dad9df7` | `test(seeding): harden demo password env isolation and fallback coverage` — `SeedCorrectnessTest` sets/clears `DEMO_PASSWORD` across `$_SERVER`/`$_ENV`/`putenv`; all phpunit xml variants (`phpunit.xml`, `phpunit.memory.xml`, `phpunit.turso.xml`, `phpunit.sqlite.xml`) force empty `DEMO_PASSWORD`; added standalone `DemoCafeSeeder` fallback tests (default constant + override) and source guard no `Str::password`; `.env.example` adds `DEMO_PASSWORD=` local/testing-only (empty = constant `password`); `docs/security/secrets.md` adds `DEMO_PASSWORD` row and `Last verified: 2026-12-31`; UserSeeder/DemoCafeSeeder/ProductionSeeder behavior unchanged from `54499965`; preview DB unchanged (orders **1215**, 4 users, all login with `password`); targeted seeding PHPUnit **20 tests / 346 assertions / 0 failures / 0 errors / 0 skipped** (3 consecutive runs; external env leak check `DEMO_PASSWORD=External-Leak-Pass` 5/128 passed), `SecretsEnvMatrixTest` **8 tests / 2284 assertions** OK; full memory suite **1690 tests / 20832 assertions / 0 failures / 0 errors / 6 skipped** (04:44.708, 230.50 MB) at `3dad9df7`. |
| `042de1b3` | `test(seeding): cover DEMO_PASSWORD in coverage config` — menambahkan `DEMO_PASSWORD="" force="true"` di `phpunit.coverage.xml` agar lane coverage mengikuti varian phpunit lain; test-only, tanpa perubahan perilaku aplikasi; docs/testing.md ikut diselaraskan untuk riwayat guard. |
| `4fa21ded` | `fix(customer): keep QRIS draft until proof upload or skip` — `Payment/Choose` QRIS proof-enabled menavigasi langsung ke `QrisUpload` tanpa POST `qris-init` dan order tetap Draft (`payment_method=null`); flag false tetap `qris-init` lalu `order.show`; `QrisUpload` Draft: back → `customer.payment.choose` (`Kembali ke pilihan pembayaran`), skip POST `qris-init` lalu `order.show`, upload POST `qris-proof` lalu `order.show`; non-draft back → `order.show` (`Kembali ke halaman pesanan`), skip tanpa POST; kontrol upload/skip/back nonaktif selama busy, reset saat error; tipe `QrisUploadOrder.status: OrderStatus`, `OrderStatus` memuat `draft`, label kasir `draft: 'Belum Dikonfirmasi'`; test `publicIdRoutes`. |
| `4d566515` | `fix(qris): defer order submission until proof or skip` — `CustomerPaymentController::showChoose()` hanya merender Draft dan mengalihkan seluruh non-draft ke `order.show`; `showQrisUpload()` merender Draft pemilik (tanpa redirect Draft→choose) serta Submitted/Pending belum diterima atau rejected, dan payload `order` menyertakan `status` string; `UploadQrisProofAction` Draft upload-and-submit atomik (`WHERE status=draft AND payment_method IS NULL`): Draft → Submitted, `payment_method=qris`, `qris_status=proof_submitted`, `payment_proof=path`, `rejection_note/qris_note=null`, `qris_resubmit_attempts=0`, `updated_at=now()` reset TTL, respons `{message, order_code, proof_url}`, file privat dihapus saat konflik/error; Submitted/Pending upload/resubmit lama tidak berubah (TTL preserved, max 3 attempts, accepted/terminal/non-QRIS 409); targeted QRIS/Owner 280/3044; memory suite 1697/20989 05:21.203. |
| `70b0f382` | `fix(customer): keep receipt navigation at bottom only` — menghapus blok top back `.receipt-page__top`/`.receipt-page__back` beserta CSS dan impor `Link`/`ChevronLeft`; navigasi pemilik hanya bottom `.receipt-page__actions`; matriks: awaiting primary (label final diganti di `1a26a4af`) + upload opsional QRIS; rejected proof-enabled primary Upload Ulang Bukti + secondary Kembali ke Riwayat; rejected flag off Kembali ke Riwayat; completed primary Pesan Lagi + secondary Kembali ke Riwayat; cancelled Kembali ke Riwayat; accepted pending/processing/unpaid/default Lihat Riwayat; publik tanpa aksi/back/polling; tests `Show.test`. |
| `026d60f2` | `test(playwright): cover QRIS defer-upload flow and bottom-only receipt nav` — `e2e-critical.spec.ts` menambah regresi draft-before-upload (arrival pertama `/pembayaran/qris` memastikan SQLite `status=draft`, `payment_method IS NULL`; back ke `/pembayaran` masih Draft; pilih QRIS lagi ke `/pembayaran/qris` masih Draft; upload lalu submit ke `/pesanan/{uuid}`) dan bottom-only receipt nav; `customer-menu-ux.spec.ts` disesuaikan; full Chromium 114/114 (8.9m, prior run). |
| `1a26a4af` | `fix(customer): label awaiting receipt action as Kembali ke Riwayat` — label primary awaiting-confirmation di `Receipt/Show` diselaraskan menjadi **Kembali ke Riwayat** (menggantikan label lama) dengan route/behavior sama; `Show.test.tsx`/`publicIdRoutes.test.tsx` diperbarui; label lama tidak tersisa di UI receipt; Vitest 333/32 74.24s; typecheck pass. |
| `67f3921a` | `test(playwright): align receipt awaiting action with Kembali ke Riwayat` — spec Playwright `e2e-critical.spec.ts` + `customer-menu-ux.spec.ts` mengharapkan/mengklik bottom primary **Kembali ke Riwayat**, membersihkan label lama dan asersi top-back; final full Chromium 114/114 7.7m, axe 0 critical/0 serious (32 visual; 29 moderate), console errors 0, CSS budget 20,540 B gzip, tidak ada baseline berubah (`public-receipt` 4/4 byte-identical), build manifest `Show-CiBElHJ6.js`, CSS `app-BpA7Ysuo.css`. |
| `af876b6e` | `fix(qris): clarify deferred flow and cover resubmit TTL` — corrected `docs/qris.md` skip branch/TTL rules and `docs/architecture/frontend.md` bottom label; added Submitted/Pending resubmit TTL preservation assertion in `QrisProofUploadTest` (11 tests / 78 assertions); updated Draft lifetime docblocks in `CustomerOrderPlacement`/`DraftOrderReaper`; Choose helper cue becomes `Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.` with matching JS test; `resources/js` behavior otherwise unchanged; public receipt/nav unchanged; full memory suite **1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped** (04:29.898, 230.50 MB) at `af876b6e`; full Vitest **333 tests / 32 files** 67.66s; Playwright last at `67f3921a`, no run after. |
| `a0849669` | `fix(customer): sync customer identity with server session` — frontend: `sessionStorage.minepos_customer` jadi cache/prefill saja; helper `customerSession.ts` (validasi phone 10–15 digit, write/clear cache, `hydrateFromServerCustomer`, `syncIdentityToServer` axios JSON POST ke `customer.identity.submit` dengan `Accept: application/json`, `withXSRFToken: true`, `withCredentials: true`, CSRF via cookie XSRF-TOKEN); `Identity` prefill cache bila table cocok, redirect/auto-sync server/cache valid, validasi phone 10–15 digit, submit JSON manual + busy/error; `CustomerLayout` hydrate server dan tidak clear cart bila server identity ada; `Menu/Index`/`Cart/Index` hydrate + sync cache-only; `CustomerCartPanel` prop `customer` opsional/fallback cache; `History/Index` cache-only POST sekali + `router.reload({only:['orders','filters','customer']})` tanpa loop; `Receipt/Show` tanpa client sync; tipe `CustomerIdentity` + `SharedProps.customer?`. |
| `490eea64` | `fix(customer): make server session canonical for identity` — `CustomerSession` menambah `DISCOUNT_KEY = 'customer_discount_access'`, `hasIdentity()`, `bindDiscountAccess(bool)`, `discountAccess(): ?bool` strict (unset null, eksplisit false preserved); `showIdentity` redirect ke `customer.menu` bila table resolved + identity; `submitIdentity` validasi `customer_name` required, `phone` required 10–15 digit, `has_discount_access` boolean opsional, table; JSON 200 `{"message":"Identitas tersimpan."}` untuk `expectsJson()` atau redirect browser; `HandleInertiaRequests` shared prop `customer` hanya route `customer.*` (tidak di `/pesanan/{order}` publik); `PlaceCustomerOrderAction` server name/phone selalu menimpa payload saat identity ada dan discount payload ditimpa hanya bila `discountAccess() !== null` (eksplisit false preserved); aturan fallback discount persis (identity ada + discount null → payload discount fallback dan di-bind; tanpa identity → payload identity/discount dipakai dan di-bind) disempurnakan di `5c924832`/`4c2486fd`; `CustomerOrderPlacement` bind effective; `history()` phone server + `rememberedOrderIds` fallback (`?phone=` diabaikan); `CustomerIdentitySessionTest` dkk; regresi old pending/cancelled orders muncul setelah JSON identity sync tanpa order baru; publik `missing('customer')`/`missing('order.phone')`; memory suite **1715/21207** 06:15.446, final file-DB **1715/21207** 06:19.664; Vitest 367/34 50.42s. |
| `4391f76e` | `test(customer): cover server-canonical session identity in Playwright` — seeds 7 spec Playwright memakai phone valid `081200000000`/`081234567890`; 2 regresi baru `e2e-critical.spec.ts`: (a) returning customer order tunai lama via kasir → fresh context `/pelanggan?meja=...` isi Identity phone sama → menu → Riwayat tampilkan order lama (1 kartu, nol POST `/api/pesanan*`, DB count tetap); (b) cache-only identity via `addInitScript` sessionStorage di `/pelanggan/riwayat` → JSON POST `pelanggan/identitas` + Inertia reload → order lama muncul, nol POST order, DB tetap; CSRF real-browser terverifikasi; targeted 2 passed 38.1s, targeted affected 100 passed 4.8m, full Chromium **116/116** 5.7m; axe 0 critical/0 serious (32 visual; 29 moderate); console errors 0; CSS 20,540 B gzip; tidak ada baseline berubah. |
| `5c924832` | `fix(customer): validate canonical identity phone in session` — `CustomerSession::isValidPhone(?string): bool` menegakkan `^[0-9]{10,15}$` setelah trim; `hasIdentity()` mensyaratkan nama + phone valid; `history()` memperlakukan phone sesi invalid sebagai `null` (remembered-order fallback tetap; `?phone=` diabaikan); sesi legacy nama + phone invalid dirender Identity (tanpa redirect loop) dan dapat diperbaiki lewat POST valid; shared `customer.has_identity=false`; `CustomerOrderController` + `CustomerIdentitySessionTest` (+13 test phone/invalid-session); targeted customer **69/741**; memory suite **1728/21345** 06:27.829, 232.50 MB. |
| `4c2486fd` | `fix(customer): guard cached identity table and phone validity` — frontend: `hasCachedTableMismatch(server, cached)` membandingkan `customer.table_code` server vs cache `tableCode` non-empty setelah trim; mismatch di Cart/History tidak POST/reload, clear cache+cart, redirect sekali `customer.entry` dengan meja server; `hasValidCustomerIdentity`/`hasServerCustomerIdentity` menolak cache invalid/corrupt/empty-phone serta prop `has_identity=true` + phone invalid; Cart redirect entry tanpa checkout, `CustomerCartPanel` mensyaratkan nama + phone valid sebelum checkout (redirect entry, tanpa POST order); `parseCustomerSession`/`hydrateFromServerCustomer`/`syncIdentityToServer` trim nilai; History cache valid sync path tetap; targeted Vitest 7 file/120 test, full Vitest **34 file/390 test** 58.87s, typecheck pass; PHPUnit file-DB clean rerun **1728/21345** 05:17.365 (232.50 MB); Playwright final rerun **116/116** 8.3m 0 flaky (run paralel pertama 115/116 timeout screenshot visual 5000ms byte-identical), targeted subset 9 passed, no spec/baseline changes. |

Historical local verification at `a19552f0`: PHPUnit **1614 tests / 18999
assertions / 0 failures / 0 errors / 19 skipped** in **12:44.708**; Vitest
**239 tests**; Playwright Chromium **105/105**; guards `check-tests`,
`check-docs`, `check-migrations`, and `turso/check-install` all exit **0**.

Previous local verification at `47cc7266` (historical): PHPUnit **1663 tests /
20025 assertions / 0 failures / 0 errors / 6 skipped** in **06:26.618** (PHP
8.4.27 on Debian, memory 228.50 MB; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **297 tests / 32 files** (measured 2026-12-15);
guards `check-tests`, `check-docs` (60 active docs, 371 links, 0 broken),
`check-migrations` (29 migrations = 23 baseline + 6 additive), and
`turso/check-install` all exit **0**.

Previous local verification at `1af814f9` (historical): PHPUnit **1667 tests /
20069 assertions / 0 failures / 0 errors / 6 skipped** in **04:21.285** (PHP
8.4.27 on Debian, memory 230.50 MB; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **299 tests / 32 files** (measured 2026-12-15);
guards `check-tests`, `check-docs` (60 active docs, 371 links, 0 broken),
`check-migrations` (29 migrations = 23 baseline + 6 additive), and
`turso/check-install` all exit **0**. Playwright Chromium at `d09e9103`
(historical): **107 passed / 0 failed / 0 skipped** (~300 s / 5.0m), axe **0
critical / 0 serious** across 32 visual scenarios, CSS budget **20,776 B gzip**;
4 baselines refreshed: `customer-cart-{360,768,1024,1440}.png`; e2e-critical
8/8. Historical Playwright counts remain **105/105** at `a19552f0` and
**107/107** at `201e01ed`.

Latest local verification at `4c2486fd` (2026-12-31): PHPUnit **1728 tests /
21345 assertions / 0 failures / 0 errors / 6 skipped**; memory at `4c2486fd`
**06:27.829** (387,829 s), final file-DB clean rerun alone at `4c2486fd`
**05:17.365** (317,365 s) (run paralel sempat transient `AndroidBootstrapTest`
500 yang tidak terulang di isolasi/clean rerun), memory **232.50 MB** (PHP
8.4.27 on Debian; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted customer **69 tests / 741 assertions** OK, 13 new
phone/invalid-session tests; customer session low fixes: `isValidPhone`
enforces `^[0-9]{10,15}$` after trim, `hasIdentity()` requires name + valid
phone, invalid legacy session renders Identity (no redirect loop) and can be
repaired via valid POST, history treats invalid phone as null
(`rememberedOrderIds` fallback remains; `?phone=` ignored), shared
`customer.has_identity=false` for invalid phone; frontend
`hasCachedTableMismatch` clears cache+cart and redirects once to
`customer.entry` with server table on mismatch (no POST/reload), invalid/
corrupt/empty-phone cache rejected (Cart redirects entry and does not checkout;
`CustomerCartPanel` requires valid name + phone before checkout; History uses
`hasServerCustomerIdentity`), helpers trim values and send trimmed phone;
exact checkout fallback rule documented in active docs (identity present →
server name/phone always; payload discount overridden only when
`discountAccess() !== null`; identity present + discount null → payload
discount fallback and bound; no identity → payload identity/discount used and
bound). Guards at `4c2486fd`: `check-tests` OK, `check-migrations` OK
(29 = 23+6, 0 data-writing/legacy), `check-docs` pre-docs-sync OK 60 active
docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive
keys, 0 undocumented, 113 security env keys checked; `turso/check-install`
exit 0; docs sync 2026-12-31 di `4c2486fd`: `check-docs` 60 active docs, 374
links, 0 broken, 453 inline paths; 105 template keys, 9 sensitive
keys, 0 undocumented, 113 security env keys checked; Vitest **390 tests / 34
files** (latest `4c2486fd`, 58.87s; parallel final run 81.08s historical;
typecheck pass; previous 367/34 at `490eea64` 50.42s historical, 333/32 at
`af876b6e` 67.66s historical) dan Playwright Chromium **116 passed / 0 failed
/ 0 skipped** at `4c2486fd` (8.3m final rerun clean; run paralel pertama
115/116 timeout screenshot visual 5000ms baseline byte-identical; targeted
subset 9 passed; no spec/baseline changes; 2 regresi identity server-canonical;
axe 0 critical / 0 serious across 32 visual scenarios (29 moderate); console
errors empty; CSS budget 20,540 B gzip; Filament excluded 71,340 B gzip; build
succeeded). Evidence `.omo/evidence/ux/customer-session-lowfix/phpunit-memory.log`,
`.omo/evidence/ux/customer-session-lowfix/summary.md`,
`.omo/evidence/final-suite-customer-session-lows-rerun/`,
`.omo/evidence/ux/playwright-customer-session-lowfix/` (operator-local,
gitignored).

Previous local verification at `4391f76e` (2026-12-31, historical): PHPUnit **1715 tests /
21207 assertions / 0 failures / 0 errors / 6 skipped**; memory at `490eea64`
**06:15.446** (375,446 s), final file-DB at `490eea64` **06:19.664** (379,664
s) berjalan saat spec Playwright uncommitted (backend unchanged), memory
**230.50 MB** (PHP 8.4.27 on Debian; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted identity suite **48 tests / 404 assertions**,
targeted customer/order/payment/receipt **263 tests / 2815 assertions** OK;
canonical customer session identity: server Laravel session kanonik
(`CustomerSession` name/phone, `customer_discount_access`, table),
`sessionStorage.minepos_customer` cache/prefill only, phone 10–15 digit,
shared prop `customer` hanya route `customer.*` (publik `/pesanan/{order}`
tanpa `customer`/phone), `POST /pelanggan/identitas` JSON 200/redirect,
`GET /pelanggan?meja=` redirect bila identity+table, checkout server override
nama/phone/discount (eksplisit false preserved; exact fallback discount rule
disempurnakan di `5c924832`/`4c2486fd`), history phone + `rememberedOrderIds`
fallback (`?phone=` diabaikan),
Identity/Menu/Cart/History hydrate/sync cache-only + `router.reload` History;
QRIS deferred-flow review fixes serta QRIS deferred submit dan receipt
bottom-only dipertahankan; guards at `490eea64`: `check-tests` OK,
`check-migrations` OK (29 = 23+6, 0 data-writing/legacy), `check-docs` OK 60
active docs, 374 links, 0 broken, 455 inline paths; 105 template keys, 9
sensitive keys, 0 undocumented, 113 security env keys checked;
`turso/check-install` exit 0; docs sync 2026-12-31 di `4391f76e`: `check-docs`
60 active docs, 374 links, 0 broken, 453 inline paths; 105 template keys, 9
sensitive keys, 0 undocumented, 113 security env keys checked; Vitest **367
tests / 34 files** (previous `490eea64`, 50.42s;
frontend lane prior run 58.39s historical/parallel; previous 333/32 at
`af876b6e` 67.66s historical; full at `70b0f382` parallel lane 88.74s
historical/parallel; typecheck pass) dan Playwright Chromium **116 passed / 0
failed / 0 skipped** at `4391f76e` (5.7m; 2 regresi identity server-canonical;
7 spec berubah; tidak ada baseline berubah `visual diff` kosong; axe 0
critical / 0 serious across 32 visual scenarios (29 moderate); console errors
empty; CSS budget 20,540 B gzip; Filament excluded 71,340 B gzip). Evidence
`.omo/evidence/ux/customer-session-backend/phpunit-memory.log`,
`.omo/evidence/final-suite-customer-session/`,
`.omo/evidence/ux/playwright-customer-session/` (operator-local, gitignored).

Previous local final verification at `af876b6e` (2026-12-31, historical):
PHPUnit **1697 tests / 20990 assertions / 0 failures / 0 errors / 6 skipped**;
memory at `af876b6e` **04:29.898** (269,898 s), memory **230.50 MB** (PHP
8.4.27 on Debian; file-DB last measured at `70b0f382` **12:02.052**, 1697/20989,
historical/previous, not re-run after `af876b6e`; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted `QrisProofUploadTest` **11 tests / 78
assertions** OK; QRIS deferred-flow review fixes: `docs/qris.md` skip
branch/TTL rules clarified (Draft upload atomic resets TTL via `updated_at =
now()`; Submitted/Pending upload/resubmit preserves `updated_at`/TTL, max 3
attempts; accepted/terminal/non-QRIS 409), `docs/architecture/frontend.md`
bottom label fixed, Draft lifespan docblocks in
`CustomerOrderPlacement`/`DraftOrderReaper` qualified, Choose helper cue
`Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.`
with matching JS test; public receipt/nav unchanged; `042de1b3` coverage config
`DEMO_PASSWORD=""` force; guards at `af876b6e`: `check-tests`/`check-migrations`
OK, `check-docs` 60 active docs, 374 links, 0 broken, 450 inline paths; 105
template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked;
`turso/check-install` prior exit 0; docs sync 2026-12-31 di `af876b6e`:
`check-docs` 60 active docs, 374 links, 0 broken, 455 inline paths; 105
template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked;
Vitest **333 tests / 32 files** (latest `af876b6e`, 67.66s; previous 74.24s at
`1a26a4af` historical; full at `70b0f382` parallel lane 88.74s
historical/parallel; typecheck pass) dan Playwright Chromium **114 passed / 0
failed / 0 skipped** at `67f3921a` (last measured; 7.7m; regresi QRIS
draft-before-upload/back ke Choose, bottom-only receipt nav, **Kembali ke
Riwayat**; spec berubah `e2e-critical.spec.ts` + `customer-menu-ux.spec.ts`;
tidak ada baseline berubah `public-receipt` 4/4 byte-identical; axe 0 critical
/ 0 serious across 32 visual scenarios (29 moderate); console errors empty; CSS
budget 20,540 B gzip; Filament excluded 71,340 B gzip; build manifest
`Show-CiBElHJ6.js`, CSS `app-BpA7Ysuo.css`). Evidence
`.omo/evidence/ux/qris-defer-lowfix/phpunit-memory.log`, `vitest.log`,
`summary.md`, and `.omo/evidence/ux/playwright-qris-defer/` (operator-local,
gitignored).

Previous local final verification at `67f3921a` (2026-12-31, historical):
PHPUnit **1697 tests / 20989 assertions / 0 failures / 0 errors / 6 skipped**;
memory at `4d566515` **05:21.203** (321,203 s), final file-DB at `70b0f382`
**12:02.052** (722,052 s) paralel dengan Playwright, memory **230.50 MB** (PHP
8.4.27 on Debian; commit setelahnya JS/spec/docs only; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted QRIS/Owner **280 tests / 3044 assertions** OK;
`042de1b3` menambah `DEMO_PASSWORD=""` force di `phpunit.coverage.xml`
(test-only); QRIS deferred submit (Option A) mencakup `showChoose` Draft-only,
`showQrisUpload` Draft pemilik + status payload, upload Draft atomik
`Draft → Submitted` dengan TTL reset, skip `qris-init`, konflik 409; receipt
navigation bottom-only tanpa `.receipt-page__top`/`.receipt-page__back`, primary
awaiting **Kembali ke Riwayat**, secondary **Kembali ke Riwayat** pada
rejected/completed; demo seed behavior unchanged (`password`
kecuali `DEMO_PASSWORD`, local/testing-only, `ProductionSeeder` wajib
`MINE_OWNER_PASSWORD`); guards pre-docs-sync di `70b0f382` exit **0**:
`check-docs` 60 active docs, 374 links, 0 broken, 454 inline paths; 105
template keys, 9 sensitive keys, 0 undocumented, 113 security env keys checked;
`check-migrations` 29 migrations = 23 baseline + 6 additive, 0 data-writing, 0
legacy names; docs sync 2026-12-31 di `67f3921a`: `check-docs` 60 active docs,
374 links, 0 broken, 450 inline paths; 105 template keys, 9 sensitive keys, 0
undocumented, 113 security env keys checked; Vitest **333 tests / 32 files**
(latest `1a26a4af`, 74.24s; full at `70b0f382` parallel lane 88.74s
historical/parallel; typecheck pass) dan Playwright Chromium **114 passed / 0
failed / 0 skipped** at `67f3921a` (7.7m; regresi QRIS draft-before-upload/back
ke Choose, bottom-only receipt nav, **Kembali ke Riwayat**; spec berubah
`e2e-critical.spec.ts` + `customer-menu-ux.spec.ts`; tidak ada baseline
berubah `public-receipt` 4/4 byte-identical; axe 0 critical / 0 serious across
32 visual scenarios (29 moderate); console errors empty; CSS budget 20,540 B
gzip; Filament excluded 71,340 B gzip; build manifest `Show-CiBElHJ6.js`, CSS
`app-BpA7Ysuo.css`). Evidence
`.omo/evidence/ux/qris-defer-submit-backend/phpunit-memory.log`,
`.omo/evidence/final-suite-qris-defer/phpunit.out`, `junit.xml`,
`.omo/evidence/ux/playwright-qris-defer/summary.md`,
`full-chromium-final.log`, `.omo/evidence/ux/docs-qris-defer/summary.md`
(operator-local, gitignored).

Previous local final verification at `3dad9df7` (2026-12-31, historical):
PHPUnit **1690 tests / 20832 assertions / 0 failures / 0 errors / 6 skipped**;
memory at `3dad9df7` **04:44.708** (284,708 s), memory **230.50 MB** (PHP
8.4.27 on Debian; file-DB not re-run after `3dad9df7`; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted seeding PHPUnit **20 tests / 346 assertions / 0
failures / 0 errors / 0 skipped** (3 consecutive runs; external env leak check
`DEMO_PASSWORD=External-Leak-Pass` passed 5/128), `SecretsEnvMatrixTest` **8
tests / 2284 assertions** OK; `SeedCorrectnessTest` sets/clears `DEMO_PASSWORD`
across `$_SERVER`/`$_ENV`/`putenv`, all phpunit xml variants force empty
`DEMO_PASSWORD`, standalone `DemoCafeSeeder` fallback tests cover default
constant + override with source guard no `Str::password`, `.env.example` adds
`DEMO_PASSWORD=` local/testing-only (empty = constant `password`), and
`docs/security/secrets.md` records `DEMO_PASSWORD` with `Last verified:
2026-12-31`; demo seed (`migrate:fresh --seed`, local/testing only) gives all 4
demo accounts the constant password `password` unless `DEMO_PASSWORD` is set,
and `ProductionSeeder` still requires explicit `MINE_OWNER_PASSWORD` and refuses
the default; UserSeeder/DemoCafeSeeder/ProductionSeeder behavior unchanged from
`54499965`; preview DB unchanged (orders 1215, 4 users, all login `password`);
guards `check-tests` exit **0**, `check-docs` exit **0** (60 active docs, 374
links, 0 broken, 454 inline paths after docs sync; 105 template keys, 9
sensitive keys, 0 undocumented, 113 security env keys checked),
`check-migrations` (29 migrations = 23 baseline + 6 additive, 0 data-writing, 0
legacy names) and `turso/check-install` exit **0**; Vitest **328 tests / 32
files** and Playwright Chromium **114 passed / 0 failed / 0 skipped** were last
measured before the seeder-only and PHP/test/docs-only commits (Vitest at
`452ba01e`, 53.21s; Playwright at `987b0b7b`, 366.19 s / 6.1m; no JS/CSS
changes in `54499965` or `3dad9df7`). Evidence
`.omo/evidence/ux/demo-password-constant/phpunit-memory-lows.log` and
`.omo/evidence/ux/demo-password-constant/summary.md` (operator-local,
gitignored).

Previous local final verification at `54499965` (2026-12-31, historical):
PHPUnit **1688 tests / 20784 assertions / 0 failures / 0 errors / 6 skipped**;
memory at `54499965` **04:20.540** (260,540 s), memory **230.50 MB** (PHP
8.4.27 on Debian; file-DB not re-run after `54499965`; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); targeted seeding PHPUnit **18 tests / 314 assertions / 0
failures / 0 errors / 0 skipped**; guards `check-tests`, `check-docs` (60
active docs, 374 links, 0 broken, 452 inline paths after docs sync),
`check-migrations`, and `turso/check-install` exit **0**; Vitest and Playwright
last measured before this commit (unchanged). Evidence
`.omo/evidence/ux/demo-password-constant/phpunit-memory.log` and `summary.md`
(operator-local, gitignored).

Previous local final verification at `c92ff373` / `987b0b7b` (2026-12-17,
historical): PHPUnit **1686 tests / 20724 assertions / 0 failures / 0 errors /
6 skipped**; memory at `c92ff373` **05:47.382**, file-DB at `c92ff373`
**07:28.716** (diukur saat CSS-only `452ba01e` mendarat di tengah run;
Vitest/typecheck di `452ba01e`; PHP 8.4.27 on Debian, memory 228.50 MB; all 6
skips are `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **328 tests / 32 files** pass (53.21s), `npm run
typecheck` pass, eslint/stylelint/prettier pass per lane (pre-existing
ignored-file warnings only), React `preserveScroll` stderr warning
pre-existing/non-failing; guards `check-tests`, `check-docs` (60 active docs,
374 links, 0 broken, 448 inline paths post-docs-sync; 439 inline paths
pre-docs-sync at `987b0b7b`), `check-migrations` (29 migrations = 23
baseline + 6 additive, 0 data-writing, 0 legacy names), and
`turso/check-install` all exit **0**; Playwright Chromium **114 passed / 0
failed / 0 skipped** at `987b0b7b` (366.19 s / 6.1m), e2e-critical 8/8, spec
`customer-menu-ux.spec.ts` +11 lines, baseline changed exactly 1
(`customer-cart-360.png`), axe **0 critical / 0 serious** across 32 visual
scenarios, console errors empty, CSS budget **20,602 B gzip** (20.12 KB / 120
KB total; 20.12 KB / 60 KB per route), Filament theme excluded **71,340 B gzip**
(69.67 KB). Review-fix round (1 Medium QRIS kill-switch + 9 Low) addressed in
`a71cceb6`..`987b0b7b`; no release claim. Evidence
`.omo/evidence/final-suite-uuid-fixes/`,
`.omo/evidence/ux/review-fix-backend/summary.md`,
`.omo/evidence/ux/review-fix-frontend/summary.md`,
`.omo/evidence/ux/playwright-review-fixes/`, and
`.omo/evidence/ux/docs-review-fixes/summary.md` (operator-local, gitignored).

Previous local final verification at `757de2e4` / `4f782c77` (2026-12-17,
historical): PHPUnit **1684 tests / 20642 assertions / 0 failures / 0 errors /
6 skipped**; file-DB at `757de2e4` **05:35.029** (PHP 8.4.27 on Debian, memory
230.50 MB), full memory suite at `4f782c77` ±**05:03** (same counts; all 6
skips are `Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **323 tests / 32 files** pass (44.37s), `npm run
typecheck` pass, React `preserveScroll` stderr warning pre-existing/non-failing;
guards `check-tests`, `check-docs` (60 active docs, 374 links, 0 broken),
`check-migrations` (29 migrations = 23 baseline + 6 additive, 0 data-writing, 0
legacy names), and `turso/check-install` all exit **0**; Playwright Chromium
**114 passed / 0 failed / 0 skipped** (340 s / 5.6m), 8 baselines refreshed,
axe **0 critical / 0 serious** across 32 visual scenarios, CSS budget **20,601
B gzip** (20.12 KB / 120 KB total; 20.12 KB / 60 KB per route); e2e-critical
8/8 (QRIS-first → upload page → unified page → Kembali ke Riwayat → history server filters;
Detail link same-tab). Evidence `.omo/evidence/final-suite-uuid/`,
`.omo/evidence/ux/uuid-unify-backend/summary.md`,
`.omo/evidence/ux/uuid-unify-frontend/summary.md`, and
`.omo/evidence/ux/playwright-final-unify/` (operator-local, gitignored).

Previous local final verification at `0afef8de` (2026-12-17, historical):
PHPUnit **1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped**
in **06:16.911** (PHP 8.4.27 on Debian, memory 228.50 MB; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **317 tests / 33 files** pass, `npm run typecheck`
pass, React `preserveScroll` stderr warning pre-existing/non-failing; guards
`check-tests`, `check-docs` (60 active docs, 371 links, 0 broken),
`check-migrations` (29 migrations = 23 baseline + 6 additive), and
`turso/check-install` all exit **0**; Playwright Chromium **114 passed / 0
failed / 0 skipped** (415 s / 6.9m), no spec or baseline changes, axe **0
critical / 0 serious** across 32 visual scenarios, CSS budget **20,544 B gzip**
(20.06 KB / 120 KB total; 20.06 KB / 60 KB per route); e2e-critical unified
QRIS/payment flow passed (including disabled-during-navigation guard). Evidence
`.omo/evidence/final-suite-batch2-low/` and
`.omo/evidence/ux/playwright-batch2-final/` (operator-local, gitignored).

Previous local final verification at `6819403b` (2026-12-17, historical):
PHPUnit **1674 tests / 20148 assertions / 0 failures / 0 errors / 6 skipped**
in **10:08.255** (PHP 8.4.27 on Debian, memory 230.50 MB; all 6 skips are
`Tests\Feature\Concurrency\CodeGenerationRaceTest` opt-in
`RUN_RACE_TESTS=1`); Vitest **313 tests / 33 files** pass, `npm run typecheck`
pass, React `preserveScroll` stderr warning pre-existing/non-failing; guards
`check-tests`, `check-docs` (60 active docs, 371 links, 0 broken),
`check-migrations` (29 migrations = 23 baseline + 6 additive), and
`turso/check-install` all exit **0**; Playwright Chromium **114 passed / 0
failed / 0 skipped** (~490 s / 8.1m), axe **0 critical / 0 serious** across 32
visual scenarios, CSS budget **20,573 B gzip** (20.09 KB / 120 KB total; 20.09
KB / 60 KB per route); 8 baselines refreshed (`customer-cart-{360,768,1024,1440}.png`
and `public-receipt-{360,768,1024,1440}.png`); e2e-critical adapted to unified
QRIS status flow. Evidence `.omo/evidence/final-suite-batch2/` and
`.omo/evidence/ux/playwright-batch2/` (operator-local, gitignored).

Seeder audit: **0 High / 1 Medium** remaining (M11, factory-only), and the demo
seeder runs through the application use cases. Demo seeders (`DatabaseSeeder`,
`DemoCafeSeeder`, `UserSeeder`) are local/testing-only and give the 4 demo
accounts the constant password `password` unless `DEMO_PASSWORD` is set;
`ProductionSeeder` still requires explicit `MINE_OWNER_PASSWORD` and refuses the
default. `3dad9df7` adds env-isolation/fallback coverage for `DEMO_PASSWORD`
across `$_SERVER`/`$_ENV`/`putenv`, force-empty `DEMO_PASSWORD` in all phpunit
xml variants, standalone `DemoCafeSeeder` fallback coverage, and `.env.example`
documentation (`DEMO_PASSWORD=` empty = constant `password`, local/testing
only); `042de1b3` adds `DEMO_PASSWORD=""` force di `phpunit.coverage.xml`
(test-only). These results are local evidence only, not release approval, and do not
change the gate table: G5, G6, G7, G8 remain **WAIVED**, and no release is
claimed.
