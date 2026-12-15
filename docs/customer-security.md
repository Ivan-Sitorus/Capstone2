# Keamanan Pelanggan & URL Meja

Dokumen ini menjelaskan kontrol keamanan Wave 2b untuk alur pelanggan: URL meja,
pembuatan pesanan, API pelanggan, cookie sesi, bukti QRIS, dan diskon.

## 1. URL meja: short code 8 karakter

- Kolom `cafe_tables.qr_token` (UUID) dihapus dan diganti `cafe_tables.short_code`
  (`string(8)`, unik, base62 `0-9A-Za-z`).
- Kode dibuat otomatis oleh `CafeTable::create()`; bila bentrok unik, pembuatan
  diulang maksimal 5 kali. Kolom dibuat langsung oleh baseline
  `2026_06_28_000004_create_cafe_tables_table` (lihat
  `docs/migrations-baseline.md`).
- Hanya short code yang valid. UUID, id numerik, dan URL `/order?table=...`
  sengaja tidak didukung lagi. QR yang sudah tercetak menjadi tidak valid dan
  harus dicetak ulang.
- `short_code` hanya dikirim ke props halaman yang membutuhkannya untuk
  navigasi (identitas, menu, keranjang). Halaman kasir tidak menerima short code.

## 2. Binding meja di server

- Saat halaman identitas/menu dibuka dengan short code valid, server menyimpan
  id meja di sesi (`CustomerSession::TABLE_KEY`).
- `POST /api/pesanan` mengambil meja dari sesi. `table_id` numerik dari klien
  ditolak (`prohibited`). `table_code` hanya dipakai sebagai fallback bila sesi
  belum punya meja, dan nilainya diverifikasi ke tabel `cafe_tables`.
- Jika sesi sudah terikat ke meja lain, `table_code` kiriman klien tidak
  mengganti meja tersebut.

## 3. API pelanggan

- Semua route POST pelanggan (`/api/pesanan`, `/api/pesanan/{order}/pay/*`,
  `/api/pesanan/{order}/qris-proof`) memakai `throttle:60,1` dan middleware
  `customer.origin`.
- `customer.origin` menolak request dengan header `Origin`/`Referer` yang
  host-nya berbeda dari host aplikasi (403). Request non-browser tanpa kedua
  header tetap diizinkan karena tidak membawa cookie sesi korban.
- Otorisasi order tetap memakai `EnsureCustomerOrderOwnership`; tidak ada route
  alias/redirect tambahan.
- `POST /api/pesanan` membuat order QR berstatus `draft` beserta item dan
  reservasi stok dalam satu transaksi. Checkout ulang oleh sesi yang sama
  melepas reservasi dan menghapus draft sebelumnya; order non-draft tidak
  disentuh, dan kegagalan checkout baru me-rollback sehingga draft lama tetap
  ada.
- `POST /api/pesanan/{order}/pay/cash` dan `/pay/qris` mengonfirmasi draft:
  `draft → pending` dengan metode bayar terpilih lewat conditional update
  (`WHERE status = draft`). Konfirmasi bersamaan hanya menghasilkan satu
  pemenang; order non-draft mendapat 409.
- Draft tidak muncul di riwayat pelanggan, daftar/query kasir dan aktif,
  dashboard, export, Filament, maupun piutang. Halaman status dan QRIS untuk
  draft diarahkan kembali ke halaman "Pilih Cara Bayar".
- Draft yang ditinggalkan dihapus `DraftOrderReaper` setelah TTL reservasi +
  5 menit (reservasi aktif dilepas lebih dulu). Reaper berjalan oportunistik
  dari pembuatan order dan pembacaan ketersediaan menu, serta dari command
  terjadwal `stock:release-expired-reservations`.

## 4. Cookie sesi & proxy

- `SESSION_SECURE_COOKIE=true` untuk profil HTTPS (VPS/Vercel).
- `SESSION_SECURE_COOKIE=false` untuk profil LAN HTTP agar cookie tetap terkirim.
- `TRUSTED_PROXIES` diisi daftar IP proxy yang sah (pisahkan koma). Nilai kosong
  berarti tidak ada proxy yang dipercaya. Pengganti `trustProxies('*')`.

## 5. Bukti QRIS

- Bukti disimpan di disk privat `local` (`storage/app/private/qris-proofs`),
  bukan disk `public`.
- Kasir melihat bukti lewat URL bertanda tangan berumur 5 menit
  (`kasir.order.qris.proof`, middleware `signed`).
- Validasi unggahan: JPG/JPEG/PNG/WebP, maksimal 5 MB.
- Maksimal 3 pengunggahan ulang; file lama dihapus saat diganti.
- Lihat `docs/qris.md` untuk state machine.

## 6. Diskon

- Nama field pelanggan/kasir adalah `has_discount_access`.
- Diskon hanya memakai `menus.discounted_price` yang valid
  (`0 < discounted_price < price`). Server mengabaikan nilai tidak valid.
- Lihat `docs/discount.md`.

## 7. Katalog menu pelanggan

- Katalog pelanggan hanya mengirim kolom aman menu (`id`, `category_id`,
  `name`, `price`, `discounted_price`, `image`, `status`) dan tiga field
  ketersediaan; `cost_price`, resep/`menuIngredients`, dan data pemasok tidak
  pernah ikut.
- Cache `customer_menu` (300 detik) hanya menyimpan metadata kategori
  `{id, name, menu_count}` tanpa nested menu; katalog penuh tidak di-cache.
- `GET /pelanggan/menu` dan `GET /pelanggan/menu/data` memakai halaman 30
  menu aktif; filter `category`/`search` berjalan di server (wildcard LIKE
  di-escape). Query Inertia yang rusak disanitasi tanpa redirect loop;
  endpoint JSON mengembalikan 422 untuk filter tidak valid.
- `GET /pelanggan/menu/snapshot` menerima `ids` array atau daftar koma maksimal
  200 ID per request (klien memecah daftar lebih panjang), menolak input tidak
  valid dengan 422, dan hanya mengembalikan menu aktif yang diminta tanpa
  query kategori. Binding meja tetap hanya terjadi pada halaman menu
  (`meja`/`table`); endpoint data/snapshot tidak membawa payload meja.

## Risiko yang diterima sementara

Impersonasi lewat riwayat nomor telepon belum diberi rate limit sesuai keputusan
pemilik. Kontrol saat ini adalah identitas sesi server-side dan daftar order yang
dibuat sesi tersebut.
