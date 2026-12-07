<!-- ARCHIVE: Dokumen historis. Tidak berlaku untuk arsitektur SQLite/Turso current. -->

> **STATUS: ARSIP HISTORIS (2026-12-07).** Dokumen ini tidak berlaku untuk
> arsitektur current. Pengganti: `docs/deployment/android.md`. Lihat `docs/archive/README.md`.
> Perintah, angka, dan klaim di sini tidak boleh dipakai sebagai hasil live.

# NativePHP lite: fitur yang dipotong dan spike Chaquopy

Dokumen ini menetapkan cakupan profil `nativephp-lite`: aplikasi Android untuk
satu tablet, memakai SQLite lokal. Dokumen juga mencatat spike Chaquopy untuk
menjalankan sebagian pipeline data mining Python di perangkat, beserta
kriteria go/no-go.

Status: **BELUM DIKERJAKAN dan BLOCKED.** Repo belum memuat dependensi
NativePHP atau Chaquopy. Tidak ada perangkat Android, Android SDK/NDK, maupun
toolchain build di lingkungan ini. Semua langkah di bawah adalah rencana, bukan
hasil verifikasi.

## Prinsip

`nativephp-lite` bukan pengganti profil server. Ini adalah mode "satu tablet,
satu kasir" untuk kafe kecil atau lapangan tanpa jaringan stabil. Database
berupa SQLite lokal dengan satu writer. Semua fitur yang butuh server, banyak
perangkat, atau Python berat dipotong atau ditunda.

## Daftar fitur yang dipotong

| Fitur | Status di `nativephp-lite` | Alasan | Workaround |
|---|---|---|---|
| Web pelanggan (PWA pelanggan, QR meja, pesan online) | **Dipotong** | butuh server yang bisa diakses banyak perangkat dan HTTPS | Pesanan dicatat manual oleh kasir di tablet |
| Prophet (prediksi menu dan bahan baku) | **Dipotong** | Prophet bergantung pada Stan/cmdstan dan kompilasi native; terlalu berat untuk Chaquopy | Tampilkan forecast dari server saat online, atau rata-rata bergerak sederhana |
| Data mining berat (K-Means besar, FP-Growth besar, Matplotlib) | **Dibatasi** | RAM tablet, waktu proses, dan ukuran APK | Hanya analisis ringan di perangkat atau ambil hasil dari server |
| Sinkronisasi multi-tablet | **Dipotong** | SQLite lokal tidak punya replikasi bawaan; konflik tulis sulit diselesaikan | Satu tablet utama; tablet kedua hanya baca lewat ekspor atau server |
| Export XLSX besar | **Dibatasi** | memori dan filesystem perangkat | Export maksimum rentang pendek, atau lewat server |
| Backup otomatis terjadwal | **Dibatasi** | Android membatasi background job | Backup manual + salin ke storage eksternal |
| QRIS proof upload ke object storage | **Dipotong** | tidak ada object storage lokal | Simpan bukti di storage aplikasi, ekspor manual |
| Panel admin Filament penuh | **Dipotong** | berat dan tidak ramah tablet | Hanya layar kasir + pengaturan inti |
| Data mining multi-run paralel | **Dipotong** | satu writer SQLite dan RAM terbatas | Satu run pada satu waktu |

Fitur yang tetap ada:

- Login kasir lokal (akun disimpan di SQLite perangkat).
- Menu, kategori, stok bahan baku, dan order kasir.
- Pembayaran tunai dan QRIS manual (tanpa upload bukti ke cloud).
- Struk via WhatsApp (`wa.me`) bila perangkat punya aplikasi WhatsApp.
- Riwayat order dan laporan ringkas harian.
- Pengaturan dasar kafe.

## Arsitektur yang disarankan

```
Tablet Android
  NativePHP shell (PHP runtime + WebView)
    Laravel app (subset rute)
    SQLite lokal (satu writer, WAL)
    Storage aplikasi untuk gambar/struk

Opsional saat online:
  Sinkronisasi hasil data mining dari server (bukan dua arah)
  Export/import manual untuk migrasi data
```

