# Kontrak fallback admin-lite (Android)

Status: **draft** — kontrak keputusan; ambang 3 GB di §7 masih proposal dan
memerlukan sign-off Product, QA, Android, dan Tech Lead sebelum P7-05.
Pemilik: Filament Engineer + Product. Terakhir diverifikasi: 2026-12-08.

Dokumen ini adalah **kontrak keputusan**, bukan implementasi. Tidak ada route,
resource, widget, atau komponen admin-lite yang dibuat oleh P3-07. Implementasi
baru boleh dimulai setelah P7-05 membuktikan bahwa performance gate Filament
gagal (atau setelah gate keras lain di §7.3 menyala), dan setelah kontrak ini
disetujui. Sampai saat itu `android.filament` tetap `true` dan
`android.admin_lite` tetap `false`; panel Filament whitelist adalah satu-satunya
permukaan admin Android.

Rujukan keputusan: plan [`minepos-sqlite-modernization.md`](../plan/minepos-sqlite-modernization.md)
§5.3 (capability), §7.3 butir 8–9 (performance gate dan fallback), §8.4
(whitelist Android), dan baris P3-07. ADR terkait:
[ADR-0009](../adr/0009-filament-whitelist-admin-lite.md). Profil dan matriks
capability current ada di [`profiles.md`](profiles.md).

## 1. Batas dan prinsip

1. Berlaku hanya untuk `APP_PROFILE=android`. VPS dan Vercel tidak pernah
   memakai `admin_lite`; keduanya tetap memakai Filament penuh.
2. `filament` dan `admin_lite` saling eksklusif. Keduanya `true` adalah error
   boot, bukan pilihan konfigurasi.
3. Fallback menggantikan **permukaan admin**, bukan aplikasi kasir. Layar kasir
   React/Inertia (`/kasir/*`) tetap utuh dan tidak diduplikasi di admin-lite.
4. Cut list tetap 404. Tidak ada route yang didaftarkan lalu menolak dengan 403,
   tidak ada redirect ke halaman "fitur dinonaktifkan", dan tidak ada UI
   tersembunyi yang masih bisa dipanggil.
5. Data tidak dihapus dan tidak dimigrasikan saat fallback. Yang berubah hanya
   registrasi route dan panel.
6. Tidak ada implementasi ganda sebelum gate gagal: selama `filament=true`,
   route admin-lite tidak boleh ada.

## 2. Baseline terukur (bukan hasil P7-05)

Angka di bawah adalah baseline perangkat, bukan klaim lulus/gagal performance
gate. P7-05 belum dijalankan dan dokumen ini tidak menyatakan P7-05 PASS atau
FAIL.

| Fakta | Nilai | Sumber |
|---|---|---|
| Perangkat | Samsung SM-T225, Android 14 (SDK 34), arm64-v8a, 1340×800 | P7-04 device |
| RAM | 2.82 GB; ±792 MB bebas saat idle | P7-04 device |
| Build yang diukur | debug (`versionName=DEBUG`, `versionCode=1`) | P7-04 device |
| Halaman admin Android | 14 respons `200`; render PHP 237–362 ms; HTML 88–162 KB | P7-04 device |
| Error GD/imagick/exif di permukaan Android | tidak ada pada 14 halaman yang diprobe | P7-04 device |
| PSS setelah dashboard | 302.886 KB (±300 MB), RSS 364.203 KB | P7-04c |
| Cold start debug | activity ±3,8 s; HTTP `200` pertama ±59 s karena re-ekstraksi bundle | P7-04 device |
| Cold start release | **belum diukur** | — |

Konsekuensi: angka debug tidak boleh dipakai sebagai input gate. P7-05 wajib
memakai APK release yang sudah terpasang dan sudah melewati ekstraksi pertama.

## 3. Permukaan Filament Android saat ini

Sumber: `app/Providers/Filament/AdminPanelProvider.php` (konstanta
`ANDROID_RESOURCES`, `ANDROID_PAGES`, `ANDROID_WIDGETS`) dan
`APP_PROFILE=android php artisan route:list --json`. Route yang terdaftar:
**16 GET route admin**, 11 di antaranya tanpa parameter record dan 5 memerlukan
record. Tidak ada route create/edit Filament terpisah; edit menu/kategori/stok
memakai modal action di halaman list.

