# Halaman Pesanan / Struk (Receipt/Show)

Halaman pesanan/struk terpadu untuk pemilik pesanan dan tautan publik. Tanpa
login, tanpa expiry, dan tanpa print/PDF; satu halaman menggantikan struk publik
lama dan halaman status pelanggan lama.

## Route

```
GET /pesanan/{order}
name: order.show
```

`order` di-resolve dari `public_id` UUID v4 36 karakter (`App\Support\PublicId`,
`generate()` memakai `Str::uuid()`, `isValid()` memakai `Str::isUuid()`;
`public_id` dipakai di 14 tabel bisnis). Kolom/token struk terpisah
(`receipt_token`) sudah dihapus dari schema, model, fillable, retry, route,
seed, factory, test, offline, dan operasi; tidak ada URL legacy
`/struk-pesanan/{token}` maupun route `receipt.show-by-token`.

Route hanya ada di `routes/customer-web.php` dengan middleware
`profile.capability:receipt`; `feature:receipt_whatsapp` hanya mengatur
tautan/share WhatsApp dan tidak mematikan halaman publik. Tidak memakai signed
URL dan tidak kedaluwarsa.

Controller: `App\Http\Controllers\ReceiptController::show(Order $order)`
merender Inertia `Receipt/Show` (halaman fitur
`resources/js/features/receipt/pages/Show.tsx`, re-export
`resources/js/Pages/Receipt/Show.tsx`).

- Pemilik yang membuka pesanan masih `draft` diarahkan ke halaman pilih
  pembayaran (`/pelanggan/pesanan/{order}/pembayaran`, `customer.payment.choose`).
- Publik yang membuka pesanan `draft` mendapat **404**.
- `isOwner` dihitung server-side dengan `CustomerSession::owns($order)`.

## Props Inertia

| Prop | Keterangan |
|---|---|
| `order` | Data pesanan: `id`, `public_id`, `order_code`, `status`, `status_label`, `payment_method`, `payment_label`, `total_amount`, `paid_amount`, `remaining_amount`, `subtotal`, `discount`, `customer_name`, `phone`, `created_at`, `cashier_name`, `table_number`, `qris_status`, `rejection_note`, `items`, `payments`; **tanpa** `receipt_token` |
| `cafe` | Profil cafe + `receipt_title`, `receipt_header`; **tanpa** `receipt_footer` |
| `receiptUrl` | URL absolut struk: accessor `Order::receipt_url` → `/pesanan/{public_id}` |
| `isOwner` | `true` bila sesi pelanggan memiliki pesanan; `false` untuk tampilan publik |

## Isi struk

Halaman standalone `.app-shell.receipt-page` (tanpa layout/navigasi pelanggan)
menampilkan:

- Identitas cafe: logo, nama/judul struk, header struk, alamat, telepon
- Nomor pesanan, waktu, pelanggan, meja, kasir, **Status** (baris Status selalu
  dirender, termasuk saat `completed`/`cancelled`)
- Item: nama, jumlah, harga satuan, subtotal
- Subtotal, diskon (bila ada), total
- Metode pembayaran, jumlah dibayar, sisa, riwayat pembayaran (termasuk
  pembayaran bertahap untuk `pay_later`)
- Tombol WhatsApp hanya bila `cafe.whatsapp_number` diatur

Footer struk sudah dihapus end-to-end: tidak ada setting/seed/admin field/
rebrand/controller/blade/CSS/tipe/test untuk footer; dua baris footer
("Terima kasih telah berbelanja" dan "MinePOS · ORD-...") tidak lagi
dirender. Catatan luar tetap ada: **"Struk digital ini dapat dibuka kapan saja
melalui tautan yang sama."**

Detail visual:

- Nilai `No. Pesanan` memakai ukuran dan ketebalan yang sama dengan nilai
  metadata lain (bukan `strong`).
- `.receipt-row` dan `.receipt-payment` memakai padding vertikal 5px.
- Section terakhir tidak memberi garis bawah; kelas footer/`receipt__code`
  sudah dihapus.

Tone status struk: `submitted` dan `pending` warning, `processing` info,
`completed` success, `cancelled`/`unpaid` danger. Styling memakai primitive
design system (`Card`, `Button`, `MoneyText`, `PageTitle`, dll.) dan CSS
`resources/css/features/customer/receipt.css`.

