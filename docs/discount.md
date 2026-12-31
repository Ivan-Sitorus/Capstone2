# Diskon Menu

- Field input pelanggan/kasir: `has_discount_access` (boolean). Pelanggan boleh
  mencentang sendiri; kasir juga boleh mencentang untuk pesanan kasir. Untuk
  pelanggan, nilai di Laravel session (`CustomerSession::DISCOUNT_KEY =
  'customer_discount_access'`, `bindDiscountAccess(bool)`, `discountAccess():
  ?bool`) adalah kanonik saat checkout dengan aturan fallback persis:
  (a) bila `CustomerSession::hasIdentity()` true (nama + phone valid 10–15
  digit), `customer_name` dan `phone` **selalu** dari server (payload
  diabaikan); `has_discount_access` payload ditimpa hanya bila
  `discountAccess() !== null` (eksplisit `false` dipertahankan); (b) bila
  identity server ada tetapi `discountAccess()` null, `has_discount_access`
  payload menjadi fallback dan di-bind ke session; (c) bila identity server
  tidak ada, payload `customer_name`/`phone` dan `has_discount_access` dipakai
  dan di-bind (API/test/backward compatibility).
- Sumber harga diskon hanya `menus.discounted_price`. Admin mengisinya di form
  menu dan server memvalidasi `0 < discounted_price < price`.
- Backend memakai `Menu::priceFor($hasDiscountAccess)`: diskon diterapkan hanya
  bila akses diskon aktif **dan** `discounted_price` valid. Selain itu harga
  normal dipakai.
- Nama lama `is_mahasiswa`, `student_price`, `is_student_discount`, dan
  `cashback` sudah dihapus dari source code, seeder, dan UI.
- Label UI: "Punya akses diskon" dan "Harga diskon".
