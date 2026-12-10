# Release Acceptance Record — MinePOS SQLite Modernization

> **Status: ACCEPTANCE RECORD ONLY — NOT A RELEASE APPROVAL.** This document
> records the measured evidence, explicit waivers, and open risks for the
> `vps`, `vercel`, and `android` profiles. The owner signature block in §7 is
> intentionally blank. No name, date, or decision is pre-filled, and no release
> is claimed until the owner signs.

| Item | Value |
|---|---|
| Record date | 2026-12-10 |
| Branch | `modernization/integration` |
| Plan | [`docs/plan/minepos-sqlite-modernization.md`](plan/minepos-sqlite-modernization.md) — 121 tasks |
| Profiles in scope | Three: `vps`, `vercel`, `android` |
| Overall verdict | **NOT RELEASED — owner decision pending** |
| Gates with FAIL | **0** |
| Explicit waivers | **6** (§4) |
| Open risks | **6** (§5) |

## 0. How to read the verdicts

- **PASS** — the criterion is met and the evidence exists in this repository.
- **WAIVED** — the criterion is not met or not executed, and is explicitly
  accepted with a reason and a closure condition. A waiver does not convert a
  failed criterion into a PASS.
- **FAIL** — the criterion is not met and no waiver exists; this blocks release.
- The numbers in this record are measured values from the cited evidence. They
  are not rounded up, and unmeasured scenarios are marked as such.

## 1. Gate table

| Gate | Criterion | Evidence | Verdict |
|---|---|---|---|
| G0 Baseline & contracts | Branch, profile/DB contracts, lock map, and the 121-task plan are frozen | P0-01..P0-08; plan §15 | **PASS** |
| G1 DB & driver | SQLite/libSQL driver; transaction state recovery; 2-worker gate 3/3; fault injection 3/3; no client request timeout, mitigated by process supervision | P1-10; P6-02b..P6-02e; P6-06b | **PASS** |
| G2 Schema & migrations | 29 migrations applied = 23 create-only + 6 additive; 0 data-writing migrations; `check-migrations` exit 0 | P2-09; P10-01 | **PASS** |
| G3 Profiles & capability | Three profiles and 13 capability keys; Android cuts return 404; vps snapshot page returns 404; route gates tested | P3-01..P3-12; P10-02b | **PASS** |
| G4 Storage & mining | Payload v2 data-only contract; 22 mining widgets render; synchronous mining; streamed exports; no chart files | P4-01..P4-13; P6-10; P6-12; P6-15 | **PASS** (P6-04 live object storage waived, see waiver 1 in §4) |
| G5 VPS | Compose app + worker + scheduler healthy; TLS; backup/restore drill with row counts + integrity checks; rollback image | P5-01..P5-09; [`docs/deployment/vps.md`](deployment/vps.md) | **WAIVED** — no server provisioned; live TLS/deploy/restore never executed (`UNVERIFIED LIVE`) |
| G6 Vercel | Pro daemons, object storage, PITR/branch restore, rollback; Hobby smoke has Turso persistence, exports, synchronous mining, 200 login/admin | P6-07; P6-08; P6-10; P6-12; P6-15 | **WAIVED** — smoke deployment PASS; production use not approved (Hobby non-commercial, no object storage, single Turso region, no failover) |
| G7 Android | Signed release APK, PHP 8.4.28 artifact, 16 KB alignment verified on the installed artifact, performance gate, cut list 404, no-login risk sign-off | P7-05; P7-08; P7-09b | **WAIVED** — measured release PASS; kiosk/DPC, production keystore, and tested lost-device procedure missing; several scale scenarios not measured; testing only |
| G8 Final acceptance | Owner name, date, and go/no-go decision | This record, §7 | **WAIVED** — signature block blank; owner signs |
| G9 Quality audit | P11-01..P11-07 complete; architecture tests; full suite; coverage gate; docs guard; final ADR/docs | A1; A2b..A2e; A3; A4; A5a; A5b; A6; A6b; A7; P10-01; P10-02; P6-14 | **PASS** |

## 2. Release profile readiness

| Profile | Verdict | Basis |
|---|---|---|
| `vps` | **WAIVED — `UNVERIFIED LIVE`** | Runbooks and scripts exist, but no host was provisioned; deploy, TLS, backup/restore, and rollback have never been executed live. |
| `vercel` | **WAIVED — Hobby smoke only** | Live smoke proves Turso persistence, streamed exports, synchronous mining, and 200 login/admin. Production criteria (Pro plan, object storage, failover, PITR drill) are not met. |
| `android` | **WAIVED — testing only** | Signed release APK and device gate measured. Kiosk/DPC, production keystore, and a tested lost-device procedure are not in place. |

## 3. Measured release evidence

### 3.1 Tests and quality

