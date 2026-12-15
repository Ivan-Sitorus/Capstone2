# Incident response MinePOS

Status: **DRAFT — RUNBOOK, BELUM ADA DRILL LIVE.**
Owner: Security + Tech Lead. Last verified: 2026-12-07.

Dokumen ini adalah runbook awal untuk insiden keamanan dan kehilangan data pada
tiga profil MinePOS. Ini bukan jaminan respons 24/7, bukan laporan insiden, dan
bukan klaim bahwa prosedur sudah diuji. Kontak dan drill masih
`[PERLU VERIFIKASI]`.

Profil `vps` belum live dan `UNVERIFIED LIVE`, `vercel` **WAIVED — Hobby
smoke only**, dan `android` **WAIVED — testing only**. Beberapa langkah di
bawah adalah prosedur target untuk saat profil tersebut diaktifkan (lihat
[`../acceptance.md`](../acceptance.md)).

## 1. Tujuan dan prinsip

1. **Keselamatan orang dan penghentian dampak** lebih dulu daripada
   investigative perfection.
2. **Cabut akses yang bocor lebih dulu**, lalu rotasi, lalu pulihkan.
3. **Jangan menghancurkan bukti.** Simpan log, snapshot, dan timeline sebelum
   pembersihan, kecuali tindakan itu memperpanjang akses penyerang.
4. **Jangan menulis secret/PII** ke tiket, chat, atau dokumen insiden.
5. **Jangan mengklaim “tidak ada kebocoran”** tanpa bukti. Jika belum tahu,
   tulis “sedang diselidiki”.
6. Semua waktu dicatat dalam **UTC dan Asia/Jakarta**.

## 2. Peran dan kontak

Isi kontak di salinan offline/secret store; **jangan commit nomor pribadi** ke
repo. Tabel ini sengaja berisi placeholder.

| Peran | Tanggung jawab | Nama/kontak | Backup |
|---|---|---|---|
| Incident Commander (IC) | Memimpin, keputusan, komunikasi akhir | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| Security Lead | Triase, forensik, rotasi secret | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| DevOps/VPS | Isolasi host, restore, deploy | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| Vercel/Turso owner | Token, env, deployment, PITR | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| Product/Operator | Dampak bisnis, komunikasi staff/pelanggan | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| Android/MDM owner | Lock/erase perangkat, ganti tablet | `[ISI OFFLINE]` | `[ISI OFFLINE]` |
| Legal/Comms | Kewajiban notifikasi, pesan publik | `[ISI OFFLINE]` | `[ISI OFFLINE]` |

Kontak eksternal yang perlu diisi: provider VPS/host, Vercel support, Turso
support, object storage S3/R2, registrar/DNS, MDM vendor, dan penasihat hukum.
Jangan mengandalkan kontak yang belum diverifikasi.

## 3. Tingkat keparahan

| Severity | Contoh | Target awal |
|---|---|---|
| **SEV1** | Data pelanggan/finansial bocor; admin takeover; `APP_KEY`/token produksi bocor; tablet hilang unlocked; ransomware | IC aktif segera; containment dalam hitungan menit–jam; komunikasi awal |
| **SEV2** | Dugaan akses tidak sah, anomali audit, backup hilang, satu akun staff compromise | Triase hari yang sama; containment terkontrol |
| **SEV3** | Percobaan login gagal masif tanpa bukti compromise, bug keamanan belum dieksploitasi | Triage terjadwal; perbaikan dalam SLA normal |

Jika ragu antara SEV1/SEV2, pilih **SEV1** sampai bukti menunjukkan sebaliknya.

## 4. Lima belas menit pertama

1. Catat waktu deteksi, pelapor, kanal, dan gejala awal.
2. Tetapkan IC sementara dan buat tiket insiden dengan ID.
3. Tentukan apakah akses masih aktif:
   - token/secret bocor → cabut/rotasi;
   - host compromised → isolasi jaringan/stop container;
   - tablet hilang → lock/erase via MDM;
   - database rusak → hentikan writer.
4. Lindungi bukti: snapshot disk/DB, export log, salin `audit_events` untuk
   rentang waktu, catat hash file bukti.
5. Jangan menghapus log, jangan rebuild sebelum snapshot, dan jangan memakai
   kredensial yang dicurigai untuk investigasi.
6. Tentukan apakah PII terlibat; jika ya, libatkan Product/Legal lebih awal.
7. Mulai timeline faktual: waktu, aktor, tindakan, hasil, keputusan.

## 5. Playbook: token Turso bocor / environment Vercel compromise

Status Vercel: **WAIVED — Hobby smoke only** — smoke deployment memakai Turso,
tetapi rotasi token live belum pernah dilakukan. Playbook ini tetap target;
jangan mengklaim rotasi pernah dilakukan.

