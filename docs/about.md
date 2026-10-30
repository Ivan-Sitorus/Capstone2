# About (Tentang Aplikasi)

Satu sumber konten untuk tiga tampilan: panel admin (Filament), aplikasi kasir
(React), dan web pelanggan (React).

## Sumber data

| Key `app_settings` | Diisi oleh | Keterangan |
|---|---|---|
| `about_description` | Admin, halaman **Tentang Aplikasi** | Satu-satunya field yang dapat diedit. Baris baru disimpan apa adanya. |

Metadata berikut bersifat **read-only** dan berasal dari `config/app_meta.php`
(dapat dioverride lewat environment):

| Config | Env | Default |
|---|---|---|
| `app_meta.name` | `APP_PRODUCT_NAME` | `MinePOS` |
| `app_meta.version` | `APP_VERSION` | `1.0.0` |
| `app_meta.developer` | `APP_DEVELOPER` | `MinePOS Team` |
| `app_meta.contact_email` | `APP_CONTACT_EMAIL` | kosong |
| `app_meta.contact_phone` | `APP_CONTACT_PHONE` | kosong |
| `app_meta.website` | `APP_CONTACT_WEBSITE` | kosong |

Kontak hanya ditampilkan bila nilainya diisi. Deskripsi default dapat diatur
lewat `APP_ABOUT_DESCRIPTION`.

## Tampilan

| Area | Lokasi | Data |
|---|---|---|
| Admin | `/admin/tentang-aplikasi` (Filament page `AboutSettingsPage`) | Edit deskripsi + pratinjau + metadata |
| Kasir | `/kasir/tentang` (menu sidebar **Tentang**) | Deskripsi + metadata, read-only |
| Pelanggan | `/pelanggan/tentang` (tab **Lainnya** di bottom nav) | Deskripsi + metadata, read-only |

Ketiganya memakai `App\Services\AboutService` yang di-share lewat
`HandleInertiaRequests` sebagai prop `about`.

## Cache

`AboutService::content()` memakai `Cache::remember('about_content', 3600)`.
Saat admin menyimpan, `AboutService::saveDescription()` memanggil
`Cache::forget('about_content')` (targeted) dan `Setting::set()` juga
menghapus cache `setting_about_description`. Tidak ada `Cache::flush()`.

## Test

```bash
vendor/bin/phpunit -c phpunit.sqlite.xml tests/Feature/About
```
