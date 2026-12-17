# CLAUDE.md — MinePOS

Panduan kerja untuk agen dan kontributor di repo ini. Fakta di bawah adalah
kondisi target/current yang sudah dimodernisasi; jangan mengembalikan klaim
lama yang sudah diarsipkan.

## 1. Identitas proyek

MinePOS adalah sistem POS kafe (studi kasus STIE Totalwin Semarang). Satu
codebase Laravel, tiga profil deployment: `vps`, `vercel`, `android`.

Fase aktif: transaksi kasir + pelanggan, panel admin Filament, data mining,
serta modernisasi database SQLite/Turso dan frontend TypeScript.

## 2. Stack current

| Layer | Versi/fakta |
|---|---|
| Laravel | 13.x (lock saat ini 13.40) |
| PHP | `^8.4`; platform pin 8.4.28; server/local 8.5.12; Android 8.4.28 |
| Filament | 5.x (lock saat ini 5.11.1), Livewire 4 |
| Inertia | inertia-laravel 3.x; `@inertiajs/react` 3.11 |
| React | 19.3 |
| Build | Vite 7, Node 24 (`engines >=24.22.1`) |
| CSS | native CSS + token; Tailwind 4 hanya Filament |
| Database | SQLite (VPS/local/Android), Turso/libSQL (Vercel) |
| Data mining | Python 3.15.1, FastAPI stateless, payload v2 |
| Auth | session multi-guard; Android auto-login owner |

Tidak ada driver database selain keluarga SQLite. Jangan menambah koneksi,
adapter, atau query untuk engine lain.

## 3. Tiga profil

`APP_PROFILE` adalah satu-satunya sumber profil. Nilai valid: `vps`, `vercel`,
`android`. Produksi wajib mengisi; nilai kosong hanya boleh jatuh ke `vps` di
`local`/`testing`. Profil tidak dikenal fail closed.

| Profil | Database | Status | Dokumen |
|---|---|---|---|
| `vps` | SQLite `/data/database.sqlite` | **UNVERIFIED LIVE** | `docs/deployment/vps.md` |
| `vercel` | Turso/libSQL remote | **WAIVED — Hobby smoke only** | `docs/deployment/vercel.md` |
| `android` | SQLite app storage | **WAIVED — testing only** | `docs/deployment/android.md` |

Jangan menulis klaim live deploy, TLS, restore, APK, atau Turso tanpa bukti.
Status gate yang belum dijalankan ditulis `UNVERIFIED LIVE`, `BLOCKED`, atau
`[PERLU VERIFIKASI]`; waiver eksplisit ditulis `WAIVED` beserta alasannya.

## 4. Aturan profil dan fitur

- `config/profiles.php`: 13 capability boolean per profil, sumber kebenaran.
- `config/features.php`: **enam** kill switch: `customer_web`, `customer_api`,
  `qris_proof`, `receipt_whatsapp`, `datamining`, `exports`.
- Flag hanya mematikan fitur yang diizinkan capability; flag tidak boleh
  menyalakan fitur yang dipotong profil.
- Jangan membaca `env('FEATURE_*')` langsung di controller/service. Gunakan
  `App\Support\Feature`.
- Route customer hanya dimuat di VPS/Vercel. Android memblokir
  `/pelanggan/*`, `/api/pesanan*`, dan `/pesanan/*` sebagai pertahanan kedua.
- Panel Android memakai whitelist eksplisit di `AdminPanelProvider`; VPS/Vercel
  memakai auto-discovery penuh.

## 5. Arsitektur dan layering

```text
Controller / Filament / Livewire
        ↓
Action (satu use case + batas transaksi)
        ↓
Service (kemampuan domain reusable)
        ↓
Model / DB / queue
```

- Controller/Filament hanya validasi input, panggil Action/Service, petakan
  response. Tidak ada penulisan order/stok langsung.