| Check | Result |
|---|---|
| PHP 8.5.12 full suite (final) | **1504 tests / 17773 assertions / 0 failures / 0 errors / 19 skipped**, **9:08.853** |
| PHP 8.4.28 matrix | **1495 tests / 17970 assertions / 0 failures / 6 skipped**; the 13 skipped on host 8.5 are sodium-dependent tests that run on 8.4.28 because the host 8.5 lacks `ext-sodium` |
| Vitest | **231 tests** passed; lines **79.83%**; design-system lines **100%** |
| Playwright Chromium | **97/97** passed |
| E2E critical flows | **8/8**: valid login, invalid login, cash order, QRIS accept, pay-later partial payment, XLSX export, datamining resource index (vps), snapshot-page 404 on vps |
| Guards | `tools/check-tests.sh`, `tools/check-docs.sh`, `tools/check-migrations.sh`, `tools/turso/check-install.sh` all exit **0** |
| Migrations | **29** applied = 23 create-only + 6 additive; **0** data-writing migrations |

The final 1504-test suite is from P6-14 at `d9ad5caa`. The PHP 8.4.28 matrix row
is from P10-01 at `b7bb07b9` (1495 tests; nine mining tests were added after that
matrix commit). Both runs report 0 failures and 0 errors.

### 3.2 Vercel (Hobby smoke)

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

### 3.3 Android (SM-T225, Android 14 / SDK 34)

| Item | Measurement |
|---|---|
| Artifact | signed release APK **222 MB**; `minSdk 33`; `arm64-v8a` |
| 16 KB page size | aligned and verified on the **installed** artifact |
| Cold starts | **10/10**; median **562 ms**; first content **~2.0 s** |
| Memory (PSS) | **191 MB** after dashboard; **237 MB** after the heaviest admin table |
| ANR | **0** |
| Cut list | verified **404** on the device |
| Risk acceptance | 12 risks **R-01..R-12** accepted through **S-01..S-13**, valid until **2027-06-09** |

### 3.4 Load

| Check | Measurement |
|---|---|
| Vercel read load (771 reads, 0% errors) | p50 **177 ms** / p95 **559 ms** / p99 **5.05 s** |
| Local 100-order burst | **100/100** orders; 0 errors; no `SQLITE_BUSY`; local server is single-process, ≈**5 s/order**, serialized |

### 3.5 VPS

| Item | Status |
|---|---|
| Runbooks and scripts | exist under `docs/deployment/` and `scripts/` |
| Live TLS / deploy / restore | never executed — **`UNVERIFIED LIVE`** |

## 4. Waivers

Each waiver records the reason and the condition that would close it. Waivers
1–5 have no expiry date in this record; the owner must set one when signing.
Waiver 6 is bounded by the Android risk acceptance expiry of **2027-06-09**.

| # | Waiver | Reason | What would close it |
|---|---|---|---|
| 1 | **P6-04** — R2/S3 object storage for exports | **Superseded.** Exports stream synchronously to `php://output` and store nothing; the audit row is `path=null` and no export file exists. | If a persisted export or object-storage path is reintroduced, run P6-04: upload `media`/`private`/`exports`, verify signed downloads, redeploy persistence, no local file, and no chart bucket. |
| 2 | **P6-05** — Vercel worker daemon | **Superseded.** Exports and mining are synchronous; no queue path remains that Vercel needs. | If any queued job path is reintroduced (export, mining, notification), deploy and verify a worker daemon or external worker; check `jobs`/`failed_jobs` and the `DATAMINING_URL` binding. |
| 3 | **P6-06** — Vercel scheduler daemon | **Replaced** by opportunistic expired-reservation release: one idempotent conditional `UPDATE` per row, 60 s throttle, invoked from cashier/customer request paths. | If scheduled jobs beyond expired reservations are required on Vercel, implement and verify a scheduler or external cron, including `schedule:list` and evidence. |
| 4 | **VPS live** — TLS, deploy, restore | No server was provisioned; runbooks and scripts exist but were never exercised live. | Provision a host; execute deploy, TLS, backup/restore drill (row counts + `PRAGMA integrity_check` + `PRAGMA foreign_key_check`), and rollback; record evidence and remove `UNVERIFIED LIVE`. |
| 5 | **Vercel production use** | Hobby is **non-commercial**; commercial use requires Pro. Also: no queue worker (not needed), ephemeral filesystem (image uploads are lost), single Turso region, no failover. | Pro plan; object storage or explicit written acceptance that uploads are lost; multi-region/failover and PITR restore drill; pinned ingress; monitoring; re-run cold-start and load evidence on the production plan. |
| 6 | **Android release** | Kiosk/DPC, a production keystore, and a tested lost-device procedure are **not in place**; the app is **testing only**. | Meet and verify the three blocking preconditions in [`docs/security/risk-acceptance-android.md`](security/risk-acceptance-android.md): OS lock + kiosk/DPC; production keystore + secret manager + `versionCode` policy; tested remote wipe or explicit written data-breach acceptance. Then re-run the device gate and re-sign. |

## 5. Open risks