## Publik vs pemilik

- **Publik (`isOwner=false`)**: read-only. Tidak ada tautan kembali, tombol
  aksi, polling, teks polling, rekonsiliasi keranjang, atau navigasi pelanggan.
  Banner/notice status (termasuk alasan penolakan bila ada) tetap tampil
  sebagai informasi. `completed`/`cancelled` tidak menampilkan banner menunggu
  dan tidak melakukan polling; baris Status di struk tetap ada.
- **Pemilik (`isOwner=true`)**:
  - Tautan **Kembali** ke `/pelanggan/riwayat`.
  - Banner/aksi kondisional: status menunggu menampilkan **Oke** ke Riwayat;
    QRIS belum diterima dan belum `proof_submitted` menampilkan **Upload Bukti
    Pembayaran (opsional)** ke `/pelanggan/pesanan/{order}/pembayaran/qris`;
    `proof_submitted` menampilkan catatan "Bukti pembayaran sudah dikirim.
    Menunggu verifikasi kasir."; bukti ditolak menampilkan **Upload Ulang
    Bukti**; `pending` accepted/`processing` menampilkan **Lihat Riwayat**;
    `completed` menampilkan **Pesan Lagi** (menu); `cancelled` menampilkan
    **Kembali ke Riwayat**; notice **Alasan** tampil untuk bukti ditolak atau
    pembatalan yang memiliki `rejection_note`.
  - Polling 15 detik (`usePoll(15_000, { only: ['order'] })`, teks "Halaman ini
    otomatis update setiap 15 detik") hanya berjalan untuk pemilik pada status
    aktif dan bukan bukti ditolak; berhenti untuk `completed`, `cancelled`, dan
    bukti ditolak.
  - Rekonsiliasi keranjang (`reconcilePendingOrder`) hanya berjalan untuk
    pemilik.

## Akses dari Riwayat

- `CustomerOrderController::history()` mengirim `receipt_url` (accessor
  `Order::receipt_url` → `/pesanan/{public_id}`) pada setiap baris riwayat.
- Tombol **Detail** pada `HistoryCard` adalah tautan ke halaman tersebut di tab
  yang sama; modal struk sudah dihapus beserta CSS `.receipt-modal*`.
- Riwayat memakai filter status server-side (`status=all|pending|processing|completed`,
  `pending` = `submitted` + `pending`, draft selalu dikecualikan, 10 baris per
  halaman, query string dipertahankan) dan `Pagination` DS `.ds-pagination*`.

## WhatsApp

Tombol WhatsApp dibangun **client-side**:

```
https://wa.me/<nomor>?text=<pesan ter-encode>
```

- Nomor diambil dari `cafe.whatsapp_number` (hasil normalisasi
  `cafe_whatsapp`, fallback `cafe_phone`; `08...` menjadi `62...`).
- Pesan berisi kode pesanan, nama cafe, total, dan URL struk
  (`receiptUrl` → `/pesanan/{public_id}`), lalu di-encode dengan
  `encodeURIComponent`.
- Tidak ada route ber-auth kasir yang dipanggil.
- Bagian WhatsApp (termasuk tombol) hanya dirender bila
  `cafe.whatsapp_number` diatur; bila belum diatur, section tidak dirender dan
  tidak ada teks petunjuk tambahan.

`App\Services\WhatsAppReceiptService` tetap dipakai oleh alur kasir lama dan
kontrak encoding-nya diuji bersama halaman publik.

## Test

```bash
vendor/bin/phpunit -c phpunit.xml tests/Feature/Receipt
```

Test mencakup akses publik tanpa auth, resolusi UUID v4 (`public_id`), UUID
tidak dikenal/ID numerik (404), payload tanpa `receipt_token`/`receipt_footer`,
`isOwner` untuk sesi pemilik, draft pemilik redirect vs publik 404, route lama
`/struk-pesanan` dan status pelanggan 404, WhatsApp dengan/tanpa nomor, serta
rincian pembayaran `pay_later`. Test frontend/Playwright mencakup tampilan
publik read-only (tanpa back/aksi/polling/footer, catatan luar tetap), aksi
pemilik, tautan **Detail** riwayat ke `/pesanan/{public_id}`, ukuran
`No. Pesanan`, dan padding baris 5px.
