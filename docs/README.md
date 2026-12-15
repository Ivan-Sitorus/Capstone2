# Indeks dokumentasi MinePOS

Dokumen ini adalah indeks utama. Setiap dokumen aktif punya **owner**,
**status**, dan **last_verified**. Status bukan klaim live deploy.

## Legenda status

| Status | Arti |
|---|---|
| `current` | Isi sudah diselaraskan dengan kode/repo pada `last_verified` |
| `draft` | Target/runbook tersedia, belum diverifikasi live |
| `blocked` | Prasyarat kode/akses belum ada; jangan dipakai sebagai klaim PASS |
| `needs-review` | Masih aktif tetapi belum diaudit penuh oleh P9-01 |
| `historical` | Diarsipkan; bukan acuan operasional |

`UNVERIFIED LIVE` berarti belum ada deploy/uji live. `[PERLU VERIFIKASI]`
berarti klaim harus dibuktikan sebelum dipakai.

## Dokumen inti

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`docs/README.md`](README.md) | Tech Writer | current | 2026-12-15 | Indeks owner/status/last_verified |
| [`README.md`](../README.md) | Tech Writer | current | 2026-12-07 | Fakta stack, 3 profil, quickstart |
| [`CLAUDE.md`](../CLAUDE.md) | Tech Writer | current | 2026-12-07 | Aturan proyek untuk agen/kontributor |
| [`architecture.md`](architecture.md) | Tech Lead | current | 2026-12-08 | Ringkasan arsitektur + pintu masuk ADR dan dokumen detail |
| [`deployment/README.md`](deployment/README.md) | DevOps | current | 2026-12-08 | Indeks 3 profil; status Android/Vercel diselaraskan dengan bukti 2026-12-08 |
| [`deployment/vps.md`](deployment/vps.md) | DevOps | draft | 2026-12-07 | Runbook VPS; **UNVERIFIED LIVE** |
| [`deployment/vercel.md`](deployment/vercel.md) | DevOps | blocked | 2026-12-08 | Tidak ada runtime PHP resmi; semua driver Turso gagal; single-writer vs serverless |
| [`deployment/turso.md`](deployment/turso.md) | DevOps | draft | 2026-12-09 | Runbook operasi Turso: provisioning, rotasi, migrasi rilis, PITR, kuota, insiden; **UNVERIFIED TURSO CLOUD** |
| [`deployment/android.md`](deployment/android.md) | Android + Security | draft | 2026-12-09 | Release APK terpasang (v2→v3 upgrade diuji) di SM-T225; performance PASS parsial; signing produksi + kiosk/DPC pending |
| [`deployment/datamining-api-security.md`](deployment/datamining-api-security.md) | Security | current | 2026-12-07 | Kontrak FastAPI stateless |
| [`database-portability.md`](database-portability.md) | Backend | current | 2026-12-07 | SQLite/libSQL, PRAGMA, dialect |
| [`migrations-baseline.md`](migrations-baseline.md) | DB Engineer | current | 2026-12-07 | B-clean 23 create-only + additive |
| [`backup-restore.md`](backup-restore.md) | DevOps + DB Engineer | draft | 2026-12-07 | RPO/RTO per profil; drill belum live |
| [`testing.md`](testing.md) | QA | current | 2026-12-08 | Perintah, CI, coverage, runtime, evidence, status guard |
| [`acceptance.md`](acceptance.md) | Tech Lead + QA | blocked | 2026-12-15 | Release acceptance record: tabel audit 19 finding putaran 1 + 4 item putaran 2 (§5) + post-acceptance hardening 10 commit (§12); bukti di `.omo/evidence/**` (gitignored, tidak ada di clean clone); 6 waiver eksplisit, 12 open risk; full suite final 1614 test / 18999 assertion di `a19552f0`; blok tanda tangan pemilik kosong — bukan klaim rilis |
| [`limit-runbook.md`](limit-runbook.md) | DevOps + Backend | current | 2026-12-07 | Mode degradasi per profil |
| [`export.md`](export.md) | Backend | current | 2026-12-15 | Queue export, disk, retensi, draft dikecualikan dari export |
| [`security-hardening.md`](security-hardening.md) | Security | current | 2026-12-07 | Header/CSP/env/container |
| [`security/secrets.md`](security/secrets.md) | Security + Tech Lead | current | 2026-12-07 | Matriks secret, rotasi, least privilege; bukan rotasi live |
| [`security/threat-model.md`](security/threat-model.md) | Security + Tech Lead | draft | 2026-12-07 | Threat model 3 profil + PII/retensi; bukan audit live |
| [`security/risk-acceptance-android.md`](security/risk-acceptance-android.md) | Security + Tech Lead | blocked | 2026-12-09 | accepted-with-conditions — test use only until preconditions met; 12 risiko ACCEPTED (owner, 2026-12-09), berlaku s.d. 2027-06-09; §13.3 unsigned |
| [`security/incident-response.md`](security/incident-response.md) | Security + Tech Lead | draft | 2026-12-07 | Runbook insiden; drill belum |
| [`security/advisories.md`](security/advisories.md) | Security + Backend Lead | current | 2026-12-08 | Audit `b19b08d`: 0 advisory; Filament 5.12.5 dari re-resolve P7-00 (insidental) |
| [`operations/README.md`](operations/README.md) | DevOps + Tech Writer | draft | 2026-12-07 | Indeks operasi/on-call; **UNVERIFIED LIVE** |
| [`operations/runbook.md`](operations/runbook.md) | DevOps + Tech Writer | draft | 2026-12-07 | Health/log/alert/backup/WAL/disk/queue/insiden; statis |
| [`comment-style.md`](comment-style.md) | Backend Lead | needs-review | 2026-12-07 (inventory) | Contoh lama; konsolidasi menyusul |
| [`design-system.md`](design-system.md) | Frontend Lead | needs-review | 2026-12-15 | Sebagian pra-migrasi CSS; draft memakai badge neutral |
| [`design-system-cashier.md`](design-system-cashier.md) | Frontend Lead | needs-review | 2026-12-07 (inventory) | Sebagian pra-migrasi CSS |
| [`dependency-upgrades.md`](dependency-upgrades.md) | Backend Lead | current | 2026-12-08 | Versi current, upgrade ditunda, rollback |
| [`datamining/runtime-lazy-imports.md`](datamining/runtime-lazy-imports.md) | Data Mining | needs-review | 2026-12-07 (inventory) | Runtime/lazy import Python |

