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
`profile.capability:receipt` (tanpa `feature:receipt_whatsapp`); flag
`receipt_whatsapp` hanya mengatur visibilitas tautan/share WhatsApp dan tidak
mematikan halaman publik. Tidak memakai signed URL dan tidak kedaluwarsa.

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
| `order` | Data pesanan: `id`, `public_id`, `order_code`, `status`, `status_label`, `payment_method`, `payment_label`, `total_amount`, `paid_amount`, `remaining_amount`, `subtotal`, `discount`, `customer_name`, `created_at`, `cashier_name`, `table_number` (`number \| null`), `qris_status`, `rejection_note`, `items`, `payments` (termasuk `payment_method: PaymentMethod \| null`); **tanpa** `receipt_token` dan **tanpa** `phone` (PII pelanggan tidak diekspos di payload publik) |
| `cafe` | Profil cafe + `receipt_title`, `receipt_header`; **tanpa** `receipt_footer` |
| `receiptUrl` | URL absolut struk: accessor `Order::receipt_url` → `/pesanan/{public_id}` |
| `isOwner` | `true` bila sesi pelanggan memiliki pesanan; `false` untuk tampilan publik |
| `qrisProofEnabled` | Top-level `Feature::enabled('qris_proof')`; mengatur visibilitas aksi unggah opsional/unggah ulang dan copy fallback bukti ditolak |
| `whatsappShareEnabled` | Top-level `Feature::enabled('receipt_whatsapp')`; bersama `cafe.whatsapp_number` mengatur visibilitas bagian/tombol share WhatsApp |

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
- Bagian/tombol WhatsApp hanya bila `whatsappShareEnabled` true **dan**
  `cafe.whatsapp_number` diatur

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
  aksi pemilik, polling, teks polling, rekonsiliasi keranjang, atau navigasi
  pelanggan. Satu-satunya aksi opsional yang dapat tampil di publik adalah
  tombol/bagian share WhatsApp (`wa.me`) bila `whatsappShareEnabled=true` dan
  `cafe.whatsapp_number` diatur. Banner/notice status (termasuk heading dan
  alasan penolakan bila ada) tetap tampil sebagai informasi. `completed`/
  `cancelled` tidak menampilkan banner menunggu dan tidak melakukan polling;
  baris Status di struk tetap ada.
- **Pemilik (`isOwner=true`)**:
  - Tautan **Kembali** ke `/pelanggan/riwayat`.
  - Banner/aksi kondisional: status menunggu menampilkan **Oke** ke Riwayat;
    QRIS belum diterima dan belum `proof_submitted` menampilkan **Upload Bukti
    Pembayaran (opsional)** ke `/pelanggan/pesanan/{order}/pembayaran/qris`
    hanya bila `qrisProofEnabled=true` (bila false tombol opsional
    disembunyikan); `proof_submitted` menampilkan catatan "Bukti pembayaran
    sudah dikirim. Menunggu verifikasi kasir."; bukti ditolak menampilkan
    **Upload Ulang Bukti** bila `qrisProofEnabled=true`, sedangkan bila
    `qrisProofEnabled=false` menampilkan fallback **Kembali ke Riwayat** dengan
    deskripsi banner `Hubungi kasir untuk bantuan lebih lanjut.`; heading
    penolakan dan notice **Alasan** tetap tampil untuk publik maupun pemilik;
    `pending` accepted/`processing` menampilkan **Lihat Riwayat**; `completed`
    menampilkan **Pesan Lagi** (menu); `cancelled` menampilkan **Kembali ke
    Riwayat** tanpa banner "Pesanan Dibatalkan" (hanya baris Status + notice
    **Alasan** opsional bila ada `rejection_note`); notice **Alasan** tampil
    untuk bukti ditolak atau pembatalan yang memiliki `rejection_note`.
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
  `whatsappShareEnabled` (`Feature::enabled('receipt_whatsapp')`) true **dan**
  `cafe.whatsapp_number` diatur; bila flag false atau nomor belum diatur,
  section tidak dirender dan tidak ada teks petunjuk tambahan. Saat dirender,
  tombol tersedia untuk tampilan publik maupun pemilik (satu-satunya aksi
  opsional di tampilan publik).

`App\Services\WhatsAppReceiptService` tetap dipakai oleh alur kasir lama dan
kontrak encoding-nya diuji bersama halaman publik.

## Test

```bash
vendor/bin/phpunit -c phpunit.xml tests/Feature/Receipt
```

Test mencakup akses publik tanpa auth, resolusi UUID v4 (`public_id`), UUID
tidak dikenal/ID numerik (404), payload tanpa `receipt_token`/`receipt_footer`
dan tanpa `phone` (`missing('order.phone')`), default `qrisProofEnabled=true`
dan `whatsappShareEnabled=true`, flag `qris_proof`/`receipt_whatsapp` low
(halaman publik tetap 200, share/aksi tersembunyi, fallback rejected), `isOwner`
untuk sesi pemilik, draft pemilik redirect vs publik 404, route lama
`/struk-pesanan` dan status pelanggan 404, WhatsApp dengan/tanpa nomor, serta
rincian pembayaran `pay_later`. Test frontend/Playwright mencakup tampilan
publik read-only (tanpa back/aksi pemilik/polling/footer, catatan luar tetap,
opsional share WhatsApp sesuai flag+nomor), aksi pemilik dan fallback rejected
saat flag QRIS off, tautan **Detail** riwayat ke `/pesanan/{public_id}`, ukuran
`No. Pesanan`, padding baris 5px, dan spacing mobile kartu keranjang.

Verifikasi lokal terbaru 2026-12-31: PHPUnit **1690 test / 20832 assertion**
(6 skipped, memory 04:44.708, 230.50 MB, `3dad9df7`; file-DB terakhir 07:28.716
di `c92ff373` historis; sebelumnya 1688/20784 di `54499965` historis); Vitest
**328 test / 32 file** (`452ba01e`, sebelum `54499965` dan PHP/test/docs-only
`3dad9df7`, unchanged); Playwright Chromium **114/114** (`987b0b7b`, sebelum
`54499965`/`3dad9df7`, unchanged; CSS budget 20,602 B gzip).