### 3.1 Resource terdaftar

| Resource | Route index | Route tambahan | Kolom | Beban per halaman | Paginasi |
|---|---|---|---:|---|---|
| `CategoryResource` | `GET /admin/kategori-menu` | — | 2 | `counts('menus')`; edit/delete modal | default 10 |
| `MenuResource` | `GET /admin/menu` | — | 7 | 1 query hitung status + 1 query opsi bahan + availability batch untuk record halaman; edit modal dan toggle status | 30 (allowlist 30/40/50) |
| `StockResource` | `GET /admin/bahan-baku` | `GET /admin/bahan-baku/{record}/batch`, `/history`, `/riwayat-bayar` | 6 | 2 query berkorelasi per baris (total stok dan expiry terdekat) + filter subquery; edit/delete modal | default 10 |
| `StockAdjustmentResource` | `GET /admin/penyesuaian-stok` | — | 7 | eager `ingredient`/`reportedBy`; delete mengembalikan stok | default 10 |
| `ReceivableResource` | `GET /admin/piutang` | `GET /admin/piutang/{record}/pembayaran` | 7 | eager `cashier`/`orderPayments`; sum per baris; detail modal | default 10 |
| `OrderResource` | `GET /admin/pesanan` | — | 7 | eager `items.menu` (tidak dipakai kolom list); detail modal | default 10 |
| `CashierHistoryResource` | `GET /admin/riwayat-kasir` | `GET /admin/riwayat-kasir/{record}` | 5 | 1 query hitung order per baris (N+1) | default 10 |

Halaman record Stock yang ikut terdaftar:

| Halaman | Route | Beban |
|---|---|---|
| `ManageBatches` | `GET /admin/bahan-baku/{record}/batch` | 9 kolom; eager `batchPayments`; create/edit/delete batch (form terberat di whitelist); default 10 |
| `ViewStockHistory` | `GET /admin/bahan-baku/{record}/history` | 6 kolom; resolusi referensi dapat memanggil `StockAdjustment::find` per baris; 3 detail action; default 10 |
| `RiwayatBayarBatch` | `GET /admin/bahan-baku/{record}/riwayat-bayar` | header batch + tabel pembayaran; aksi bayar/void; default 10 |
| `RiwayatBayar` (receivable) | `GET /admin/piutang/{record}/pembayaran` | header order + tabel pembayaran; aksi bayar/void; default 10 |

### 3.2 Page terdaftar

| Page | Route | Beban |
|---|---|---|
| `Dashboard` | `GET /admin` | 5 widget; filter tanggal default 7 hari; ±12–15 query agregat; tanpa polling |
| `CafeProfileSettingsPage` | `GET /admin/identitas-cafe` | form teks; `logo_path`/`hero_path` hidden karena `image_upload=false`; ringan |
| `AboutSettingsPage` | `GET /admin/tentang-aplikasi` | statis; ringan |
| `DataminingSnapshotPage` | `GET /admin/snapshot-data-mining` | read-only; 1 run + payload; dibatasi 8 tabel/20 baris per tabel/60 baris total/8 kolom; tanpa chart/polling |

### 3.3 Widget yang dimuat di dashboard

| Widget | Tipe | Query/data | Polling |
|---|---|---|---|
| `DashboardStatsWidget` | 4 stat | 2 query order + 1 query bahan dengan `withSum` + 1 query batch kedaluwarsa | tidak |
| `PenjualanChartWidget` | line chart | 2 query agregat (periode current + previous), 2 dataset | tidak |
| `PemakaianBahanBakuWidget` | line chart | 2 query pemakaian + query opsi bahan/unit, 2 dataset | tidak |
| `TopMenuWidget` | bar chart | 1 query agregat top 10 + eager menu | tidak |
| `TopBahanBakuWidget` | bar chart | 1 query agregat biaya top 10 | tidak |

Polling hanya ditemukan di widget mining dan `ExportReports`; keduanya tidak
terdaftar di Android. Tidak ada `pollingInterval` pada lima widget di atas.
Route `GET /filament/imports/{import}/failed-rows/download` masih terdaftar
secara global oleh Filament walaupun bukan halaman panel; route ini juga harus
hilang saat panel tidak didaftarkan.

## 4. Layar yang dipertahankan