## Dokumen arsitektur

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`architecture/admin-lite.md`](architecture/admin-lite.md) | Filament Engineer + Product | draft | 2026-12-08 | Kontrak fallback admin-lite; ambang 3 GB proposal menunggu sign-off |
| [`architecture/profiles.md`](architecture/profiles.md) | Tech Lead + DevOps | current | 2026-12-15 | 3 profil, 13 capability, gate route, draft order per profil, status/gap |
| [`architecture/backend.md`](architecture/backend.md) | Backend Lead | current | 2026-12-15 | Layering Controller→FormRequest→Action→Service→Model, use case order request-free, draft, ownership, gap |
| [`architecture/frontend.md`](architecture/frontend.md) | Frontend Lead | current | 2026-12-08 | React/Inertia/TS strict, CSS token, Vitest/Playwright, gap |
| [`architecture/database.md`](architecture/database.md) | DB Engineer | current | 2026-12-15 | SQLite/Turso, PRAGMA, migrasi, single-writer, siklus status order/draft, gap |
| [`architecture/security.md`](architecture/security.md) | Security + Tech Lead | current | 2026-12-08 | Trust boundary, auth/session, secret, Android risk, gap |
| [`architecture/testing.md`](architecture/testing.md) | QA + Tech Lead | current | 2026-12-08 | Strategi test lintas lapisan, ownership, kondisi terukur, gap |
| [`adr/README.md`](adr/README.md) | Tech Lead | current | 2026-12-08 | Indeks ADR MADR dan aturan keputusan |

