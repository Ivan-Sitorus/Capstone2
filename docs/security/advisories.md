# Advisory keamanan dependensi Composer

Status: **CURRENT — HASIL PENGUKURAN, BUKAN WAIVER SELESAI.**
Owner: Security + Backend Lead. Last verified: 2026-12-08.
Branch: `modernization/integration`. Lane: P10-04c.

Dokumen ini mencatat hasil audit Composer sebelum dan sesudah upgrade
keamanan P10-04c. Angka diambil dari `composer audit --format=json` pada
2026-12-08. Semua advisory yang tersisa **belum cleared**.

## 1. Ringkasan

| Item | Sebelum | Sesudah |
|---|---|---|
| `laravel/framework` | v13.40.0 | **v13.45.0** |
| Total advisory | 41 | **18** |
| High | 1 | **0** |
| Medium | 14 | **0** |
| Low | 1 | **0** |
| Unrated | 25 | **18** |
| Paket terdampak | 13 | **7** |

`PKSA-7567-ypy7-f3yn` / `CVE-2026-142610` (numeric validation resource
exhaustion, affected `>=13.0.0,<13.44.1`) **cleared** oleh
`laravel/framework` v13.45.0.

Upgrade ini juga membawa Symfony 8.1.x ke 8.2.0, Guzzle 8.3.1 ke 8.6.4,
Carbon 3.15.1 ke 3.15.2, Monolog 3.12.1 ke 3.13.0, dan Ramsey UUID 4.9.4
ke 4.10.0. Dua advisory production lain ditutup dengan patch-level bump:
`league/csv` 9.29.0 ke 9.29.1 dan `symfony/html-sanitizer` 8.1.11 ke
8.1.12.

## 2. Advisory yang tersisa (18, semua unrated, semua production)

**Unrated bukan berarti aman.** Tidak ada severity resmi dari sumber
advisory, sehingga seluruh baris di bawah ini berstatus **not cleared** dan
wajib direview sebelum tanggal review.

| Advisory | Paket | Severity | Scope | Keputusan | Owner | Review | Catatan |
|---|---|---|---|---|---|---|---|
| `PKSA-jqyf-y4dp-yn1w` | `filament/actions` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-tpx2-95gx-cb2w` | `filament/actions` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-mbjx-ngff-qg4s` | `filament/actions` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-1pqh-tc6v-njnt` | `filament/actions` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.0; butuh minor upgrade |
| `PKSA-r75t-g5cb-68p7` | `filament/actions` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.0; butuh minor upgrade |
| `PKSA-q7p6-368s-19tg` | `filament/filament` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-75ty-vbr6-frrn` | `filament/filament` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-wry4-pzwr-3r84` | `filament/filament` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.0; butuh minor upgrade |
| `PKSA-7wxf-hrmk-xkm8` | `filament/forms` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-4k7r-snr5-8hd7` | `filament/forms` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-x99b-t2jn-wjv2` | `filament/forms` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-2w2n-n82j-hmx2` | `filament/forms` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.0; butuh minor upgrade |
| `PKSA-td9n-qp6m-qm98` | `filament/forms` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.0; butuh minor upgrade |
| `PKSA-8gdx-rksd-rnc6` | `filament/notifications` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-np4m-hwxw-9pty` | `filament/schemas` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-cpw3-q519-4vhp` | `filament/support` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-xr2x-4r3c-vyzp` | `filament/tables` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |
| `PKSA-c22q-2jy3-vw17` | `filament/tables` | unrated | production | action required | Backend Lead + Filament Engineer | 2026-12-15 | Fixed di Filament 5.12.1; butuh minor upgrade |

Paket terpasang: `filament/*` 5.11.1. Perbaikan memerlukan minor upgrade ke
Filament 5.12.1; upgrade minor tersebut **di luar** batas patch-level lane
P10-04c sehingga tidak diterapkan di sini. Sampai upgrade itu diverifikasi,
seluruh 18 advisory di atas tetap **not cleared**.

## 3. Advisory yang sudah fixed pada perubahan ini

| Advisory | Paket | Severity | Scope | Keputusan | Bukti |
|---|---|---|---|---|---|
| `PKSA-7567-ypy7-f3yn` / `CVE-2026-142610` | `laravel/framework` | high | production | fixed | 13.40.0 ke 13.45.0 (fixed >=13.44.1) |
| `PKSA-8dv1-1nwm-344v` / `CVE-2026-133756` | `symfony/html-sanitizer` | unrated | production | fixed | 8.1.11 ke 8.1.12 (fixed >=8.1.12) |
| `PKSA-kwst-yd6p-pksp` | `league/csv` | unrated | production | fixed | 9.29.0 ke 9.29.1 (fixed >=9.29.1) |

Sisa advisory Laravel (14 medium, 1 low) dan advisory Symfony lain
(`http-kernel`, `mailer`, `routing`) juga hilang setelah upgrade framework
dan Symfony 8.2.0. Total yang cleared: 23 dari 41.

## 4. Paket alpha di tree development

`phpcompatibility/php-compatibility` 10.0.0-alpha3 **hanya dev-only**:

- dideklarasikan langsung di `composer.json` bagian `require-dev`
  (`"phpcompatibility/php-compatibility": "^10.0@alpha"`);
- `composer why` melaporkan `laravel/laravel dev-main requires (for
  development) phpcompatibility/php-compatibility (^10.0@alpha)`;
- berada di section `packages-dev` pada `composer.lock`;
- `phpcsstandards/phpcsutils` 1.2.3 hanya dependency dari paket tersebut,
  juga di `packages-dev`;
- `composer show --no-dev phpcompatibility/php-compatibility` tidak
  menemukan paket, jadi tree production tidak memuatnya.

Karena dev-only, paket alpha ini dicatat dan tidak memblokir lane. Tidak ada
alpha package baru di tree production.

## 5. Verifikasi perilaku

| Langkah | Hasil |
|---|---|
| `composer validate --no-check-publish` | valid (exit 0) |
| `php artisan about --only=environment` | boot, Laravel 13.45.0, PHP 8.5.12 |
| `php artisan route:list --json` | exit 0 |
| `php artisan migrate:fresh --force` | exit 0, seluruh migrasi berjalan |
| `php vendor/bin/phpunit -c phpunit.xml` | 1400 tests, 15639 assertions, 6 skipped, 0 failure, 09:54.176 |

## 6. Tindak lanjut

1. Upgrade `filament/filament` dan komponennya ke 5.12.1 pada lane terpisah,
   lalu jalankan ulang `composer audit` dan full suite.
2. Review ulang tabel Bagian 2 pada 2026-12-15. Jangan menandai unrated
   sebagai cleared tanpa patch atau waiver tertulis.
3. Jalankan `composer audit --format=json` pada setiap perubahan lock dan
   simpan output sebagai evidence.