Minimum viable untuk menjalankan kafe di Android: ringkasan penjualan hari ini,
stok/inventori read-only, dan menu read + edit terbatas. Tidak ada layar lain.
Tiga layar ini adalah **pengganti**, bukan tambahan, bagi panel Filament.

| Layar | Route usulan | Mode | Kolom/field maksimum | Paginasi | Query | Polling |
|---|---|---|---|---:|---|---|
| Ringkasan penjualan hari ini | `GET /admin-lite` | read-only | 2 angka | — | 1 query agregat order hari ini | tidak |
| Stok & inventori | `GET /admin-lite/stok` | read-only | 5 kolom | tetap 25 baris | 1 query list + 2 subquery per baris (masih dalam batas 25) | tidak |
| Menu | `GET /admin-lite/menu` | read + edit terbatas | 4 kolom | tetap 25 baris | 1 query list + 1 query opsi kategori | tidak |
| Form edit menu | `GET /admin-lite/menu/{menu}/edit`, `PUT /admin-lite/menu/{menu}` | update saja | 4 field | — | 1 query record + 1 query opsi kategori | tidak |

### 4.1 Ringkasan penjualan hari ini

- Hanya dua angka: total penjualan hari ini dan jumlah transaksi hari ini.
- "Hari ini" memakai batas hari `Asia/Jakarta` yang sudah dipakai aplikasi
  (`BusinessTime`), bukan tanggal perangkat mentah.
- Tidak ada date-range picker, grafik, perbandingan periode sebelumnya, top
  menu, top bahan, atau widget agregat.
- Satu query agregat `SUM`/`COUNT` untuk order hari ini; tidak ada query per
  widget.
- Tidak ada polling atau auto-refresh. Data diperbarui saat navigasi/refetch
  manual.

### 4.2 Stok dan inventori (read-only)

- Maksimum 5 kolom: nama bahan, total stok, unit, expiry terdekat, status
  (rendah/kedaluwarsa/normal). Tidak ada kolom batch_mode, harga, atau aksi.
- Paginasi server-side tetap **25 baris**; tidak ada pilihan ukuran halaman.
- Pencarian nama bahan; maksimum satu filter (stok rendah). Tidak ada filter
  bertingkat atau agregat filter.
- Read-only: tidak ada create/edit/delete batch, adjustment, atau movement.
  Penerimaan dan penyesuaian stok tetap dilakukan di Filament penuh pada
  VPS/Vercel; ini konsekuensi operasional yang harus disetujui Product.
- Query list dibatasi ke halaman: total stok dan expiry terdekat dihitung untuk
  25 record, bukan seluruh tabel.

### 4.3 Menu (read + edit terbatas)

- List maksimum 4 kolom: nama, kategori, harga, status. Kolom `available_servings`
  (perhitungan stok) **tidak** dipakai di lite karena biaya agregatnya.
- Paginasi server-side tetap **25 baris**; pencarian nama dan satu filter status.
- Edit hanya 4 field: nama, kategori (pilih yang ada; tidak bisa membuat
  kategori), harga, status aktif/nonaktif.
- Tidak ada create/delete menu, upload gambar, `cost_price`, `discounted_price`,
  editor resep/ingredients, atau relation manager.
- Form memakai route model binding `public_id`, CSRF, dan policy `update` yang
  sama dengan resource Filament.

### 4.4 Shell dan akses

- Shell admin-lite hanya berisi tiga tautan: Ringkasan, Stok, Menu. Tidak ada
  sidebar Filament, widget, badge notifikasi, atau pencarian global.
- Auto-login owner Android yang sama (`AndroidOwnerLogin`) dipakai untuk
  `/admin-lite/*`; tidak ada halaman login, reset password, atau logout admin.
- Semua route admin-lite memakai middleware `profile.capability:admin_lite`.
  Jika route terdaftar tetapi capability berubah menjadi `false`, middleware
  mengembalikan 404 (fail closed), bukan 403.
- Renderer tidak boleh mem-boot panel Filament atau Livewire. Admin-lite boleh
  memakai Blade polos atau shell React yang sudah ada, tetapi tanpa aset
  Filament, tanpa chart library, dan tanpa polling.

## 5. Yang dipotong dan perilakunya

Saat `admin_lite=true`, **seluruh** permukaan Filament Android di §3 dipotong,
termasuk yang saat ini masuk whitelist. Yang tetap ada hanya tiga layar §4.