## Architecture Decision Records

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`adr/0001-one-codebase-three-profiles.md`](adr/0001-one-codebase-three-profiles.md) | Tech Lead | current | 2026-12-08 | ADR accepted: satu codebase, tiga profil |
| [`adr/0002-sqlite-turso-family.md`](adr/0002-sqlite-turso-family.md) | Tech Lead + DB Engineer | current | 2026-12-08 | ADR accepted: keluarga SQLite + Turso/libSQL |
| [`adr/0003-b-clean-23-create-only.md`](adr/0003-b-clean-23-create-only.md) | Tech Lead + DB Engineer | current | 2026-12-08 | ADR accepted: B-clean 23 create-only + additive |
| [`adr/0004-datamining-payload-v2.md`](adr/0004-datamining-payload-v2.md) | Tech Lead + Data Mining | current | 2026-12-08 | ADR accepted: payload v2 data-only |
| [`adr/0005-typescript-strict.md`](adr/0005-typescript-strict.md) | Frontend Lead + Tech Lead | current | 2026-12-08 | ADR accepted: TypeScript strict |
| [`adr/0006-native-css-tokens.md`](adr/0006-native-css-tokens.md) | Frontend Lead + Tech Lead | current | 2026-12-08 | ADR accepted: CSS native/token; Tailwind hanya Filament |
| [`adr/0007-android-13-no-login-risk.md`](adr/0007-android-13-no-login-risk.md) | Security + Tech Lead | current | 2026-12-08 | ADR accepted: Android 13+ tanpa login (risiko diterima) |
| [`adr/0008-customer-server-only.md`](adr/0008-customer-server-only.md) | Tech Lead + Backend Lead | current | 2026-12-08 | ADR accepted: fitur pelanggan server-only |
| [`adr/0009-filament-whitelist-admin-lite.md`](adr/0009-filament-whitelist-admin-lite.md) | Tech Lead + Filament Engineer | current | 2026-12-08 | ADR accepted: Filament whitelist + admin-lite |
| [`adr/0010-vps-single-writer.md`](adr/0010-vps-single-writer.md) | Tech Lead + DB Engineer | current | 2026-12-08 | ADR accepted: VPS single-writer |
| [`adr/0011-vercel-daemons-turso-blocked.md`](adr/0011-vercel-daemons-turso-blocked.md) | Tech Lead + DevOps | current | 2026-12-08 | ADR accepted; deployment Vercel **BLOCKED** |
| [`adr/0012-retention.md`](adr/0012-retention.md) | Product + Security | current | 2026-12-08 | ADR accepted: retensi dan pruning; PII Q11 pending |
| [`adr/0013-turso-driver-php-patches.md`](adr/0013-turso-driver-php-patches.md) | Tech Lead + DB Engineer | current | 2026-12-08 | ADR accepted: patch driver Turso di lapisan PHP; validasi berjalan; Vercel tetap **BLOCKED** |

## Dokumen fitur

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`about.md`](about.md) | Product | needs-review | 2026-12-07 (inventory) | Halaman tentang kafe |
| [`agentation.md`](agentation.md) | Tooling | needs-review | 2026-12-07 (inventory) | Integrasi agentation |
| [`cafe-profile.md`](cafe-profile.md) | Product | needs-review | 2026-12-07 (inventory) | Profil kafe |
| [`customer-security.md`](customer-security.md) | Security | needs-review | 2026-12-15 | Keamanan pelanggan; alur order draft dan konfirmasi bayar |
| [`discount.md`](discount.md) | Product | needs-review | 2026-12-07 (inventory) | Diskon |
| [`password-reset-recovery.md`](password-reset-recovery.md) | Security | needs-review | 2026-12-07 (inventory) | Reset/pemulihan akun |
| [`qris.md`](qris.md) | Product | needs-review | 2026-12-15 | QRIS manual; draft → pending saat memilih QRIS |
| [`receipt.md`](receipt.md) | Product | needs-review | 2026-12-07 (inventory) | Struk digital |
| [`receivables.md`](receivables.md) | Product + Backend | needs-review | 2026-12-15 | Piutang; draft bukan piutang |