- Action: satu method publik, stateless, boleh memanggil Service, tidak boleh
  memanggil Action lain.
- Service: beberapa method terkait, stateless, tidak membuka transaksi default.
- Policy untuk authorization; Job untuk pekerjaan async; Filament Resource
  untuk CRUD admin sederhana.
- Detail: `docs/architecture.md`.

## 6. Database dan migrasi

- SQLite untuk VPS/local/Android; libSQL/Turso untuk Vercel.
- PRAGMA default: `foreign_keys=ON`, `journal_mode=WAL`, `busy_timeout=5000`,
  `synchronous=NORMAL`, `transaction_mode=IMMEDIATE`.
- Satu writer per file SQLite. Jangan menambah replika `app` atau menaruh DB di
  NFS/SMB.
- Baseline **23 create-only** `2026_06_28_000001`–`000023`; tanpa squash.
- Migrasi baru harus additive. Tidak ada data-writing migration.
- Tiga data migration lama ada di `database/migrations-archive/` dan diganti
  command: `minepos:normalize-batch-codes`, `minepos:rebrand-files`,
  `minepos:backfill-menu-units`.
- `migrate:fresh --seed` hanya local/testing/demo. Produksi `migrate --force`;
  rollback produksi = restore backup, bukan `migrate:rollback`.
- `app/Support/DbDialect.php` adalah satu-satunya tempat fragmen SQL spesifik
  engine. Jangan bercabang pada `DB::connection()->getDriverName()`.
- Dilarang mengklaim SQLite terenkripsi. Enkripsi volume/host dan backup.

Detail: `docs/database-portability.md`, `docs/migrations-baseline.md`.

## 7. Frontend dan CSS

- React 19 + Inertia 3 + TypeScript. Entry: `resources/js/app.tsx`.
- Halaman `resources/js/Pages` adalah shell tipis; fitur di
  `resources/js/features/{cashier,customer,receipt}`.
- Gunakan `npm run typecheck` sebelum menganggap frontend selesai.
- CSS: native CSS + token di `resources/css/system`; komponen `.ds-*`.
  Filament tetap Tailwind; jangan mencampur framework CSS lain di halaman
  React.
- Jangan menambah inline style massal; gunakan token/kelas.
- State cart memakai Zustand; tidak ada offline store browser di target.

## 8. Data mining

- FastAPI stateless: Laravel mengirim dataset bounded; Python tidak membuka
  database dan tidak menulis tabel aplikasi.
- Payload kanonis **v2-only**: `payload_schema_version` = 2, `summary`,
  `tables`, `charts` spec, `warnings`.
- Chart adalah **data-only spec JSON**; tidak ada PNG/SVG/base64/file chart,
  tidak ada disk `datamining`.
- Batas: summary + tables + charts < 256 KB; hard row < 1 MiB; 500 baris/tabel,
  100 rules, 365 titik/seri, 20 series/chart. `all_items` 44 subplot dipecah
  ≤20 series.
- Payload v1 lama tidak didukung. Data dev direset `migrate:fresh --seed`;
  produksi mulai fresh dengan v2.
- Retensi: 90 hari atau 3 run/tipe. `datamining:prune` hanya menghapus baris.
- Android hanya snapshot read-only `summary`/`tables`; tanpa run/chart spec.

## 9. Android

- Target NativePHP for Mobile 4.9.0 (pin ≥4.6.1), `mobile-ui ^0.11`, PHP
  8.4.28, Android 13+ (API 33+), arm64, RAM 4 GB.
- Build wajib PHP 8.4 host + `nativephp.lock` (`php.version=8.4.28`,
  `icu=true`). Build host 8.5 tanpa pin akan menghasilkan artifact 8.5.
- Filament whitelist: 7 resource, 3 page + snapshot, 5 widget. Cut 7 resource,
  2 page, 22 widget mining + `AccountWidget`.