| Permukaan yang dipotong | Route/komponen | Perilaku |
|---|---|---|
| Panel Filament dan semua resource/page/widget | seluruh `/admin/*`, termasuk 7 resource, 4 page, 5 widget, dan halaman record | route tidak terdaftar; `404` |
| Kategori, stock adjustment, receivable, order, cashier history | `/admin/kategori-menu`, `/admin/penyesuaian-stok`, `/admin/piutang*`, `/admin/pesanan`, `/admin/riwayat-kasir*` | `404`; alur order/piutang tetap di `/kasir/*` |
| Batch dan riwayat stok | `/admin/bahan-baku/{record}/batch`, `/history`, `/riwayat-bayar` | `404`; stok hanya read-only di lite |
| Pengaturan cafe, tentang, snapshot mining | `/admin/identitas-cafe`, `/admin/tentang-aplikasi`, `/admin/snapshot-data-mining` | `404` |
| Export, receipt settings, user, QR meja, mining run | route yang sudah cut di P3-06 | tetap `404` |
| Widget mining dan `AccountWidget` | 22 widget mining + account | tidak dimuat; tidak ada aset chart |
| Route import Filament | `/filament/imports/{import}/failed-rows/download` | `404` karena panel tidak didaftarkan |

Aturan cut:

1. Route **tidak terdaftar** saat provider/route loader menentukan
   `admin_lite`; permintaan ke URL lama menjadi 404 biasa.
2. Middleware `profile.capability` adalah lapisan kedua: bila route masih
   terdaftar karena drift konfigurasi, hasilnya tetap 404.
3. Tidak ada 403, 401, 302 ke login, atau halaman "fitur tidak tersedia".
4. Bookmark lama tidak diarahkan ke `/admin-lite`; bookmark tersebut 404.
5. Cut tidak menghapus data. Tabel dan `public_id` (UUID v4) tetap ada;
   `receipt_token` sudah dihapus.
6. `/kasir/*` tidak berubah dan tidak menjadi bagian dari kontrak ini.

## 6. Saklar capability `filament` vs `admin_lite`

Sumber kebenaran adalah `config/profiles.php`; pembaca tunggal adalah
`App\Profiles\ProfileManager`. Tidak ada call site yang boleh membaca
`env('APP_PROFILE')` atau `env('*_PROFILE')`.

| Kondisi `android.filament` | `android.admin_lite` | Hasil | Status |
|---:|---:|---|---|
| `true` | `false` | panel Filament whitelist (§3) | current sampai P7-05 |
| `false` | `true` | hanya tiga layar admin-lite (§4); seluruh `/admin/*` 404 | fallback setelah gate gagal |
| `true` | `true` | boot gagal | invalid, sudah divalidasi `ProfileManager` |
| `false` | `false` | tidak ada permukaan admin; kasir tetap | hanya "cashier-only" eksplisit setelah fallback juga gagal |

VPS dan Vercel selalu `filament=true`, `admin_lite=false`.

### 6.1 Titik baca yang mengikat

| Keputusan | Dibaca di | Mekanisme |
|---|---|---|
| Validasi matriks | `app/Profiles/ProfileManager.php` | 13 key wajib boolean; `filament && admin_lite` melempar `RuntimeException` |
| Registrasi panel | `app/Providers/Filament/AdminPanelProvider.php` | bila `Capability::Filament` false, panel dan seluruh route/resource/widget Filament tidak didaftarkan |
| Registrasi route lite | route loader Android (di `bootstrap/app.php` atau `routes/web.php`) | hanya bila `Capability::AdminLite` dan `isAndroid()`; setiap route memakai `profile.capability:admin_lite` |
| Navigasi lite | layout admin-lite | tiga tautan tetap; tidak membaca daftar resource Filament |
| Pemeriksaan CLI | `app/Console/Commands/ProfileCheck.php` | matriks ekspektasi harus menerima dua mode Android yang valid; saat ini masih mengunci `filament=true`/`admin_lite=false` dan wajib diperbarui bersamaan dengan fallback |

Status implementasi per 2026-12-08: validasi mutual-exclusion di
`ProfileManager` sudah ada; guard registrasi panel di `AdminPanelProvider` dan
route loader admin-lite **belum ada**. P3-07 hanya menetapkan lokasi baca dan
kontraknya; implementasi menyusul hanya jika gate gagal.