Aturan:

- Jangan menjalankan dua proses tulis ke SQLite yang sama.
- Jangan mengandalkan sinkronisasi dua arah pada versi pertama. Ekspor/import
  manual lebih mudah diverifikasi.
- Python hanya berjalan bila spike Chaquopy lulus. Jika tidak, data mining
  tetap di server.

## Spike Chaquopy

Tujuan: membuktikan `numpy`, `scikit-learn`, dan `mlxtend` bisa diimpor dan
menghasilkan output yang sama dengan server pada perangkat Android nyata.

### Prasyarat

- Android Studio, Android SDK, NDK, dan JDK yang cocok dengan versi Gradle
  proyek spike.
- Perangkat fisik arm64 (mid-range, RAM 4 GB atau lebih). Emulator hanya untuk
  smoke test awal, bukan pengukuran akhir.
- Branch atau repo terpisah. Jangan menambah dependensi Chaquopy ke aplikasi
  produksi sebelum gate lulus.
- Versi Python yang didukung Chaquopy. Kode server memakai Python 3.15 di
  image `datamining/Dockerfile`; Chaquopy biasanya tertinggal beberapa versi.
  Pilih versi Python yang tersedia di Chaquopy dan dukung wheel yang
  dibutuhkan, lalu catat versinya.

### Versi dependensi yang harus diuji

Ambil dari `datamining/requirements.txt`:

| Paket | Versi di repo | Catatan untuk Android |
|---|---|---|
| `numpy` | 2.5.4 | butuh wheel native arm64; cek kompatibilitas ABI |
| `scikit-learn` | 1.9.1 | butuh wheel native; ukuran besar |
| `mlxtend` | 0.25.0 | pure Python, tetapi bergantung pada numpy/pandas/scipy/sklearn |
| `pandas` | 3.1.0 | dibutuhkan mlxtend dan pipeline |
| `prophet` | 1.5.0 | **tidak diuji**; kemungkinan besar gagal karena cmdstan |
| `matplotlib` | 3.11.2 | **tidak diuji**; berat, tidak diperlukan untuk output JSON |

Jangan menurunkan versi di repo hanya untuk spike. Catat versi yang berhasil
di Android secara terpisah.

### Langkah spike

1. Buat proyek Android minimal dengan plugin Chaquopy.
2. Set `buildPython("<versi yang didukung>")` dan `pip { install("numpy==...") }`,
   lalu ulangi untuk `pandas`, `scikit-learn`, `mlxtend`.
3. Build APK debug. Catat keberhasilan resolusi wheel per ABI (`arm64-v8a`).
4. Di aplikasi, jalankan skrip uji yang mengimpor:
   ```python
   import numpy as np
   import pandas as pd
   from sklearn.preprocessing import MinMaxScaler
   from sklearn.cluster import KMeans
   from mlxtend.preprocessing import TransactionEncoder
   from mlxtend.frequent_patterns import fpgrowth, association_rules
   ```
5. Jalankan K-Means kecil dengan `random_state` tetap dan FP-Growth pada
   dataset mainan. Bandingkan label cluster, nilai inertia, itemset, dan rules
   dengan hasil server memakai data dan seed yang sama.
6. Ukur di perangkat fisik:
   - waktu cold start Python;
   - waktu K-Means untuk 180 hari data menu (atau subset realistis);
   - waktu FP-Growth untuk dataset transaksi yang sama;
   - peak RAM;
   - ukuran APK naik berapa MB.
7. Uji dua skenario: data kecil (100 order) dan data menengah (10.000 order).
8. Catat semua angka di tabel hasil, termasuk versi Python, Chaquopy, dan
   perangkat.
9. Uji kegagalan: matikan proses saat run, pastikan SQLite tidak korup dan run
   bisa diulang.

### Yang tidak perlu diuji di spike

- Prophet dan cmdstan. Anggap gagal sampai ada bukti sebaliknya.
- Matplotlib/plot generation. Output aplikasi berupa JSON dan grafik native.
- FastAPI/uvicorn di perangkat. Panggil fungsi Python langsung, bukan lewat
  HTTP server lokal.