### 5.1 Cabut token

CLI Turso saat ini **tidak menyediakan revoke satu token**. Perintah
`turso db tokens invalidate <database>` membatalkan **semua** token
database-scoped untuk database itu. Pada AWS, token group dan token database
lain dalam group tidak ikut dibatalkan dan harus ditangani terpisah. Karena itu
urutan plan “buat token baru → deploy → revoke token lama” tidak dapat
dijalankan persis dengan CLI ini. Prosedur yang benar:

1. Inventarisasi semua pemakai token: Vercel production/preview, CI, laptop
   operator, job/daemon, dan salinan `.env` lokal.
2. Siapkan downtime singkat; semua pemakai akan kehilangan akses saat
   invalidate.
3. Invalidasi semua token database:

   ```bash
   # [PERLU VERIFIKASI: versi CLI/Turso]
   turso db tokens invalidate <database-name> --yes
   ```

4. Buat token baru yang scoped satu database dan berumur terbatas:

   ```bash
   # [PERLU VERIFIKASI: versi CLI/Turso]
   turso db tokens create <database-name> --expiration 90d
   ```

5. Pasang token baru ke **semua** konsumen (Vercel env, CI secret, operator
   yang berwenang), lalu redeploy. Jangan menaruh token di repo/log/tiket.
6. Verifikasi koneksi baru, lalu audit perubahan data selama jendela bocor.
7. Jika ada indikasi token group/organization bocor, invalidasi token group
   sesuai dokumentasi Turso dan eskalasi ke support.

Contoh update env Vercel (nama/flag dapat berubah):

```bash
# [PERLU VERIFIKASI: Vercel CLI/plan]
vercel env rm TURSO_AUTH_TOKEN production
printf '%s' "$NEW_TURSO_TOKEN" | vercel env add TURSO_AUTH_TOKEN production
vercel --prod
```

### 5.2 Setelah token dicabut

- Rotasi `APP_KEY` Vercel (bagian 6) untuk memutus cookie/session.
- Rotasi kredensial S3/R2 bila ada indikasi akses storage.
- Rotasi `CRON_SECRET`, `DATAMINING_API_KEY`, dan kredensial mail jika
  lingkungan Vercel dicurigai compromise.
- Periksa log deployment, audit Vercel, dan log aplikasi untuk akses anomali.
- Ambil dump/PITR sebelum perubahan data besar; simpan terenkripsi.
- Periksa `audit_events` untuk login/admin/export anomali.

## 6. Playbook: rotasi `APP_KEY`

`APP_KEY` adalah server secret untuk VPS/Vercel. Untuk Android, lihat bagian 7:
key Android lokal/non-secret dan tidak boleh disamakan dengan key server.

### 6.1 Prinsip

- Rotasi `APP_KEY` membatalkan cookie/session yang dienkripsi dengan key lama.
  Ini adalah efek yang diinginkan saat insiden.
- **Jangan** menaruh key lama di `APP_PREVIOUS_KEYS` jika tujuannya memutus
  sesi. Key lama hanya boleh disimpan offline untuk dekripsi data non-sesi
  yang benar-benar diperlukan, lalu dihapus.
- Jangan mencetak key ke log, tiket, chat, atau screenshot. Simpan di secret
  store/offline.
- Rollback ke key lama hanya untuk memulihkan layanan sementara; jika key
  lama bocor, rollback bukan perbaikan keamanan.

### 6.2 VPS

1. Ambil backup database dan catat konfigurasi saat ini (tanpa menyalin nilai
   secret ke tiket).
2. Generate key baru:

   ```bash
   php artisan key:generate --show
   ```

3. Simpan key baru di secret store; update `APP_KEY` di `.env` host/container.
4. Jika ada data terenkripsi lama yang perlu dibaca, dekripsi secara offline
   dengan key lama; jangan mempertahankan key lama untuk sesi.
5. Bersihkan cache config dan restart app/worker/scheduler:

   ```bash
   php artisan config:clear
   php artisan config:cache
   # restart container/process sesuai runbook VPS
   ```

6. Verifikasi login staff, session baru, dan tidak ada error dekripsi.
7. Hapus key lama dari semua env setelah verifikasi; simpan hanya di arsip
   offline jika kebijakan mewajibkan.

### 6.3 Vercel

1. Generate key baru di lingkungan aman.
2. Update `APP_KEY` di Vercel Environment Variables (production; preview
   terpisah).
3. Redeploy; tanpa redeploy nilai lama dapat tetap dipakai.
4. Verifikasi login admin/kasir, cookie session, dan error rate.
5. Hapus nilai lama dari env setelah verifikasi.
6. Catat bahwa semua sesi lama tidak valid; komunikasikan ke staff.

### 6.4 Android

