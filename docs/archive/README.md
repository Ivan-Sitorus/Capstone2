# Arsip dokumentasi

Folder ini menyimpan dokumen historis yang **tidak berlaku** untuk arsitektur
current. Isinya sengaja dipertahankan untuk jejak keputusan, insiden, dan
pengukuran lama. Jangan memakai perintah, angka, atau klaim di sini sebagai
acuan operasional.

Arsitektur current: SQLite untuk VPS/local/Android, Turso/libSQL untuk Vercel,
23 create-only baseline + migrasi additive, payload data mining v2 data-only,
Filament whitelist Android, dan no-login Android sebagai risiko yang diterima.

## Peta arsip

| Arsip | Alasan | Pengganti |
|---|---|---|
| `deployment-lan-vps.md` | PostgreSQL/Compose lama | `docs/deployment/vps.md` |
| `deployment-lite-sqlite.md` | Profil lite lama | `docs/deployment/vps.md` |
| `deployment-vercel-legacy.md` | Profil cloud/Vercel lama; klaim object storage dikoreksi | `docs/deployment/vercel.md` |
| `deployment-database-backup-restore.md` | Stub lama berbasis container | `docs/backup-restore.md` |
| `nativephp-cut-features.md` | NativePHP lama, login lokal, Chaquopy | `docs/deployment/android.md` |
| `testing-history.md` | Hasil test pra-modernisasi | `docs/testing.md` |
| `database-portability-three-engines.md` | Tiga engine lama | `docs/database-portability.md` |
| `migrations-baseline-2026-10.md` | Baseline 23 + data migration lama | `docs/migrations-baseline.md` |
| `backup-restore-2026-10.md` | Backup lintas engine lama | `docs/backup-restore.md` |
| `limit-runbook-cloud-legacy.md` | Runbook kuota engine lama | `docs/limit-runbook.md` |
| `overhaul-status.md` | Status fase lama | tidak ada; sejarah |
| `datamining-optimization-wave3a.md` | Cache/blob dan chart gambar lama | `docs/architecture.md`, payload v2 |
| `datamining/benchmark-*.md` | Pengukuran ukuran payload lama | tidak ada; evidence historis |
| `datamining/storage-analysis.md` | Analisis cache blob lama | tidak ada; sejarah |
| `datamining/dataset_b_loader.py` | Loader benchmark lama | tidak ada; artefak historis |

## Aturan

- Jangan menautkan file di folder ini dari dokumen aktif sebagai prosedur.
- Jangan mengubah isi historis untuk “memperbarui” klaim; buat dokumen aktif
  baru atau tambahkan banner koreksi bila ada kesalahan faktual.
- Angka dan perintah di arsip tidak boleh dikutip sebagai hasil current.
