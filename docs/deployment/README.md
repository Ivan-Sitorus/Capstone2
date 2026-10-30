# Dokumentasi deployment MinePOS

Indeks profil deployment dan status gate. Semua dokumen di folder ini
menjelaskan konfigurasi dan runbook. Verifikasi live hanya dicatat bila benar
benar dijalankan.

## Profil

| Profil | Database | Target | Fitur | Dokumen |
|---|---|---|---|---|
| `prod-postgres` | PostgreSQL 18 | VPS / LAN kafe | semua | [lan-vps.md](lan-vps.md) |
| `prod-tidb` | TiDB Cloud Starter | Vercel | semua, analytics berat perlu gate | [tidb-vercel.md](tidb-vercel.md) |
| `lite-sqlite` | SQLite | satu server kecil / mini-PC | semua, concurrency terbatas | [lite-sqlite.md](lite-sqlite.md) |
| `nativephp-lite` | SQLite | satu tablet Android | fitur inti, cut list | [../nativephp-cut-features.md](../nativephp-cut-features.md) |

Dokumen pendukung:

- [Backup dan restore](../backup-restore.md): RPO/RTO, perintah PostgreSQL dan
  SQLite, checksum, drill.
- [Database portability](../database-portability.md): perbedaan driver dan SQL.
- [Optimasi data mining](../datamining-optimization.md): beban Prophet dan
  scikit-learn.
- [Keamanan API data mining](datamining-api-security.md): shared secret
  `POST /run`, allowlist CORS, port internal, dan container non-root.
- [Design system kasir](../design-system-cashier.md): token, layout, breakpoint,
  status migrasi Tailwind.
- [Dependency dan upgrade](../dependency-upgrades.md): versi terpasang, paket
  yang ditunda, rollback.

## Status gate

Status per 29 Oktober 2026. Kolom "Lokal" berarti diperiksa di mesin
pengembangan tanpa kredensial cloud atau perangkat fisik.

| Gate | Lokal | Live | Blocker |
|---|---|---|---|
| Compose `lite-sqlite` parse | PASS (`docker compose -f docker-compose.lite.yml config`, exit 0) | BELUM | belum dijalankan di server target |
| Compose `prod-postgres` parse | PASS (`docker compose --profile prod config`, exit 0) | BELUM | belum dijalankan di VPS/LAN |
| Syntax script backup/restore | PASS (`bash -n` 4 script) | BELUM | restore nyata belum diuji |
| Guard nama legacy (`tools/check-legacy-names.sh`) | PASS (exit 0, 0 pelanggaran) | tidak berlaku | tidak ada |
| Versi dependency terpasang | PASS (`php artisan --version` 13.39.0; versi npm dari `node_modules`) | tidak berlaku | suite penuh belum dijalankan |
| T0 TiDB (instance, migrasi, FK, order simultan, RU/memori) | tidak berlaku | **BLOCKED** | kredensial TiDB Cloud |
| P6-02 Vercel deploy | tidak berlaku | **BLOCKED** | project/token Vercel + plan daemon/service |
| TLS ke gateway TiDB | tidak berlaku | BELUM | belum ada instance |
| Caddy + HTTPS LAN/VPS | tidak berlaku | BELUM | butuh domain/DNS dan server |
| Uji UPS dan shutdown rapi | tidak berlaku | BELUM | butuh hardware UPS |
| Drill restore PostgreSQL | tidak berlaku | BELUM | butuh stack berjalan |
| Drill restore SQLite | tidak berlaku | BELUM | butuh stack berjalan |
| N0 Chaquopy (numpy/sklearn/mlxtend) | tidak berlaku | **BLOCKED** | tidak ada perangkat Android + SDK/NDK |
| Build APK NativePHP | tidak berlaku | **BLOCKED** | dependensi NativePHP belum ada di repo |
| Litestream / WAL archiving | tidak berlaku | BELUM | belum dikonfigurasi |

Ringkasan: lokal PASS untuk parsing Compose, syntax shell, guard nama legacy,
dan pembacaan versi dependency. TiDB, Vercel, dan NativePHP **BLOCKED**. Tidak
ada klaim verifikasi TLS, UPS, restore live, atau suite PHP penuh.

## Perintah validasi cepat

```bash
# Syntax script
for f in scripts/backup-postgres.sh scripts/backup-sqlite.sh \
         scripts/restore-postgres.sh scripts/restore-sqlite.sh; do
    bash -n "$f" && echo "OK $f"
done

# Compose
docker compose -f docker-compose.lite.yml config >/dev/null
docker compose --profile prod config >/dev/null
```

## Catatan inkonsistensi yang diketahui

- `docs/deployment/database-backup-restore.md` adalah dokumen lama berbasis
  nama container hardcoded. Dokumen itu sekarang hanya menunjuk ke
  `docs/backup-restore.md`.
- Feature flag `FEATURE_CUSTOMER_WEB`, `FEATURE_DATAMINING`,
  `FEATURE_PYTHON_PROPHET`, `FEATURE_QRIS_PROOF`, dan
  `FEATURE_RECEIPT_WHATSAPP` dibaca lewat `App\Support\Feature`
  (`config/features.php`). Pemotongan fitur per profil masih manual di call
  site; helper belum dipanggil otomatis oleh route/UI.
- `docs/limit-runbook.md`, `config/limits.php`, `App\Support\QueryGuard`,
  `App\Support\LimitGuard`, dan `App\Support\Feature` sudah ada. Integrasi ke
  endpoint/UI (banner mode, guard tanggal pada laporan, flag pada route) masih
  langkah berikutnya.
- `vercel.json` belum mendefinisikan queue worker/daemon. Dua service yang ada
  hanya `web` dan `mining`, dan `mining` adalah FastAPI, bukan worker Laravel.
- Bukti QRIS masih ditulis ke disk `local`, yang ephemeral di Vercel.
- `datamining/requirements.in` dan `datamining/requirements.txt` sudah sama-sama
  memakai FastAPI 0.162.0; image perlu di-rebuild agar versi lock ikut terpasang.
- `package.json` `engines` menuntut Node `>=24.22.1` dan CI memakai Node 24,
  sedangkan mesin lokal masih Node 20.20.2. `composer.json` mematok platform
  PHP 8.5.12, CLI lokal 8.5.5.
