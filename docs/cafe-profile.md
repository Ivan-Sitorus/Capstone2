# Cafe Profile (Identitas Cafe)

Identitas cafe dipakai oleh layout kasir, halaman Tentang, dan struk publik.

## Pengaturan admin

Halaman Filament: `/admin/identitas-cafe` (`CafeProfileSettingsPage`).
Field yang dapat diedit:

- Nama cafe
- Logo (crop 1:1, maksimal 2 MB)
- Gambar hero (crop 16:9, maksimal 2 MB)
- Alamat, telepon, WhatsApp, Instagram, email
- Tombol **Reset ke default** untuk logo dan hero

Pratinjau logo, hero, serta tampilan mobile/desktop tersedia di halaman yang
sama.

## Key `app_settings`

| Key | Isi |
|---|---|
| `cafe_name` | Nama cafe; kosong berarti fallback `MinePOS` |
| `cafe_logo_path` | Path relatif di disk `public`, mis. `cafe/logo-a1b2c3.webp` |
| `cafe_hero_path` | Path relatif di disk `public`, mis. `cafe/hero-d4e5f6.webp` |
| `cafe_address` | Alamat |
| `cafe_phone` | Telepon |
| `cafe_whatsapp` | Nomor WhatsApp; dipakai tombol struk |
| `cafe_instagram` | Instagram |
| `cafe_email` | Email |

## Penyimpanan gambar

- Disk: `public` (`storage/app/public`), diakses lewat `/storage/...`.
- Folder: `cafe/`.
- Semua upload dikonversi ke **WebP** memakai Intervention Image.
  - Logo: `cover(512, 512)`.
  - Hero: `cover(1600, 900)`.
- Nama file memakai hash konten, mis. `cafe/logo-9f8e7d6c5b4a.webp`. Karena
  nama berubah saat konten berubah, browser otomatis memuat versi baru
  (cache busting) tanpa query string.
- Mengganti gambar akan menghapus file lama. **Reset** menghapus file dan
  mengosongkan setting sehingga tampilan kembali ke default.
- Tidak memakai S3 pada wave ini.

## Brand fallback

`App\Services\CafeProfileService::profile()` mengembalikan `name` = `cafe_name`
atau `MinePOS` bila kosong. Nilai ini di-share sebagai prop `cafe` lewat
`HandleInertiaRequests` dan dipakai oleh:

- `resources/js/Layouts/CashierLayout.jsx`
- `resources/js/Pages/Cashier/About.jsx`
- `resources/js/Pages/Customer/About.jsx`
- `resources/js/Pages/Receipt/Show.jsx`

Halaman lain tidak dirombak pada wave ini.

## Cache

`CafeProfileService::profile()` memakai `Cache::remember('cafe_profile', 3600)`.
Setiap perubahan identitas memanggil `Cache::forget('cafe_profile')`; tidak ada
`Cache::flush()`.

## Test

```bash
vendor/bin/phpunit -c phpunit.sqlite.xml tests/Feature/Cafe
```
