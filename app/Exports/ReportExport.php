<?php

namespace App\Exports;

interface ReportExport
{
    /**
     * Header kolom yang mudah dibaca untuk baris pertama spreadsheet.
     *
     * @return list<string>
     */
    public function headers(): array;

    /**
     * Alirkan baris laporan untuk rentang tanggal yang diminta.
     *
     * Implementasi tidak boleh memuat seluruh hasil ke memori.
     *
     * @return iterable<int, array<int, mixed>>
     */
    public function rows(string $startDate, string $endDate): iterable;

    /**
     * Jumlah baris data yang akan dihasilkan untuk rentang tanggal tersebut.
     *
     * Dipakai sebagai preflight batas baris sebelum respons streaming dimulai
     * agar permintaan di atas batas tidak menghasilkan berkas terpotong.
     * Implementasi harus memakai query agregat, bukan memuat seluruh baris.
     */
    public function countRows(string $startDate, string $endDate): int;

    /**
     * Tulis laporan sebagai berkas XLSX tanpa gaya.
     *
     * `$path` boleh berupa `php://output` untuk ekspor streaming.
     */
    public function export(string $path, string $startDate, string $endDate): void;

    /**
     * Jumlah baris data yang ditulis oleh pemanggilan export() terakhir
     * (tidak termasuk baris header).
     */
    public function rowCount(): int;
}