## Plan

| Dokumen | Owner | Status | Catatan |
|---|---|---|---|
| [`plan/minepos-sqlite-modernization.md`](plan/minepos-sqlite-modernization.md) | Orchestrator | approved (frozen) | **Jangan diedit** kecuali diminta eksplisit |

## Arsip historis

Dokumen berikut tidak berlaku untuk arsitektur current. Jangan menautkannya
sebagai prosedur aktif. Lihat [`archive/README.md`](archive/README.md).

| Arsip | Digantikan oleh |
|---|---|
| `archive/deployment-lan-vps.md` | `deployment/vps.md` |
| `archive/deployment-lite-sqlite.md` | `deployment/vps.md` |
| `archive/deployment-vercel-legacy.md` | `deployment/vercel.md` |
| `archive/deployment-database-backup-restore.md` | `backup-restore.md` |
| `archive/nativephp-cut-features.md` | `deployment/android.md` |
| `archive/testing-history.md` | `testing.md` |
| `archive/database-portability-three-engines.md` | `database-portability.md` |
| `archive/migrations-baseline-2026-10.md` | `migrations-baseline.md` |
| `archive/backup-restore-2026-10.md` | `backup-restore.md` |
| `archive/limit-runbook-cloud-legacy.md` | `limit-runbook.md` |
| `archive/overhaul-status.md` | tidak ada; sejarah |
| `archive/datamining-optimization-wave3a.md` | `architecture.md` + payload v2 |
| `archive/datamining/*` | `datamining/runtime-lazy-imports.md`; benchmark historis |

## Aturan dokumentasi

1. Satu topik, satu dokumen aktif; jangan menyimpan dua prosedur yang
   bertentangan.
2. Setiap dokumen aktif wajib punya owner/status/`last_verified` di tabel ini.
3. Klaim live hanya dengan bukti deploy/uji; selain itu tulis `UNVERIFIED LIVE`
   atau `BLOCKED`.
4. Dokumen historis pindah ke `docs/archive/` dan diberi banner.
5. Jangan menulis jumlah migrasi pra-B-clean atau data migration sebagai current.
6. Jangan mengedit plan yang disetujui dari task dokumentasi.
7. Perintah di dokumen harus dapat dijalankan atau ditandai prasyaratnya.

## Verifikasi dokumentasi

- Inventaris dokumen aktif dan arsip: lengkap di atas; setiap dokumen aktif
  punya owner/status/`last_verified`.
- `bash tools/check-docs.sh` memeriksa link/path relatif, anchor, istilah
  database lama, klaim stack/profil usang, metadata indeks, dan secret
  placeholder. Guard ini berjalan di job CI `docs`.
- Hasil pemeriksaan A7 (2026-12-08): `check-docs: OK`, 0 link rusak, 0
  forbidden database term, 0 stale stack/profile claim.
- Bukti audit/pengukuran ada di `.omo/evidence/A1/`, `.omo/evidence/A4/`,
  `.omo/evidence/A5a/`, `.omo/evidence/A6/`, dan `.omo/evidence/A7/`; angka
  di evidence bukan klaim deployment live.
- Runbook operasi/observability P9-05 ada di
  [`operations/README.md`](operations/README.md) dan
  [`operations/runbook.md`](operations/runbook.md); statusnya draft dan bukan
  klaim live.
