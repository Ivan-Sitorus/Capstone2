# AGENTS.md — MinePOS

Panduan kerja singkat untuk agen dan kontributor di repo ini.

## Working Copy

- Sumber kebenaran: Debian `~/minepos` (`\\wsl$\Debian\home\nioha\minepos`).
- `C:\dev\apps\Capstone2` (Windows) sudah retired/stale — jangan diedit.
- Branch integrasi: `modernization/integration`. Jangan push/merge tanpa instruksi final.

## Arsitektur & Workflow

- Layering: Controller/FormRequest → Action → Service → Model.
- Controller hanya validasi, panggil Action/Service, petakan response.
- Tidak ada dead code, jalur legacy, monkey patch, atau workaround.
- Perubahan kecil, atomik, satu tujuan; verifikasi sebelum lapor.
- Review diff sebelum finalisasi; commit tanpa secret; verifikasi terkecil yang relevan.

## Stack & Profil

- Laravel 13, PHP 8.4–8.5, Filament 5, React 19 + Inertia 3 + TypeScript, SQLite/Turso.
- `APP_PROFILE` valid: `vps`, `vercel`, `android`; nilai lain fail closed.
- Status gate:
  - `vps`: **UNVERIFIED LIVE** (belum dibuktikan live).
  - `vercel`: **WAIVED — Hobby smoke only** (bukan production-ready; ganti password demo sebelum handover).
  - `android`: **WAIVED — testing only** (tanpa login/PIN, auto-login owner = risiko diterima, bukan kontrol keamanan).
- Kontrak Turso belum terverifikasi PASS; jangan klaim PASS/live tanpa bukti.

## Database & Migrasi

- Hanya keluarga SQLite (SQLite lokal/VPS/Android, Turso/libSQL untuk Vercel).
- 29 migrasi: 23 create-only (`2026_06_28_*`) + 6 additive (`2026_12_07_*`).
- Tidak boleh ada data-writing migration; migrasi aktif hanya create-only/additive schema.
- `migrate:fresh --seed` hanya local/testing/demo, tidak pernah produksi.
- Produksi: `ProductionSeeder` wajib `MINE_OWNER_PASSWORD`.
- Seed demo memakai password konstan `password` kecuali `DEMO_PASSWORD` diatur; dilarang di produksi.

## Invariant Kritis

- Satu `public_id` UUID v4 untuk alamat publik.
- Struk/pesanan terpadu `/pesanan/{uuid}`: owner vs publik read-only.
- QRIS: Draft → Submitted hanya saat upload bukti atau pilih lewati (skip).
- Identitas pelanggan: sesi server kanonik; telepon 10–15 digit; `sessionStorage` hanya cache.
- Prop Inertia `customer` bersama hanya untuk route `customer.*`.
- Feature flag hanya lewat `Feature::enabled('...')`; jangan baca `env('FEATURE_*')` langsung.
- Data mining v2 stateless: data-only spec JSON, tanpa menulis database.

## Perintah Verifikasi

```bash
# PHP
php vendor/bin/phpunit -c phpunit.memory.xml
touch database/testing.sqlite && php vendor/bin/phpunit -c phpunit.xml
composer lint

# Frontend
npx vitest run
npm run typecheck
PLAYWRIGHT_WEB_SERVER=1 npx playwright test --project=chromium

# Guard
bash tools/check-tests.sh
bash tools/check-migrations.sh
bash tools/turso/check-install.sh
```

## Keamanan

- Jangan pernah commit secret; gunakan env/secret store.
- Android tanpa login adalah risiko diterima (testing-only); jangan sebut "secure".
- Jangan klaim deploy live, TLS, restore, APK, atau Turso PASS tanpa bukti.