## Kriteria go/no-go

Gate **N0** dinyatakan PASS hanya jika semua kriteria wajib terpenuhi di
perangkat fisik target.

| Kriteria | Wajib | Ambang |
|---|---|---|
| `numpy`, `pandas`, `scikit-learn`, `mlxtend` bisa diimpor | Ya | tanpa error |
| K-Means berjalan dan hasil setara server | Ya | label sama untuk data dan seed yang sama; selisih inertia < 1% |
| FP-Growth berjalan dan hasil setara server | Ya | itemset dan rules sama untuk dataset uji |
| Waktu K-Means 180 hari | Ya | < 10 detik di perangkat target |
| Waktu FP-Growth dataset 10.000 order | Ya | < 15 detik |
| Peak RAM | Ya | < 512 MB |
| Kenaikan ukuran APK | Ya | < 150 MB |
| Tidak ada native crash pada 10 run berturut-turut | Ya | 10/10 sukses |
| SQLite tetap utuh setelah run dibunuh | Ya | `PRAGMA integrity_check` = ok |
| Lisensi dependensi cocok untuk distribusi | Ya | tidak ada lisensi yang melarang |
| Prophet berjalan | Tidak | cut list sudah menetapkan tidak tersedia |

Keputusan:

- **GO**: semua kriteria wajib lulus. Data mining ringan boleh berjalan di
  perangkat; Prophet tetap dari server.
- **GO terbatas**: import dan K-Means lulus, FP-Growth gagal atau terlalu
  lambat. Jalankan hanya K-Means di perangkat; asosiasi menu dari server.
- **NO-GO**: import gagal, native crash, RAM atau ukuran APK melewati ambang,
  atau hasil tidak setara server. Data mining tetap server-side; aplikasi
  Android hanya menampilkan hasil yang sudah dihitung.

Keputusan NO-GO tidak membatalkan profil `nativephp-lite`. Profil tetap bisa
dipakai untuk kasir inti tanpa data mining di perangkat.

## Risiko dan catatan

- Chaquopy mengikat versi Python. Kode yang memakai fitur Python 3.15 mungkin
  tidak berjalan di versi yang didukung Chaquopy. Uji ulang seluruh pipeline,
  bukan hanya import.
- Wheel `scikit-learn` dan `numpy` untuk Android bisa tidak tersedia untuk
  versi terbaru. Jika tidak ada wheel, spike harus menunggu atau memakai versi
  yang lebih lama, dan itu harus dicatat sebagai deviasi.
- `mlxtend` bukan paket native, tetapi rantai dependensinya besar. Ukuran APK
  dan waktu start adalah risiko utama.
- Android membatasi background execution. Jangan menjanjikan backup otomatis
  atau data mining terjadwal.
- Satu tablet berarti satu writer. Jangan buka aplikasi yang sama di dua
  perangkat dengan database yang disalin manual, karena perubahan akan
  bertabrakan.
- Keamanan perangkat: aktifkan enkripsi storage Android dan PIN layar. Database
  SQLite tidak terenkripsi secara default.

## Status gate

Prasyarat N0 yang belum terpenuhi:

- Dependensi NativePHP dan Chaquopy belum ada di repo.
- Android SDK, NDK, dan JDK/toolchain build belum tersedia.
- Perangkat fisik arm64 dengan RAM minimal 4 GB belum tersedia.
- Belum ada APK yang bisa dipasang untuk uji offline.

| Gate | Status | Blocker / prasyarat |
|---|---|---|
| N0: spike Chaquopy (numpy/sklearn/mlxtend) | **BLOCKED** | perangkat Android, Android SDK/NDK, dan toolchain belum tersedia |
| N0: pengukuran performa di perangkat target | **BLOCKED** | perangkat fisik arm64 belum tersedia |
| Cut list didokumentasikan | SELESAI | dokumen ini |
| Build APK NativePHP | **BLOCKED** | dependensi NativePHP belum ada di repo; device/SDK belum tersedia |

Dokumen ini tidak mengklaim ada build APK, uji perangkat, atau verifikasi
Chaquopy.