### 6.2 Sifat saklar

- Saklar bersifat **build-time** di Android. `config/profiles.php` dibundel ke
  APK; mengubah capability memerlukan build APK baru (versionCode naik, package
  id tetap, data tidak dihapus), bukan toggle runtime dari database atau remote.
- Di VPS/Vercel saklar dibaca saat config dimuat dan dapat diubah lewat deploy
  config, tetapi `admin_lite` tetap tidak boleh aktif di sana.
- Tidak ada fallback otomatis saat runtime. Jika panel gagal saat berjalan,
  aplikasi tidak boleh diam-diam beralih ke admin-lite; keputusan tetap lewat
  gate dan build.

## 7. Ambang keputusan

### 7.1 Angka plan §7.3 (perangkat 4 GB)

Plan menulis gate untuk tablet Android 13+ (API 33+)/RAM 4 GB:

| Metrik | Ambang plan §7.3 | Catatan |
|---|---:|---|
| Cold start | ≤8 s | release, setelah ekstraksi pertama |
| Menu 100 item | ≤1,5 s | layar kasir React |
| Order 5 item | ≤1,5 s p95 | layar kasir React |
| Dashboard | ≤3 s | panel Filament |
| Filament list 100 baris | ≤3 s | panel Filament |
| RSS | ≤512 MB | memori proses |
| Shift 8 jam | tanpa ANR | operasional |
| DB 100k order, query utama | <500 ms | server/SQLite |

Plan juga menyatakan: jika build Filament/ICU gagal, performance gate gagal,
atau ada boot/panel path yang memanggil `gd`/`imagick`/`exif`, `admin-lite`
aktif.

### 7.2 Proposal ambang 3 GB — **PROPOSAL, PERLU SIGN-OFF**

Perangkat terukur 2.82 GB, di bawah asumsi plan 4 GB (C6/A3). Sampai Product,
QA, Android, dan Tech Lead menyetujui angka ini, P7-05 **tidak boleh**
dinyatakan PASS/FAIL memakai tabel ini; yang berlaku tetap angka 4 GB di §7.1
atau perangkat 4 GB disediakan. Proposal memakai faktor 1,5× untuk latensi dan
mempertahankan plafon memori/ANR/DB yang absolut.

| Metrik | Plan 4 GB | Proposal 3 GB | Dasar |
|---|---:|---:|---|
| Cold start release | ≤8 s | **≤12 s** | 1,5×; diukur sampai layar pertama interaktif |
| Dashboard Filament TTI | ≤3 s | **≤4,5 s** | 1,5× |
| Filament list 100 baris TTI | ≤3 s | **≤4,5 s** | 1,5× |
| Menu 100 item TTI (kasir) | ≤1,5 s | **≤2,5 s** | 1,5×; bukan pemicu admin-lite |
| Order 5 item p95 (kasir) | ≤1,5 s | **≤2,5 s** | 1,5×; bukan pemicu admin-lite |
| Total PSS setelah dashboard | ≤512 MB | **≤512 MB** | plafon absolut; target ≤400 MB |
| Shift 8 jam | tanpa ANR | **tanpa ANR** | operasional; tidak diskalakan |
| DB 100k order, query utama | <500 ms | **<500 ms** | absolut; bukan pemicu admin-lite |
| Render server halaman admin | tidak ada di plan | **p95 ≤1,0 s** | baseline 237–362 ms; regresi = masalah backend |

Definisi pengukuran: release build, perangkat yang sama, median 3 cold launch
setelah ekstraksi pertama, TTI = halaman dapat diisi/diklik tanpa spinner;
p95 diambil dari minimal 20 iterasi. Angka PSS memakai `dumpsys meminfo` total
PSS, RSS dicatat sebagai pembanding.

### 7.3 Pemetaan hasil P7-05 ke keputusan

Plan §7.3 butir 8 menyebut "performance gate gagal" secara umum sebagai pemicu
fallback. Kontrak ini mempersempit pemicu ke kegagalan yang ber-atribusi
Filament atau gate keras, karena admin-lite tidak memperbaiki kasir, boot, atau
database; penyempitan ini memerlukan sign-off Tech Lead dan QA.