Android tidak memakai key server. Jika key Android bocor:

- rebuild/reinstall APK dengan key baru (atau regenerate per-install jika
  implementasinya tersedia);
- hapus data aplikasi lama;
- jangan mengubah `APP_KEY` VPS/Vercel karena insiden perangkat;
- review apakah backup yang dienkripsi dengan key terkait perlu dianggap
  bocor.

## 7. Playbook: tablet Android hilang/dicuri

Status Android: **WAIVED — testing only** — release APK terpasang di SM-T225,
tetapi MDM/DPC dan tested lost-device procedure belum ada. Langkah ini target.

1. **Klasifikasikan sebagai SEV1 jika tablet mungkin unlocked atau berisi PII.**
2. Lock/erase melalui MDM/DPC. Jika tidak ada MDM, tidak ada remote wipe;
   anggap data bocor.
3. Catat asset ID, versi APK, hash, waktu hilang, status lock, dan status MDM.
4. Jika tablet hilang dan mungkin dalam keadaan unlocked: anggap akses
   kasir/admin penuh. Tidak ada logout server yang bisa diandalkan.
5. Jika backup terenkripsi atau private key backup pernah berada di perangkat,
   anggap backup tersebut bocor:
   - buat keypair baru;
   - enkripsi ulang backup yang disimpan;
   - hentikan penggunaan key lama.
6. Jika email owner Android sama dengan akun server, periksa `audit_events`
   untuk login/admin anomali dan reset kredensial server yang relevan.
7. Ganti perangkat; restore hanya dari backup terenkripsi yang terverifikasi
   (`PRAGMA integrity_check`, `PRAGMA foreign_key_check`, checksum).
8. Jalankan smoke test dan review ulang
   [`risk-acceptance-android.md`](risk-acceptance-android.md).
9. Jangan menghapus perangkat dari MDM sebelum bukti/log diekspor.

## 8. Playbook: kompromi host VPS / ransomware

Status VPS: **UNVERIFIED LIVE**.

1. Isolasi host dari jaringan atau stop container; jangan matikan bukti tanpa
   snapshot jika masih aman dilakukan.
2. Snapshot disk/volume dan export log ke media terpisah.
3. Rotasi `APP_KEY`, kredensial SSH, mail, object storage, `CRON_SECRET`,
   `DATAMINING_API_KEY`, dan token lain yang pernah ada di host.
4. Jangan mempercayai binary/image dari host yang terinfeksi. Bangun ulang
   dari image pinned yang terverifikasi, lalu deploy.
5. Restore database dari backup terverifikasi:
   [`../backup-restore.md`](../backup-restore.md).
6. Verifikasi integritas dan smoke sebelum membuka akses.
7. Jika data pelanggan/finansial terlibat, masuk ke bagian komunikasi breach.
8. Audit akses keluar (outbound) dan kredensial yang mungkin dieksfiltrasi.

## 9. Playbook: database rusak / restore

1. Hentikan semua writer (app/worker/scheduler) agar kerusakan tidak meluas.
2. Snapshot file DB saat ini untuk forensik; jangan menimpa backup terbaik.
3. Pilih backup terbaru yang lolos checksum + manifest + `integrity_check` +
   `foreign_key_check` + row count.
4. Restore sesuai profil:
   - VPS: `scripts/restore-sqlite.sh` (lihat
     [`../backup-restore.md`](../backup-restore.md));
   - Android: `VACUUM INTO`/backup terenkripsi, restore di perangkat uji;
   - Vercel: branch/PITR/dump baru, smoke, baru promote (**BELUM** — smoke
     Hobby punya Turso; PITR/branch restore belum diuji).
5. Jalankan `php artisan migrate:status`, `php artisan db:doctor`, dan smoke
   login/order/QRIS/export.
6. Catat data loss window (RPO aktual) dan komunikasikan.
7. Jangan menutup insiden sebelum backup baru diverifikasi.

## 10. Playbook: secret ter-commit / bocor di CI

1. Anggap secret yang pernah masuk commit/artifact/log sebagai **bocor**,
   meskipun sudah dihapus dari commit terbaru.
2. Rotasi di sumbernya (Turso, S3/R2, mail, `APP_KEY`, `CRON_SECRET`,
   `DATAMINING_API_KEY`).
3. Hapus dari history hanya sebagai tindakan kebersihan; rotasi tetap wajib.
4. Periksa fork/artifact/cache CI yang mungkin menyalin nilai lama.
5. Jalankan `gitleaks` dan review temuan; jangan hanya mengandalkan
   `--no-git` untuk riwayat.
6. Catat secret apa yang terpapar, sejak kapan, dan siapa yang punya akses.

## 11. Komunikasi breach

### 11.1 Prinsip

