# Advisory keamanan dependensi Composer

Status: **CURRENT — 0 advisory pada lock saat ini.**
Owner: Security + Backend Lead. Last audited: 2026-12-08.
Branch: `modernization/integration`. Lane: P10-04c (audit awal), P7-00
(re-resolve lock).

Dokumen ini mencatat hasil audit Composer pada lock yang sekarang. Angka
diambil dari `composer audit --locked --format=summary`, yaitu perintah yang
membaca `composer.lock` dan metadata advisory yang tersedia saat dijalankan.

## 1. Hasil audit current

Perintah (dijalankan dari root repo, 2026-12-08, HEAD `b19b08d`):

```bash
composer audit --locked --format=summary
```

Output persis:

```text
No security vulnerability advisories found.
```

| Item | Nilai |
|---|---|
| `last audited` | **2026-12-08** |
| Commit lock | `b19b08d` (`build(nativephp): add mobile 4.9 and mobile-ui 0.11 on php 8.4 platform`) |
| Jumlah advisory | **0** |
| Paket terdampak | **0** |
| Perintah audit ulang | `composer audit --locked --format=summary` |

Tidak ada advisory high, medium, low, maupun unrated yang tersisa. Tidak ada
tabel triage terbuka yang perlu dipertahankan.

## 2. Riwayat penutupan advisory

| Tanggal | Commit | Perubahan lock | Advisory | Paket terdampak |
|---|---|---|---|---|
| 2026-12-08 | sebelum `c8faa9a` | `laravel/framework` v13.40.0 | **41** | 13 |
| 2026-12-08 | `c8faa9a` | framework v13.45.0 + patch bump `league/csv` 9.29.1 dan `symfony/html-sanitizer` 8.1.12 | **18** | 7 |
| 2026-12-08 | `b19b08d` | re-resolve penuh `--with-all-dependencies` di platform PHP 8.4.28 (P7-00) | **0** | 0 |

Alurnya 41 advisory / 13 paket → 18 / 7 setelah upgrade framework → **0 / 0**
setelah re-resolve P7-00. Angka 41/13 dan 18/7 adalah hasil audit yang tercatat
di `.omo/evidence/P10-04c/`; angka 0/0 adalah hasil audit current di atas.

## 3. Yang menutup 18 advisory terakhir

18 advisory terakhir semuanya berasal dari paket `filament/*` 5.11.1. Semua
hilang ketika `filament/*` naik ke **5.12.5**. Kenaikan itu bukan hasil task
upgrade Filament tersendiri: P7-00 menjalankan `composer update
--with-all-dependencies` untuk slot NativePHP, dan solver memilih 5.12.5 pada
platform PHP 8.4.28 sebagai konsekuensi re-resolve. `laravel/framework` tetap
v13.45.0.

| Advisory | Paket | Terpasang saat audit | Cleared oleh |
|---|---|---|---|
| `PKSA-jqyf-y4dp-yn1w` | `filament/actions` | 5.11.1 | 5.12.5 |
| `PKSA-tpx2-95gx-cb2w` | `filament/actions` | 5.11.1 | 5.12.5 |
| `PKSA-mbjx-ngff-qg4s` | `filament/actions` | 5.11.1 | 5.12.5 |
| `PKSA-1pqh-tc6v-njnt` | `filament/actions` | 5.11.1 | 5.12.5 |
| `PKSA-r75t-g5cb-68p7` | `filament/actions` | 5.11.1 | 5.12.5 |
| `PKSA-q7p6-368s-19tg` | `filament/filament` | 5.11.1 | 5.12.5 |
| `PKSA-75ty-vbr6-frrn` | `filament/filament` | 5.11.1 | 5.12.5 |
| `PKSA-wry4-pzwr-3r84` | `filament/filament` | 5.11.1 | 5.12.5 |
| `PKSA-7wxf-hrmk-xkm8` | `filament/forms` | 5.11.1 | 5.12.5 |
| `PKSA-4k7r-snr5-8hd7` | `filament/forms` | 5.11.1 | 5.12.5 |
| `PKSA-x99b-t2jn-wjv2` | `filament/forms` | 5.11.1 | 5.12.5 |
| `PKSA-2w2n-n82j-hmx2` | `filament/forms` | 5.11.1 | 5.12.5 |
| `PKSA-td9n-qp6m-qm98` | `filament/forms` | 5.11.1 | 5.12.5 |
| `PKSA-8gdx-rksd-rnc6` | `filament/notifications` | 5.11.1 | 5.12.5 |
| `PKSA-np4m-hwxw-9pty` | `filament/schemas` | 5.11.1 | 5.12.5 |
| `PKSA-cpw3-q519-4vhp` | `filament/support` | 5.11.1 | 5.12.5 |
| `PKSA-xr2x-4r3c-vyzp` | `filament/tables` | 5.11.1 | 5.12.5 |
| `PKSA-c22q-2jy3-vw17` | `filament/tables` | 5.11.1 | 5.12.5 |

**Ini upgrade insidental.** Tidak ada lane yang khusus merencanakan, meninjau,
dan memverifikasi bump Filament 5.11.1 → 5.12.5. Audit bersih membuktikan
advisory-nya hilang, bukan bahwa perilaku panel admin sudah diverifikasi pada
versi baru. Upgrade ini tetap perlu verifikasi tersendiri (boot panel, route
admin, republish asset Filament, smoke test action/CRUD) sebelum dianggap
selesai sebagai perubahan produk.

## 4. Verifikasi yang tercatat

| Cek | Lock | Hasil |
|---|---|---|
| `composer audit --locked --format=summary` | `b19b08d` | `No security vulnerability advisories found.` |
| `composer install --dry-run` | `b19b08d` | exit 0, `Nothing to install, update or remove` (host PHP 8.5.12) |
| `php artisan about --only=environment` | `b19b08d` | boot di PHP 8.5.12 dan PHP 8.4.28, Laravel 13.45.0 |
| `php artisan route:list --json` | `b19b08d` | exit 0 di PHP 8.4.28 |
| `php vendor/bin/phpunit -c phpunit.memory.xml tests/Quality` | `b19b08d` | 23 tests, 132 assertions, OK (PHPUnit 13.5.1) |

Full suite tidak dijalankan ulang pada lock `b19b08d`; P7-00 sengaja hanya
menjalankan `tests/Quality`. Hasil "1400 tests" pada audit sebelumnya berlaku
untuk lock `c8faa9a`, bukan untuk lock current.

## 5. Paket alpha di tree development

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

## 6. Batas klaim

- Audit dijalankan terhadap `composer.lock` di repo ini, **bukan** terhadap
  deployment live. Tidak ada VPS, APK, atau artefak produksi yang dipindai.
- `composer audit --locked` memeriksa versi di lock terhadap metadata advisory
  saat perintah dijalankan; perintah ini tidak memindai isi `vendor/` atau
  perilaku runtime.
- Hasil advisory dapat berubah bila feed advisory diperbarui. Audit ulang
  wajib setiap kali lock berubah dan sebelum rilis.

## 7. Tindak lanjut

1. Beri verifikasi tersendiri untuk bump Filament 5.12.5 yang bersifat
   insidental (panel admin, route, asset, action/CRUD).
2. Jalankan `composer audit --locked --format=summary` pada setiap perubahan
   lock; simpan output sebagai evidence.
3. Audit ulang sebelum deploy produksi dan jangan memakai dokumen ini sebagai
   klaim pemindaian live.