- Cut: customer web/API, halaman pesanan publik `/pesanan/*`/WhatsApp, upload
  gambar, QRIS proof, export, run mining, QR meja, user management, printer.
- **Tanpa login/PIN aplikasi (D8).** Auto-login owner. Siapa pun dengan tablet
  unlocked punya akses admin/kasir penuh. Ini risiko diterima, bukan kontrol
  keamanan. Jangan menyebut Android “secure”.
- SQLite tidak terenkripsi; backup manual wajib terenkripsi (age/gpg), key di
  luar perangkat, dan diuji restore.
- Detail: `docs/deployment/android.md`.

## 10. Keamanan

- Jangan commit secret. `APP_KEY`, token Turso, kredensial S3/R2, dan password
  owner hanya dari env/secret store.
- Produksi: `APP_DEBUG=false`, HTTPS, `SESSION_SECURE_COOKIE=true`,
  `SESSION_ENCRYPT=true`, `TRUSTED_PROXIES` hanya proxy nyata, `LOG_LEVEL=warning`.
- `.env.vercel.example` masih stale dan bukan acuan; koreksi milik P6-09.
- Jangan mengklaim audit/scan PASS tanpa artefak.
- Rate limit, CSRF, signed URL, dan policy tetap dipertahankan.

## 11. Testing

```bash
touch database/testing.sqlite
php artisan test                       # SQLite file, WAL
vendor/bin/phpunit -c phpunit.memory.xml
vendor/bin/phpunit -c phpunit.turso.xml # BLOCKED bila driver/secret belum ada

composer lint
npm run lint
npm run typecheck
npm run build

bash tools/check-legacy-names.sh
bash tools/check-tests.sh
```

- Jangan menambah test untuk engine database lain.
- Jangan menulis “full suite PASS” tanpa JUnit/evidence.
- Test flaky boleh dikarantina maksimal 7 hari dengan issue ID.
- Detail: `docs/testing.md`.

## 12. Dokumentasi

- Indeks: `docs/README.md` (owner, status, `last_verified`).
- Dokumen aktif tidak boleh memuat klaim driver/profil lama. Dokumen historis
  ada di `docs/archive/` dan tidak boleh dijadikan acuan operasional.
- Plan yang disetujui: `docs/plan/minepos-sqlite-modernization.md`. **Jangan
  mengedit plan** kecuali diminta eksplisit.
- Setiap runbook harus punya smoke command yang dapat dijalankan dan status
  live yang jujur (`UNVERIFIED LIVE`/`BLOCKED`).
- Jangan menautkan dokumen arsip sebagai prosedur aktif.

## 13. Git dan scope

- Branch integrasi: `modernization/integration`.
- Satu task = satu branch/worktree; jangan campur perubahan lintas lane.
- File milik lane lain jangan diedit. Shared file hanya oleh owner-nya.
- Commit kecil, pesan jelas, tanpa secret. Jangan push/merge tanpa instruksi.
- Jalankan verifikasi terkecil yang relevan sebelum melaporkan selesai.

## 14. File kunci

| Path | Isi |
|---|---|
| `config/profiles.php` | capability 13 key per profil |
| `config/features.php` | 6 kill switch |
| `app/Profiles/ProfileManager.php` | akses profil/capability/disk/queue |
| `app/Support/DbDialect.php` | fragmen SQL keluarga SQLite |
| `app/Support/DbHealth.php` | pemeriksaan `db:doctor` |
| `app/Console/Commands/ProfileCheck.php` | `profile:check` |
| `app/Providers/Filament/AdminPanelProvider.php` | whitelist Android |
| `docker-compose.vps.yml` | topologi VPS |
| `scripts/deploy-vps.sh` / `scripts/rollback-vps.sh` | deploy/rollback VPS |
| `scripts/backup-sqlite.sh` / `scripts/restore-sqlite.sh` | backup/restore SQLite |
| `docs/README.md` | indeks dokumentasi |