| # | Risk | Measurement / impact | Mitigation / owner |
|---|---|---|---|
| RK-01 | **Turso `TRANSACTION_TIMEOUT`** | A write transaction held **>~5 s** under contention is force-rolled back by Turso. `PRAGMA busy_timeout` is unsupported over Hrana, so a client busy timeout cannot bound a server-side transaction. Measured: a competing `BEGIN IMMEDIATE` blocked **4.5–4.9 s** and the holder was force-rolled back at ~5 s. | Keep write transactions short; retry on a fresh connection; supervise the process because there is no client request timeout. Owner: DB Engineer. |
| RK-02 | **WAN tail latency** | Read p99 is **5.05 s** (P10-03: 771 reads, 0% errors; p50 177 ms / p95 559 ms). An earlier Turso run observed p99 **11.49 s** (P6-06: 100 sequential `SELECT 1` over TLS). | Monitor tail latency; keep compute and Turso regions close; do not claim a tail-latency SLA. Owner: DevOps. |
| RK-03 | **FFI teardown segfault** | Observed intermittently after successful output (exit 139 after JSON/OK was written). Mitigated by explicit statement teardown, but still a risk. | Unset statements explicitly before connection teardown; treat exit 139 after flushed output as a teardown defect, verify the output separately, and rerun. Owner: DB Engineer. |
| RK-04 | **Local order creation ≈5 s/order** | 100/100 orders succeeded in **10m45.3s** on a single-process harness (≈**5 s/order**, 9.3 orders/min, serialized). Not re-measured under FrankenPHP. | Measure order creation under FrankenPHP on the real VPS before café use; keep transactions short and re-run the k6 burst on the host. Owner: DevOps + Backend. |
| RK-05 | **Owner admin password rotated during smoke testing** | The value is stored **outside the repository** at `C:\Users\nioha\AppData\Local\Temp\opencode\p610-owner-pass.txt`; it is not in any committed file. | Move the credential into the owner's secret manager and rotate it before production. Owner: Security + DevOps. |
| RK-06 | **Smoke orders in the Turso database** | Three smoke orders **`P615-SMOKE-01..03`** exist in the Turso database. P6-15 `db-final.json` counts **5 orders total**, which also includes the earlier P6-07/P6-08 smoke orders `ORD-091226-0001..0002`. | Delete the smoke orders or explicitly retain them with an owner decision; do not treat the live database as clean production data. Owner: Backend + DevOps. |

## 6. What would make this production-ready

### 6.1 `vps`

- Provision a host per the plan (minimum 2 vCPU / 4 GB / 40 GB SSD; recommended
  4 vCPU / 8 GB / 80 GB NVMe; Ubuntu 24.04; Docker).
- Execute [`docs/deployment/vps.md`](deployment/vps.md): deploy app + worker +
  scheduler, terminate TLS, and prove health checks.
- Run the backup/restore drill with row counts plus `PRAGMA integrity_check` and
  `PRAGMA foreign_key_check`; verify the rollback image.
- Re-measure order creation under FrankenPHP and run the k6 order burst on the
  real host; confirm p95 targets and zero `SQLITE_BUSY`.
- Run the full acceptance matrix against the live VPS and record the evidence;
  change the status from `UNVERIFIED LIVE`.
- Pin proxy/ingress settings, enable monitoring and alerts, and set backup
  retention/offsite policy.

### 6.2 `vercel`

- Move to a paid Pro plan; Hobby is non-commercial.
- Decide object storage: add S3/R2 for image uploads (and any persisted export
  path), or obtain explicit written acceptance that uploads are lost on
  scale-to-zero/redeploy.
- Add failover and recovery: multi-region Turso or a documented restore path;
  run a PITR/branch restore drill.
- Measure and pin the ingress CIDR/proxy configuration so per-client IP rate
  limits work.
- Keep write transactions under ~5 s and add retry/backpressure for
  `TRANSACTION_TIMEOUT`; test authenticated write load, not only reads.
- If any queue path returns, run P6-05. If scheduled jobs beyond expired
  reservations are needed, run P6-06.
- Clean smoke data (`P615-SMOKE-01..03` and the earlier orders) and move the
  owner password into a secret manager.
- Re-run cold-start and load tests on Pro with production data volume.

### 6.3 `android`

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

## 7. Owner signature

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

## 8. Evidence index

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
| Final 1504-test PHP suite | `.omo/evidence/P6-14/summary.md` |
| Android release performance gate | `.omo/evidence/P7-05/summary.md` |
| Android install/upgrade/16 KB/stability | `.omo/evidence/P7-08/summary.md` |
| Android risk acceptance | [`docs/security/risk-acceptance-android.md`](security/risk-acceptance-android.md) |
| Phase 11 architecture/test audit | `.omo/evidence/A1/` through `.omo/evidence/A7/` |

## 9. Not claimed

- This document is **not** a release approval; the owner signs.
- `vps` is **not** live-verified; it remains `UNVERIFIED LIVE`.
- `vercel` is **not** production-ready; the live site is a Hobby smoke
  deployment and Hobby is non-commercial.
- `android` is **testing only**; it is not claimed secure and must not be used
  for real café/customer data until the blocking preconditions are met.
- No waiver in this record converts a failed criterion into a PASS.
