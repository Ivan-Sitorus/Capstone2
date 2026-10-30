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
     * Tulis laporan sebagai berkas XLSX tanpa gaya.
     */
    public function export(string $path, string $startDate, string $endDate): void;

    /**
     * Jumlah baris data yang ditulis oleh pemanggilan export() terakhir
     * (tidak termasuk baris header).
     */
    public function rowCount(): int;
}
