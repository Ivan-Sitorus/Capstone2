# Architecture Decision Records (ADR)

Direktori ini memuat keputusan arsitektur MinePOS yang sudah dikunci. Format
yang dipakai adalah **MADR 4.x ringkas**: front matter status/tanggal/pengambil
keputusan, konteks, driver keputusan, opsi yang dipertimbangkan, keputusan,
konsekuensi, dan cara konfirmasi.

ADR mencatat **keputusan**, bukan status deployment. Status deployment tetap
mengikuti [`docs/acceptance.md`](../acceptance.md) dan
[`docs/deployment/README.md`](../deployment/README.md): `vps`
**UNVERIFIED LIVE**, `vercel` **WAIVED — Hobby smoke only**, `android`
**WAIVED — testing only**. ADR tidak boleh dipakai sebagai klaim live, audit
PASS, atau hasil uji.

## Siklus status

| Status | Arti |
|---|---|
| `proposed` | Usulan, belum mengikat |
| `accepted` | Keputusan berlaku |
| `superseded` | Digantikan ADR lain; tautkan penggantinya |
| `rejected` | Usulan ditolak; alasan tetap disimpan |

ADR yang sudah `accepted` tidak diedit untuk mengubah keputusan. Buat ADR baru
yang men-supersede, lalu perbarui indeks ini.

## Indeks ADR

| ADR | Judul | Status | Tanggal |
|---|---|---|---|
| [0001](0001-one-codebase-three-profiles.md) | Satu codebase dengan tiga profil deployment | accepted | 2026-12-08 |
| [0002](0002-sqlite-turso-family.md) | Keluarga SQLite: file SQLite dan Turso/libSQL | accepted | 2026-12-08 |
| [0003](0003-b-clean-23-create-only.md) | Baseline B-clean 23 create-only dan migrasi additive | accepted | 2026-12-08 |
| [0004](0004-datamining-payload-v2.md) | Payload data mining v2 yang data-only | accepted | 2026-12-08 |
| [0005](0005-typescript-strict.md) | TypeScript strict untuk seluruh frontend | accepted | 2026-12-08 |
| [0006](0006-native-css-tokens.md) | CSS native dan design token, Tailwind hanya Filament | accepted | 2026-12-08 |
| [0007](0007-android-13-no-login-risk.md) | Android 13+ tanpa login sebagai risiko diterima | accepted | 2026-12-08 |
| [0008](0008-customer-server-only.md) | Fitur pelanggan hanya di profil server | accepted | 2026-12-08 |
| [0009](0009-filament-whitelist-admin-lite.md) | Filament whitelist Android dan fallback admin-lite | accepted | 2026-12-08 |
| [0010](0010-vps-single-writer.md) | VPS SQLite single-writer dan satu terminal aktif | accepted | 2026-12-08 |
| [0011](0011-vercel-daemons-turso-blocked.md) | Vercel Daemons + Turso (status kini WAIVED — Hobby smoke only) | accepted | 2026-12-08 |
| [0012](0012-retention.md) | Kebijakan retensi data dan pruning | accepted | 2026-12-08 |
| [0013](0013-turso-driver-php-patches.md) | Patch driver Turso di lapisan PHP dan kendali transaksi manual | accepted | 2026-12-08 |

## Hubungan dengan dokumen lain

- Ringkasan arsitektur: [`docs/architecture.md`](../architecture.md).
- Detail per area: [`docs/architecture/profiles.md`](../architecture/profiles.md),
  [`docs/architecture/backend.md`](../architecture/backend.md),
  [`docs/architecture/frontend.md`](../architecture/frontend.md),
  [`docs/architecture/database.md`](../architecture/database.md),
  [`docs/architecture/security.md`](../architecture/security.md), dan
  [`docs/architecture/testing.md`](../architecture/testing.md).
- Status deployment dan blocker: [`docs/deployment/README.md`](../deployment/README.md).
- Gate testing dan perintah: [`docs/testing.md`](../testing.md).

## Aturan penulisan ADR

1. Satu keputusan per ADR; jangan menggabungkan dua keputusan independen.
2. Tulis konteks dan konsekuensi negatif, bukan hanya manfaat.
3. Sebut owner dan cara konfirmasi yang dapat dijalankan.
4. Jangan menyalin secret, kredensial, atau data pelanggan.
5. Jangan mengklaim live deploy, audit PASS, atau hasil test tanpa evidence.
6. Perbarui indeks dan [`docs/README.md`](../README.md) saat menambah ADR.