| Temuan P7-05 | Atribusi | Keputusan |
|---|---|---|
| ICU tidak tersedia, panel gagal boot, atau ada path boot/panel yang memanggil `gd`/`imagick`/`exif` | gate keras plan §7.3 | fallback `admin-lite` |
| Filament 5xx/white screen 2× berturut, atau update Livewire gagal pada menu | gate keras | fallback `admin-lite` |
| Dashboard TTI >4,5 s | Filament | fallback `admin-lite` |
| Filament list 100 baris >4,5 s | Filament | fallback `admin-lite` |
| PSS >512 MB setelah dashboard, atau proses di-kill LMK saat berada di admin dalam shift 8 jam | Filament/WebView | fallback `admin-lite` |
| ANR terjadi saat berada di halaman admin | Filament | fallback `admin-lite` |
| Cold start >12 s tetapi halaman admin memenuhi ambang | PHP boot/NativePHP/ekstraksi bundle | **bukan** alasan admin-lite; eskalasi boot, jangan klaim fallback sebagai perbaikan |
| Order 5 item atau menu 100 item >2,5 s, ANR di layar kasir | React/kasir | **bukan** alasan admin-lite; perbaiki jalur kasir |
| Query DB 100k order >500 ms atau render server >1,0 s | Backend/SQLite | **bukan** alasan admin-lite; perbaiki index/query |
| Semua ambang terpenuhi | — | tetap `filament=true`; admin-lite tidak diimplementasikan |

Aturan pemetaan:

1. Fallback hanya dipicu oleh kegagalan yang **beratribusi Filament/panel** atau
   gate keras plan. Kegagalan kasir, boot, WebView, dan database tidak boleh
   dipakai sebagai pembenaran admin-lite karena fallback tidak memperbaikinya.
2. Bila satu metrik Filament gagal dan metrik non-Filament juga gagal, catat
   keduanya; fallback hanya menyelesaikan yang pertama, sisanya tetap blocker
   G7.
3. P7-05 harus mencatat angka mentah, metode, build hash, dan perangkat. Tanpa
   itu keputusan tidak sah.
4. Jika perangkat 4 GB tersedia, gunakan angka §7.1 tanpa proposal 1,5×.

### 7.4 Urutan keputusan setelah P7-05

1. Pastikan build release, perangkat, dan seed data (minimal 100 menu, 100
   baris stok, 100k order untuk query DB) sesuai skenario.
2. Evaluasi gate keras lebih dulu. Satu gate keras menyala = fallback, tanpa
   menunggu metrik lain.
3. Evaluasi metrik Filament. Satu metrik Filament di luar ambang = fallback.
4. Evaluasi metrik non-Filament. Jika gagal, jangan memilih admin-lite sebagai
   solusi; catat sebagai blocker terpisah.
5. Bila fallback dipilih, ubah `config/profiles.php` Android menjadi
   `filament=false`, `admin_lite=true`, perbarui `ProfileCheck`, implementasikan
   tiga layar §4, lalu ukur ulang.
6. Bila fallback juga gagal memenuhi ambang lite, set kedua capability `false`
   (cashier-only) hanya dengan keputusan Product eksplisit; jangan
   mengaktifkan kembali Filament diam-diam.

### 7.5 Acceptance setelah fallback

Admin-lite harus memenuhi minimal:

| Metrik | Ambang |
|---|---:|
| TTI Ringkasan | ≤2,0 s |
| TTI Stok/Menu (25 baris) | ≤2,5 s |
| PSS setelah Ringkasan | ≤350 MB, dan minimal 25% lebih rendah dari build Filament |
| Shift 8 jam | tanpa ANR |
| `/admin/*` | 404 |
| `/admin-lite/*` | 200 untuk owner, 404 bila capability false |

Jika admin-lite tidak memenuhi tabel ini, hasilnya cashier-only, bukan kembali
ke Filament.

### 7.6 Sign-off yang diperlukan

- Product: setuju bahwa stok read-only dan menu edit terbatas cukup untuk
  operasi kafe, serta menerima konsekuensi penerimaan/penyesuaian stok hanya di
  VPS/Vercel.
- QA + Android: setuju metode ukur dan proposal ambang 3 GB.
- Tech Lead: setuju bahwa fallback hanya untuk kegagalan Filament dan bahwa
  `filament`/`admin_lite` tetap mutually exclusive.

