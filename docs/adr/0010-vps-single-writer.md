---
status: accepted
date: 2026-12-08
decision-makers: Tech Lead, DB Engineer, DevOps
consulted: Backend Lead, QA, Operations
informed: Product Owner
---

# VPS SQLite single-writer dan satu terminal aktif

## Konteks dan masalah

Profil `vps` memakai satu file SQLite di volume persisten. SQLite hanya
mengizinkan satu penulis pada satu waktu; WAL memungkinkan pembaca berjalan
bersamaan, tetapi bukan penulisan paralel. Menjalankan beberapa replika
aplikasi terhadap file yang sama, atau menaruh file di NFS/SMB, dapat
menyebabkan lock error, korupsi, atau kehilangan data.

Operasi cafe juga mengasumsikan satu terminal kasir aktif pada satu waktu
(D15). Tanpa kunci terminal, dua tablet dapat menulis order/stock secara
bersamaan dan menyulitkan rekonsiliasi.

## Driver keputusan

- Satu file SQLite harus dilayani satu instance aplikasi.
- Transaksi tulis harus pendek dan memakai `BEGIN IMMEDIATE`.
- Konflik tulis harus ditangani dengan retry terbatas, bukan row lock.
- Hanya satu terminal yang boleh menjadi penulis aktif.
- Scale-out horizontal bukan tujuan v1; jalur scale-out adalah profil
  Vercel/Turso yang berstatus **WAIVED — Hobby smoke only** (acceptance).
- Backup dan restore harus tetap mungkin tanpa menghentikan konsistensi.

## Opsi yang dipertimbangkan

1. **Beberapa replika app berbagi satu file SQLite**: ditolak; WAL tidak
   mendukung penulisan paralel dan file locking jaringan tidak dapat
   diandalkan.
2. **SQLite di NFS/SMB**: ditolak; WAL membutuhkan locking POSIX yang benar.
3. **Satu instance app + satu terminal aktif + WAL/busy timeout/retry**
   (dipilih).

## Keputusan

- Satu instance `app` untuk satu file SQLite. Tidak ada replika web, worker,
  atau scheduler yang terpisah ke host lain.
- Web, queue worker, dan scheduler berbagi file yang sama dan diserialkan oleh
  SQLite.
- PRAGMA: `journal_mode=WAL`, `busy_timeout=5000`, `synchronous=NORMAL`,
  `transaction_mode=IMMEDIATE`, foreign key ON.
- Transaksi tulis pendek. `App\Support\Database\SqliteRetry` menangani
  `SQLITE_BUSY` dengan retry terbatas; tidak ada `lockForUpdate()` sebagai
  pengganti row lock.
- `App\Support\TerminalIdentity` menyimpan kunci `terminal.active_writer` di
  `app_settings`, dengan heartbeat 30 detik dan TTL 900 detik. Terminal kedua
  menerima HTTP 409; kegagalan membaca/menulis kunci menghasilkan 503
  (fail closed).
- Kondisi `READ_ONLY`/`MAINTENANCE` dari `LimitGuard` menolak request tulis
  lewat middleware `system.writable`.
- Scale-out hanya melalui perubahan profil/database (Vercel/Turso), bukan
  dengan menambah replika pada file SQLite yang sama.

## Konsekuensi

Positif:

- Tidak ada penulisan paralel yang tidak terkoordinasi.
- Konflik terminal terdeteksi sebelum transaksi bisnis.
- Operasional backup/restore sederhana: satu file dan satu writer.

Negatif/risiko:

- Throughput tulis dibatasi satu writer; beban besar membutuhkan profil lain.
- Satu host adalah single point of failure; backup dan drill wajib.
- Kunci terminal dapat menolak operasi sah jika heartbeat macet; TTL harus
  dipantau.
- Worker/scheduler yang berjalan lama dapat memblokir penulisan; job harus
  pendek dan idempoten.

## Konfirmasi

```bash
php artisan db:doctor
php artisan test --filter=TerminalSingleWriter
php artisan test --filter=TerminalIdentity
```

Status VPS adalah **UNVERIFIED LIVE** sampai provisioning, soak, backup, dan
restore drill dijalankan. Detail ada di
[`docs/architecture/database.md`](../architecture/database.md) dan
[`docs/deployment/vps.md`](../deployment/vps.md).
