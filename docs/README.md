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
| [`docs/README.md`](README.md) | Tech Writer | current | 2026-12-07 | Indeks owner/status/last_verified |
| [`README.md`](../README.md) | Tech Writer | current | 2026-12-07 | Fakta stack, 3 profil, quickstart |
| [`CLAUDE.md`](../CLAUDE.md) | Tech Writer | current | 2026-12-07 | Aturan proyek untuk agen/kontributor |
| [`architecture.md`](architecture.md) | Backend Lead | current | 2026-12-07 | Layer, profil, database, frontend |
| [`deployment/README.md`](deployment/README.md) | DevOps | current | 2026-12-07 | Indeks 3 profil |
| [`deployment/vps.md`](deployment/vps.md) | DevOps | draft | 2026-12-07 | Runbook VPS; **UNVERIFIED LIVE** |
| [`deployment/vercel.md`](deployment/vercel.md) | DevOps | blocked | 2026-12-07 | Turso/storage/daemon belum |
| [`deployment/android.md`](deployment/android.md) | Android + Security | blocked | 2026-12-07 | NativePHP belum terpasang |
| [`deployment/datamining-api-security.md`](deployment/datamining-api-security.md) | Security | current | 2026-12-07 | Kontrak FastAPI stateless |
| [`database-portability.md`](database-portability.md) | Backend | current | 2026-12-07 | SQLite/libSQL, PRAGMA, dialect |
| [`migrations-baseline.md`](migrations-baseline.md) | DB Engineer | current | 2026-12-07 | B-clean 23 create-only + additive |
| [`backup-restore.md`](backup-restore.md) | DevOps + DB Engineer | draft | 2026-12-07 | RPO/RTO per profil; drill belum live |
| [`testing.md`](testing.md) | QA | current | 2026-12-07 | SQLite/Turso/CI/evidence |
| [`limit-runbook.md`](limit-runbook.md) | DevOps + Backend | current | 2026-12-07 | Mode degradasi per profil |
| [`export.md`](export.md) | Backend | current | 2026-12-07 | Queue export, disk, retensi |
| [`security-hardening.md`](security-hardening.md) | Security | current | 2026-12-07 | Header/CSP/env/container |
| [`security/threat-model.md`](security/threat-model.md) | Security + Tech Lead | draft | 2026-12-07 | Threat model 3 profil + PII/retensi; bukan audit live |
| [`security/risk-acceptance-android.md`](security/risk-acceptance-android.md) | Security + Tech Lead | draft | 2026-12-07 | Sign-off D8; **Android BLOCKED**, belum ditandatangani |
| [`security/incident-response.md`](security/incident-response.md) | Security + Tech Lead | draft | 2026-12-07 | Runbook insiden; drill belum |
| [`operations/README.md`](operations/README.md) | DevOps + Tech Writer | draft | 2026-12-07 | Indeks operasi/on-call; **UNVERIFIED LIVE** |
| [`operations/runbook.md`](operations/runbook.md) | DevOps + Tech Writer | draft | 2026-12-07 | Health/log/alert/backup/WAL/disk/queue/insiden; statis |
| [`comment-style.md`](comment-style.md) | Backend Lead | needs-review | 2026-12-07 (inventory) | Contoh lama; konsolidasi menyusul |
| [`design-system.md`](design-system.md) | Frontend Lead | needs-review | 2026-12-07 (inventory) | Sebagian pra-migrasi CSS |
| [`design-system-cashier.md`](design-system-cashier.md) | Frontend Lead | needs-review | 2026-12-07 (inventory) | Sebagian pra-migrasi CSS |
| [`dependency-upgrades.md`](dependency-upgrades.md) | Backend Lead | current | 2026-12-07 | Versi current, upgrade ditunda, rollback |
| [`datamining/runtime-lazy-imports.md`](datamining/runtime-lazy-imports.md) | Data Mining | needs-review | 2026-12-07 (inventory) | Runtime/lazy import Python |

## Dokumen fitur

| Dokumen | Owner | Status | last_verified | Catatan |
|---|---|---|---|---|
| [`about.md`](about.md) | Product | needs-review | 2026-12-07 (inventory) | Halaman tentang kafe |
| [`agentation.md`](agentation.md) | Tooling | needs-review | 2026-12-07 (inventory) | Integrasi agentation |
| [`cafe-profile.md`](cafe-profile.md) | Product | needs-review | 2026-12-07 (inventory) | Profil kafe |
| [`customer-security.md`](customer-security.md) | Security | needs-review | 2026-12-07 (inventory) | Keamanan pelanggan |
| [`discount.md`](discount.md) | Product | needs-review | 2026-12-07 (inventory) | Diskon |
| [`password-reset-recovery.md`](password-reset-recovery.md) | Security | needs-review | 2026-12-07 (inventory) | Reset/pemulihan akun |
| [`qris.md`](qris.md) | Product | needs-review | 2026-12-07 (inventory) | QRIS manual |
| [`receipt.md`](receipt.md) | Product | needs-review | 2026-12-07 (inventory) | Struk digital |
| [`receivables.md`](receivables.md) | Product + Backend | needs-review | 2026-12-07 (inventory) | Piutang |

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

- Inventaris dokumen aktif dan arsip: lengkap di atas.
- Pencarian klaim driver/profil lama pada dokumen aktif: lihat
  `.omo/evidence/P9-01/active-driver-grep.txt`.
- Runbook operasi/observability P9-05 ada di
  [`operations/README.md`](operations/README.md) dan
  [`operations/runbook.md`](operations/runbook.md); statusnya draft dan bukan
  klaim live.
- `tools/check-docs.sh` belum tersedia; pemeriksaan link/path dilakukan manual
  dan dicatat di `.omo/evidence/` (P9-01 dan P9-05).