## 8. Yang **tidak** diperbaiki admin-lite

| Bottleneck | Kenapa admin-lite tidak memperbaikinya |
|---|---|
| Halaman kasir React/Inertia (`/kasir/*`) | Admin-lite tidak menyentuh route, komponen, atau query kasir. Order, pembayaran, piutang, dan riwayat tetap di jalur React. |
| PHP boot dan startup NativePHP | Waktu dari process start sampai request pertama tetap ditentukan runtime PHP dan inisialisasi Laravel, bukan jumlah resource Filament. |
| Ekstraksi bundle debug | Admin-lite tidak menghapus biaya re-ekstraksi; hanya build release yang menghilangkan perilaku debug ini. |
| Memori dasar WebView | WebView, PHP runtime, dan aset aplikasi tetap dimuat. Admin-lite hanya menghapus aset/komponen panel. |
| LMK Android dan tekanan RAM 2.82 GB | Fallback mengurangi beban, tetapi tidak menaikkan RAM perangkat atau mengubah kebijakan LMK. |
| Query dashboard/server dan DB 100k order | Admin-lite menghapus widget, tetapi query backend yang lambat tetap lambat; index/query harus diperbaiki terpisah. |
| Ketiadaan `gd`/`imagick`/`exif` | Admin-lite menghindari path panel, tetapi path gambar lain tetap harus diverifikasi P7-06. |
| Fitur yang sudah cut (customer, receipt, QRIS proof, export, mining run, user, QR meja) | Tetap cut; admin-lite bukan pengganti fitur tersebut. |
| Backup, integritas data, single-writer | Tidak berubah; tetap tanggung jawab operasional dan P5/P3-08. |
| Ukuran APK, signing, 16 KB page size | Tidak berubah; tetap gate P7-08. |
| Dukungan Android 10–12 | Tidak berubah; tetap `[PERLU KEPUTUSAN: Product, A9]`. |
| Build ICU | Admin-lite menghapus kebutuhan ICU untuk Filament, tetapi tidak menyediakan ICU untuk kode lain yang membutuhkannya. |

## 9. Konsekuensi dan keputusan terbuka

1. **Divergensi Q9.** Plan Q9 menyebut fallback "dashboard read-only + status
   pesanan + setting struk". Kontrak ini memilih ringkasan penjualan + stok +
   menu karena receipt settings sudah cut di Android (§8.6) dan status pesanan
   sudah ada di layar kasir React. Divergensi ini memerlukan persetujuan
   Product; jika Product memilih Q9, kontrak harus direvisi sebelum
   implementasi.
2. **Prefix route.** `/admin-lite` adalah usulan kontrak. Jika diubah, semua
   route dan test harus memakai prefix baru; route `/admin/*` tetap 404.
3. **Menu edit.** Kontrak memilih read + edit terbatas (nama, kategori, harga,
   status), bukan read-only murni. Kalau Product memilih read-only, form edit
   dihapus dan hanya route list yang tersisa.
4. **Stok read-only.** Penerimaan barang dan koreksi stok tidak tersedia di
   admin-lite. Ini trade-off operasional yang harus disadari sebelum fallback.
5. **Ambang 3 GB.** Proposal §7.2 belum disetujui; tanpa sign-off, gate tetap
   memakai angka 4 GB dan perangkat 2.82 GB tidak boleh diklaim lulus.

## 10. Checklist P3-07 / P7-05

- [ ] Product menyetujui daftar tiga layar dan trade-off stok read-only.
- [ ] QA + Android + Tech Lead menyetujui proposal ambang 3 GB atau menyediakan
      perangkat 4 GB.
- [ ] P7-05 mengukur release build pada perangkat fisik dan mencatat angka
      mentah.
- [ ] Keputusan fallback/bukan fallback dicatat dengan angka, bukan opini.
- [ ] Jika fallback: ubah capability, perbarui `ProfileCheck`, implementasikan
      tiga layar, dan naikkan versionCode tanpa menghapus data.
- [ ] Verifikasi `/admin/*` = 404 dan `/admin-lite/*` = 200 untuk owner.
- [ ] Tidak ada implementasi admin-lite sebelum gate gagal.
- [ ] `bash tools/check-docs.sh` exit 0 setelah dokumen ini diindeks.
