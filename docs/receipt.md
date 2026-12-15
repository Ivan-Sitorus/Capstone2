# Public Receipt (Struk Pesanan)

Struk digital publik tanpa login, tanpa expiry, dan tanpa print/PDF.

## Route

```
GET /struk-pesanan/{receipt_token}
name: receipt.show-by-token
```

`receipt_token` adalah UUID v4 unik yang dibuat otomatis oleh `Order`
(`HasUuids`, `uniqueIds()` mengembalikan `receipt_token`). Token tidak pernah
kedaluwarsa dan tidak memakai signed URL. Route hanya ada di `routes/web.php`;
`routes/api.php` tidak diubah.

Controller: `App\Http\Controllers\ReceiptController::showByReceiptToken()`.
Method lama `show(string $orderCode)` sudah dihapus karena tidak dipakai.

## Isi struk

Halaman React `resources/js/features/receipt/pages/Show.tsx` (re-export
`resources/js/Pages/Receipt/Show.tsx`) menampilkan:

- Identitas cafe: logo, nama, header struk, alamat, telepon
- Nomor pesanan, waktu, pelanggan, meja, kasir, status
- Item: nama, jumlah, harga satuan, subtotal
- Subtotal, diskon (bila ada), total
- Metode pembayaran, jumlah dibayar, sisa, riwayat pembayaran (termasuk
  pembayaran bertahap untuk `pay_later`)
- Footer struk

Tone status struk: `submitted` dan `pending` memakai warning, `processing`
info, `completed` success, `cancelled`/`unpaid` danger. Styling memakai
primitive design system (`Card`, `Badge`, `MoneyText`, `PageTitle`, dll.) dan
CSS `receipt.css`.

## WhatsApp

Tombol WhatsApp dibangun **client-side**:

```
https://wa.me/<nomor>?text=<pesan ter-encode>
```

- Nomor diambil dari `cafe.whatsapp_number` (hasil normalisasi
  `cafe_whatsapp`, fallback `cafe_phone`; `08...` menjadi `62...`).
- Pesan berisi kode pesanan, nama cafe, total, dan URL struk
  (`receiptUrl`), lalu di-encode dengan `encodeURIComponent`.
- Tidak ada route ber-auth kasir yang dipanggil.
- Bila nomor belum diatur, tombol tidak dirender dan halaman menampilkan
  petunjuk untuk menghubungi kasir.

`App\Services\WhatsAppReceiptService` tetap dipakai oleh alur kasir lama dan
kontrak encoding-nya diuji bersama halaman publik.

## Props Inertia

| Prop | Keterangan |
|---|---|
| `order` | Data pesanan, item, status, pembayaran |
| `cafe` | Profil cafe + `receipt_title`, `receipt_header`, `receipt_footer` |
| `receiptUrl` | URL absolut struk |

## Test

```bash
vendor/bin/phpunit -c phpunit.xml tests/Feature/Receipt
```

Test mencakup akses tanpa auth, resolusi UUID v4, token tidak dikenal (404),
tidak ada expiry setelah 10 tahun, link WhatsApp memuat URL struk ter-encode,
nomor kosong, dan rincian pembayaran `pay_later`.
