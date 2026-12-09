<?php

/*
 | Batas ekspor sinkron (streaming).
 |
 | Ekspor laporan dibuat di dalam request lalu dialirkan langsung ke browser;
 | karena itu batas jumlah baris dan laju permintaan harus lebih ketat daripada
 | ekspor queue lama. Nilai dapat dinaikkan lewat environment bila instance
 | memang memiliki kapasitas memori dan waktu request yang cukup.
 |
 | `max_rows` menghitung seluruh baris data lintas worksheet. Permintaan di
 | atas batas ditolak sebelum satu byte pun dikirim sehingga pengguna menerima
 | pesan yang jelas, bukan berkas terpotong atau timeout.
 |
 | `rate_limit_per_minute` adalah jumlah permintaan ekspor per pengguna dalam
 | satu menit. Nilai kecil mencegah satu admin memakai seluruh kapasitas server
 | dengan beberapa ekspor besar yang berjalan bersamaan.
 */

return [
    'max_rows' => (int) env('EXPORT_MAX_ROWS', 100000),
    'rate_limit_per_minute' => (int) env('EXPORT_RATE_LIMIT_PER_MINUTE', 3),
];
