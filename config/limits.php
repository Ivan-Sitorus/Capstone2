<?php

/*
 | Batas query dan mode degradasi.
 |
 | Semua nilai bisa ditimpa lewat environment variable agar profil
 | prod-postgres, prod-tidb, dan lite-sqlite memakai angka yang berbeda
 | tanpa mengubah kode. Angka di bawah adalah default awal dari plan
 | (bagian 19.2) dan boleh disesuaikan setelah benchmark Gate T0.
 */
return [
    // Batas rentang tanggal per fitur (hari kalender, inklusif).
    'dashboard_max_days' => (int) env('LIMIT_DASHBOARD_MAX_DAYS', 30),
    'report_max_days' => (int) env('LIMIT_REPORT_MAX_DAYS', 366),
    'stock_usage_max_days' => (int) env('LIMIT_STOCK_USAGE_MAX_DAYS', 90),
    'customer_history_max_days' => (int) env('LIMIT_CUSTOMER_HISTORY_MAX_DAYS', 90),
    'datamining_training_max_days' => (int) env('LIMIT_DATAMINING_TRAINING_MAX_DAYS', 365),
    'datamining_forecast_max_days' => (int) env('LIMIT_DATAMINING_FORECAST_MAX_DAYS', 90),

    // Batas jumlah baris: export di-queue dan dipecah per chunk,
    // tabel interaktif memakai pagination/LIMIT.
    // `export_max_rows` adalah kunci lama (dipertahankan agar konfigurasi
    // deployment lama tetap terbaca); batas worksheet memakai
    // `export_max_rows_per_sheet` di bawah.
    'export_max_rows' => (int) env('LIMIT_EXPORT_MAX_ROWS', 100000),
    'interactive_max_rows' => (int) env('LIMIT_INTERACTIVE_MAX_ROWS', 5000),

    // Ukuran halaman daftar interaktif kasir/pelanggan (pesanan aktif,
    // riwayat, piutang, riwayat pelanggan).
    'per_page' => (int) env('LIMIT_PER_PAGE', 25),

    // Riwayat pelanggan memakai halaman ringkas agar daftar pesanan tidak
    // memanjang dan filter tanggal tetap terbawa di tautan pagination.
    'customer_history_per_page' => (int) env('LIMIT_CUSTOMER_HISTORY_PER_PAGE', 10),

    // Ukuran halaman katalog menu pelanggan (server-side). Default 50 agar
    // katalog kafe kecil (<=50 menu) tampil sekali muat; tetap berbatas untuk
    // katalog besar. Override per deployment lewat LIMIT_CUSTOMER_MENU_PER_PAGE.
    'customer_menu_per_page' => (int) env('LIMIT_CUSTOMER_MENU_PER_PAGE', 50),

    // Batas jumlah per item pada pesanan QR pelanggan. Disamakan dengan
    // batas kasir (`StoreOrderRequest`) dan dibagikan ke frontend lewat prop
    // Inertia `limits.customer_max_item_quantity`. Stok tetap menjadi batas
    // sebenarnya untuk menu yang memiliki resep.
    'customer_max_item_quantity' => (int) env('LIMIT_CUSTOMER_MAX_ITEM_QUANTITY', 999999),

    // Ukuran halaman katalog menu admin/kasir. `menu_per_page_options` adalah
    // allowlist: nilai `per_page` di luar daftar ini tidak boleh diteruskan ke
    // query dan jatuh ke `menu_per_page`.
    'menu_per_page' => (int) env('LIMIT_MENU_PER_PAGE', 30),
    'menu_per_page_options' => [30, 40, 50],

    /*
     | Batas ekspor berlembar (plan P3). Laporan berentang tanggal ditulis
     | ke beberapa worksheet bulanan supaya Excel tetap valid dan memori
     | proses worker tetap terbatas:
     | - export_max_days          : rentang tanggal maksimal per permintaan.
     | - export_max_rows_per_sheet: baris data per worksheet; bila satu bulan
     |                              melewati batas, lanjut ke worksheet baru.
     | - export_max_sheets        : pengaman jumlah worksheet per berkas.
     | - export_max_file_rows     : batas keras baris data per berkas; lebih
     |                              dari ini permintaan ditolak dengan pesan jelas.
     | - export_chunk_size        : ukuran chunk query streaming (lazyById).
     | - export_job_timeout       : batas waktu worker untuk job ekspor (detik).
     */
    'export_max_days' => (int) env('LIMIT_EXPORT_MAX_DAYS', 366),
    'export_max_rows_per_sheet' => (int) env('LIMIT_EXPORT_MAX_ROWS_PER_SHEET', env('LIMIT_EXPORT_MAX_ROWS', 100000)),
    'export_max_sheets' => (int) env('LIMIT_EXPORT_MAX_SHEETS', 30),
    'export_max_file_rows' => (int) env('LIMIT_EXPORT_MAX_FILE_ROWS', 1000000),
    'export_chunk_size' => (int) env('LIMIT_EXPORT_CHUNK_SIZE', 1000),
    'export_job_timeout' => (int) env('LIMIT_EXPORT_JOB_TIMEOUT', 1800),

    // File export di disk privat dibersihkan setelah N hari.
    'export_retention_days' => (int) env('LIMIT_EXPORT_RETENTION_DAYS', 7),

    // Hold yang dibuat pesanan QR sebelum dibayar/dikonfirmasi kasir.
    'stock_reservation_ttl_minutes' => (int) env('LIMIT_STOCK_RESERVATION_TTL_MINUTES', 30),

    // Batas waktu kasir menerima pesanan submitted sebelum dibatalkan otomatis.
    'customer_acceptance_ttl_minutes' => (int) env('LIMIT_CUSTOMER_ACCEPTANCE_TTL_MINUTES', 15),

    // Ambang "stok menipis" pada tabel menu admin, dalam porsi siap jual.
    // Sengaja terpisah dari `low_stock_threshold` bahan baku.
    'menu_low_stock_servings' => (int) env('LIMIT_MENU_LOW_STOCK_SERVINGS', 10),

    /*
     | Mode degradasi.
     |
     | LIMIT_MODE menimpa perhitungan RU (mis. saat maintenance manual).
     | LIMIT_RU_PERCENT diisi health check/monitoring; 0 berarti belum ada
     | data sehingga mode tetap NORMAL.
     */
    'mode' => env('LIMIT_MODE'),
    'ru_percent' => (float) env('LIMIT_RU_PERCENT', 0),

    // Ambang batas RU dalam persen. 70/90/100 sesuai plan bagian 19.5.
    'conserve_ru_percent' => (float) env('LIMIT_CONSERVE_RU_PERCENT', 70),
    'read_only_ru_percent' => (float) env('LIMIT_READ_ONLY_RU_PERCENT', 90),
    'maintenance_ru_percent' => (float) env('LIMIT_MAINTENANCE_RU_PERCENT', 100),

    // Query yang lebih lambat dari ini harus pindah ke queue.
    'max_query_seconds' => (float) env('LIMIT_MAX_QUERY_SECONDS', 5),
];