- Komunikasi awal harus **faktual**, tidak spekulatif, dan tidak
  menyembunyikan dampak yang sudah diketahui.
- Jangan menunggu root cause selesai untuk memberi pemberitahuan awal.
- Libatkan Legal/Comms untuk kewajiban notifikasi; dokumen ini bukan nasihat
  hukum.
- Jangan menyertakan PII, token, atau detail eksploitasi yang membahayakan.
- Simpan semua draf dan waktu pengiriman.

### 11.2 Urutan komunikasi

1. **Internal:** IC, Security, Product/Operator, DevOps, Legal.
2. **Operator/staff:** dampak operasional, tindakan yang harus dilakukan,
   kontak.
3. **Pelanggan/terdampak:** jika PII/finansial terlibat dan setelah fakta
   dasar terverifikasi; sesuai nasihat legal.
4. **Regulator/pihak berwenang:** jika diwajibkan hukum yang berlaku.
5. **Publik:** hanya jika diperlukan; gunakan pernyataan resmi.

### 11.3 Template awal

```text
Subjek: [MinePOS] Pemberitahuan insiden keamanan — <tanggal>

Pada <waktu>, kami mendeteksi <fakta singkat>.
Dampak yang sudah terverifikasi: <data/sistem>.
Dampak yang masih diselidiki: <...>.
Tindakan yang sudah kami lakukan: <cabut akses/isolasi/restore>.
Tindakan yang perlu Anda lakukan: <ganti password/periksa aktivitas/...>.
Kontak: <kanal resmi>.
Kami akan memberikan pembaruan pada <waktu>.
```

Jangan menulis “tidak ada data yang bocor” atau “semua aman” sebelum ada
bukti. Jika belum tahu, tulis “masih diselidiki”.

## 12. Bukti, log, dan chain of custody

- `audit_events`: retensi 365 hari, append-only secara aplikasi. Query contoh:

  ```sql
  SELECT occurred_at, event, actor_id, subject_type, subject_id, ip, context
  FROM audit_events
  WHERE occurred_at >= '<waktu-mulai>'
  ORDER BY occurred_at;
  ```

- Log file: retensi 30 hari; jangan mengandalkan log file sebagai bukti audit
  permanen (D9a).
- Ekspor log/snapshot ke media terpisah; catat hash SHA-256.
- Redaksi PII/secret sebelum melampirkan ke tiket.
- Jangan mengubah `audit_events` secara manual; jika perlu koreksi, catat
  alasan dan bukti.
- Simpan evidence minimal 90 hari; untuk insiden PII, ikuti kebijakan legal
  yang berlaku.

## 13. Recovery dan kriteria penutupan

Insiden dapat ditutup jika:

- akses yang bocor sudah dicabut/dirotasi;
- host/perangkat terisolasi atau dibersihkan;
- database/file restore terverifikasi;
- smoke test lulus: login, buat order, pembayaran, QRIS (profil yang
  mendukung), export (jika ada), audit event tercatat;
- `php artisan profile:check` dan `php artisan db:doctor` lulus (profil
  server);
- tidak ada indikasi persistence yang belum ditangani;
- komunikasi yang diwajibkan sudah dikirim;
- postmortem dan corrective action dijadwalkan.

Jangan menutup insiden hanya karena layanan sudah “up”.

## 14. Post-incident

- Postmortem blameless dalam 5 hari kerja (target).
- Isi: timeline, akar penyebab, kontrol yang gagal, dampak, data yang terpapar,
  waktu deteksi/respons, biaya, dan corrective action dengan owner/tanggal.
- Update [`threat-model.md`](threat-model.md) dan
  [`risk-acceptance-android.md`](risk-acceptance-android.md) jika asumsi
  berubah.
- Tambah test regresi/audit event jika relevan.
- Review sign-off Android jika insiden menyangkut perangkat.
- Simpan evidence dan laporan sesuai kebijakan retensi.

## 15. Drill dan status

| Drill | Status |
|---|---|
| Tabletop token Turso bocor | **BELUM** |
| Rotasi `APP_KEY` VPS | **BELUM** (belum ada host) |
| Hilangnya tablet Android | **BELUM** (APK/tablet uji ada; MDM/DPC belum) |
| Restore VPS dari backup | **BELUM** (drill belum live) |
| Restore Turso/PITR | **BELUM** (smoke Hobby punya Turso; PITR/branch restore belum diuji) |
| Komunikasi breach | **BELUM** |

Status kontak: **placeholder**, belum diverifikasi. Status Vercel: **WAIVED —
Hobby smoke only**. Status Android: **WAIVED — testing only**. Dokumen ini
tidak mengklaim kesiapan insiden live;
setiap drill harus menghasilkan bukti di `.omo/evidence/` sebelum dianggap
lulus.
