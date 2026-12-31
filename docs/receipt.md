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
Kepemilikan dihitung server-side: `isOwner = CustomerSession::owns($order)`
(ownership = order id yang diingat sesi atau sesi dengan nomor telepon yang
cocok); publik tidak pernah menerima aksi/back pemilik. Shared prop `customer`
hanya dikirim pada route `customer.*`; halaman `/pesanan/{order}` tidak
menerimanya dan tidak melakukan sync identity client. Owner bekerja setelah
server session sync lewat halaman pelanggan (Identity/Menu/Cart/History).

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
  - Seluruh navigasi pemilik hanya ada di bottom action
    `.receipt-page__actions`; blok/tombol back di atas halaman
    (`.receipt-page__top`/`.receipt-page__back`) sudah dihapus beserta CSS dan
    impor `Link`/`ChevronLeft`.
  - Banner/aksi kondisional bottom-only:
    - `submitted`/menunggu (`isAwaitingConfirmation`): primary **Kembali ke
      Riwayat** ke `/pelanggan/riwayat`; secondary opsional
      **Upload Bukti Pembayaran (opsional)** ke
      `/pelanggan/pesanan/{order}/pembayaran/qris` hanya bila QRIS belum
      diterima, `qrisProofEnabled=true`, dan belum `proof_submitted` (bila flag
      false tombol opsional disembunyikan); `proof_submitted` menampilkan
      catatan "Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.".
    - rejected QRIS + `qrisProofEnabled=true`: primary **Upload Ulang Bukti**,
      lalu secondary **Kembali ke Riwayat**.
    - rejected QRIS + `qrisProofEnabled=false`: primary **Kembali ke Riwayat**
      dengan deskripsi banner `Hubungi kasir untuk bantuan lebih lanjut.`.
    - `completed`: primary **Pesan Lagi** (menu), lalu secondary **Kembali ke
      Riwayat**.
    - `cancelled`: primary **Kembali ke Riwayat** tanpa banner "Pesanan
      Dibatalkan" (hanya baris Status + notice **Alasan** opsional bila ada
      `rejection_note`).
    - accepted `pending`/`processing`/`unpaid`/default: **Lihat Riwayat**.
  - Heading penolakan dan notice **Alasan** tetap tampil untuk publik maupun
    pemilik untuk bukti ditolak atau pembatalan yang memiliki `rejection_note`.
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
tidak dikenal/ID numerik (404), payload tanpa `receipt_token`/`receipt_footer`,
tanpa `phone` (`missing('order.phone')`), dan tanpa shared prop `customer`
(`missing('customer')`; response body tidak memuat phone yang terikat di sesi),
`isOwner` menjadi true untuk order phone lama setelah identity sync, default
`qrisProofEnabled=true`
dan `whatsappShareEnabled=true`, flag `qris_proof`/`receipt_whatsapp` low
(halaman publik tetap 200, share/aksi tersembunyi, fallback rejected), `isOwner`
untuk sesi pemilik, draft pemilik redirect vs publik 404, route lama
`/struk-pesanan` dan status pelanggan 404, WhatsApp dengan/tanpa nomor, serta
rincian pembayaran `pay_later`. Test frontend/Playwright mencakup tampilan
publik read-only (tanpa back/aksi pemilik/polling/footer, catatan luar tetap,
opsional share WhatsApp sesuai flag+nomor), tidak ada top back
(`.receipt-page__top`/`.receipt-page__back`), navigasi pemilik bottom-only,
primary awaiting **Kembali ke Riwayat**, secondary
**Kembali ke Riwayat** pada rejected/completed, fallback rejected saat flag
QRIS off, tautan **Detail** riwayat ke `/pesanan/{public_id}`, ukuran `No.
Pesanan`, padding baris 5px, spacing mobile kartu keranjang, serta regresi QRIS
draft-before-upload/back-ke-Choose.

Verifikasi lokal terbaru 2026-12-31: PHPUnit **1728 test / 21345 assertion**
(6 skipped, memory 06:27.829, 232.50 MB, `4c2486fd`; final file-DB clean rerun
05:17.365, 232.50 MB, `4c2486fd`; sebelumnya 1715/21207 di `490eea64` memory
06:15.446/final file-DB 06:19.664 historis, 1697/20990 di `af876b6e`,
1697/20989 di `4d566515`/`70b0f382`, 1690/20832 di `3dad9df7` dan 1688/20784
di `54499965` historis; file-DB `c92ff373` 07:28.716 historis); Vitest
**390 test / 34 file** (`4c2486fd`, 58.87s; parallel final run 81.08s
historical; typecheck pass; previous 367/34 di `490eea64` 50.42s historis,
333/32 di `af876b6e` 67.66s historis; 328/32 di `452ba01e` historis);
Playwright Chromium **116/116** (`4c2486fd`, 8.3m final rerun clean; run
paralel pertama 115/116 timeout screenshot visual 5000ms baseline
byte-identical; targeted subset 9 passed; no spec/baseline changes; CSS budget
20,540 B gzip; tidak ada baseline berubah; sebelumnya 116/116 di `4391f76e`
5.7m historis, 114/114 di `67f3921a` historis).
