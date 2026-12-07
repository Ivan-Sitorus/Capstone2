<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/backup-restore.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# Backup dan restore database (dokumen lama)

Dokumen ini sudah digantikan oleh [`docs/backup-restore.md`](../backup-restore.md).

Dokumen baru memuat RPO/RTO, perintah PostgreSQL dan SQLite berbasis script
(`scripts/backup-postgres.sh`, `scripts/backup-sqlite.sh`,
`scripts/restore-postgres.sh`, `scripts/restore-sqlite.sh`), verifikasi
checksum, backup file non-database, dan prosedur restore drill.

Perbedaan penting dari versi lama:

- Nama container tidak lagi di-hardcode. Script memilih container Compose
  (`pgsql`) secara otomatis atau menerima `PG_CONTAINER`.
- Backup SQLite memakai `VACUUM INTO` untuk snapshot konsisten saat WAL aktif,
  bukan `cp`.
- Setiap backup menghasilkan sidecar `.sha256`.
- Restore menolak checksum yang tidak cocok dan menulis salinan pre-restore.

Gunakan `docs/backup-restore.md` untuk semua prosedur baru.
