# Operasi dan observability

Status: **DRAFT — RUNBOOK STATIS, UNVERIFIED LIVE.**
Owner: DevOps + Tech Writer. Last verified: 2026-12-07.

Dokumen ini adalah pintu masuk operasi MinePOS. Isinya merangkum sinyal
kesehatan, alert, backup, dan respons insiden operasional. Dokumen ini **bukan**
klaim bahwa monitoring, on-call, atau respons insiden sudah berjalan live.

Sumber kanonik untuk alert adalah:

- [`docker/monitoring/alerts.yml`](../../docker/monitoring/alerts.yml) — aturan,
  ambang, severity, dan anchor runbook;
- [`docker/monitoring/RUNBOOK.md`](../../docker/monitoring/RUNBOOK.md) — langkah
  rinci per alert;
- [`runbook.md`](runbook.md) — ringkasan operator, on-call, backup age,
  WAL/disk, queue, failed jobs, dan insiden operasional.

Jika ada perbedaan, file di `docker/monitoring/` menang dan harus diperbaiki
bersama dalam satu commit.

## Profil dan status

| Profil | Status | Observability | Runbook |
|---|---|---|---|
| `vps` | **UNVERIFIED LIVE** — belum ada host | Baseline Prometheus/blackbox/node_exporter ada di repo, belum dijalankan | [`deployment/vps.md`](../deployment/vps.md) |
| `vercel` | **WAIVED — Hobby smoke only** — Turso smoke berjalan; S3/R2, produksi, dan scheduler belum | Smoke tidak dimonitor; tidak ada dashboard/alert Vercel; scheduler jobs tidak berjalan (RK-07) | [`deployment/vercel.md`](../deployment/vercel.md) |
| `android` | **WAIVED — testing only** — release APK terverifikasi di SM-T225; kiosk/DPC dan production keystore belum | Tidak ada MDM/telemetry; backup masih manual | [`deployment/android.md`](../deployment/android.md) |

Jangan menyalin langkah Vercel/Android menjadi klaim PASS. Keduanya berstatus
WAIVED dengan alasan di [`acceptance.md`](../acceptance.md); langkah di sini
adalah prosedur target.

## Mulai dari sini

| Gejala | Langkah pertama | Detail |
|---|---|---|
| `/up` gagal atau lambat | Cek loopback, `docker compose ps`, log `app` | [`runbook.md#health`](runbook.md#health) |
| Alert Prometheus berbunyi | Buka anchor alert, lakukan aksi pertama, catat timeline | [`runbook.md#alert-dan-aksi`](runbook.md#alert-dan-aksi) |
| Backup hilang/terlalu tua | Cek mount `/backups`, timer host, jalankan backup + verifikasi | [`runbook.md#backup-age`](runbook.md#backup-age) |
| Disk penuh atau WAL besar | Cek `df -h`, ukuran WAL, `db:doctor`; jangan hapus WAL | [`runbook.md#disk-dan-wal`](runbook.md#disk-dan-wal) |
| Queue menumpuk / job gagal | Cek worker, `queue:monitor`, `failed_jobs` | [`runbook.md#queue-dan-failed-jobs`](runbook.md#queue-dan-failed-jobs) |
| Deploy baru merusak layanan | Simpan log, jalankan rollback sesuai state deploy | [`deployment/vps.md#8-deploy-dan-rollback`](../deployment/vps.md#8-deploy-dan-rollback) |
| Database korup atau restore | Hentikan writer, restore dari backup terverifikasi | [`backup-restore.md`](../backup-restore.md) |
| Dugaan kebocoran/insiden keamanan | Ikuti incident response keamanan, bukan hanya runbook ini | [`security/incident-response.md`](../security/incident-response.md) |

## On-call dan eskalasi

Belum ada rotasi on-call, nomor kontak, atau SLA yang disepakati. Status:
**`[PERLU VERIFIKASI]`**. Jangan mengklaim respons 24/7.

| Peran | Tanggung jawab | Kontak |
|---|---|---|
| Operator kafe / piket | Deteksi awal, hentikan pemakaian yang berbahaya, hubungi DevOps | `[ISI OFFLINE]` |
| DevOps on-call | Host, container, backup, deploy/rollback, monitoring | `[ISI OFFLINE]` |
| Tech Lead / Incident Commander | Keputusan mitigation, komunikasi, prioritas | `[ISI OFFLINE]` |
| DB owner | Integritas SQLite, restore, data-loss window | `[ISI OFFLINE]` |
| Security Lead | Insiden keamanan, rotasi secret, forensik | `[ISI OFFLINE]` |

Eskalasi minimum:

1. Operator mencatat gejala, waktu (UTC dan Asia/Jakarta), dan aksi awal.
2. DevOps memutuskan mitigasi dalam 15 menit untuk SEV1; jika tidak ada
   respons, eskalasi ke Tech Lead.
3. Insiden keamanan atau data pelanggan langsung melibatkan Security Lead dan
   mengikuti [`security/incident-response.md`](../security/incident-response.md).
4. Setiap insiden mendapat tiket, timeline, dan postmortem.

Target respons di atas adalah target internal best-effort, bukan SLA.

## RPO dan RTO

| Profil | RPO target | RTO target | Catatan |
|---|---|---|---|
| `vps` | 24 jam | 30–60 menit | Backup harian + sebelum deploy; belum ada PITR/WAL archiving |
| `vercel` | Mengikuti PITR/plan Turso | 30–60 menit | **BELUM DIVERIFIKASI**; smoke Hobby punya Turso, PITR/branch restore belum diuji |
| `android` | 7 hari | 15 menit | Backup manual mingguan + sebelum update APK |

Angka ini target, bukan jaminan. Tanpa WAL archiving/Litestream, RPO aktual
sama dengan backup terakhir yang lolos verifikasi. Detail dan drill:
[`backup-restore.md`](../backup-restore.md).

## Ritme pemeriksaan

| Frekuensi | Pemeriksaan | Status |
|---|---|---|
| Setiap hari | `/up`, alert, umur backup, disk, WAL, queue, failed jobs | Manual; collector belum live |
| Setiap minggu | Rotasi log, salinan offsite, kapasitas, review failed jobs | Manual |
| Setiap bulan | Drill restore ke target uji, cek TLS, review akses | **BELUM** |
| Setiap kuartal | Drill rollback + restore penuh, uji kontak on-call | **BELUM** |

Checklist dan perintah ada di [`runbook.md`](runbook.md). Jangan menandai drill
lulus tanpa bukti di `.omo/evidence/`.

## Status kesiapan

| Item | Status | Gap |
|---|---|---|
| Aturan alert + aksi | Tersedia (P5-07) | Baru config statis; belum dimuat Prometheus live |
| Collector metrik | Tersedia | Timer host belum dipasang/diuji |
| Alert delivery | **BELUM** | Tidak ada receiver/Alertmanager; hanya `ALERTS` di Prometheus |
| On-call + kontak | **BELUM** | Placeholder; belum ada rotasi/SLA |
| Backup harian VPS | Tersedia script | Cron/timer host belum live; drill restore belum |
| Rollback VPS | Tersedia script | Belum diuji di host nyata |
| Monitoring VPS live | **UNVERIFIED LIVE** | Butuh host, Docker, Prometheus |
| Vercel observability | **BELUM** | Smoke Hobby belum dimonitor; tidak ada dashboard/alert/daemon |
| Android observability | **BELUM** | Release APK ada; belum ada MDM/telemetry |

Tidak ada klaim "live ops PASS" di dokumen ini.
