<?php

namespace App\Exports;

use App\Exceptions\ExportLimitExceededException;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Penulis XLSX streaming dengan worksheet bulanan dan batas baris.
 *
 * Alur:
 * 1. `sheetSources()` menghasilkan satu stream baris per worksheet logis
 *    (stream di dalam stream), sehingga tiap query hanya memuat satu periode
 *    data dan memori worker tetap terbatas.
 * 2. `export()` menulis header di setiap worksheet, memecah worksheet ketika
 *    barisnya mencapai `export_max_rows_per_sheet`, dan menghentikan ekspor
 *    dengan `ExportLimitExceededException` ketika batas berkas terlampaui.
 *
 * Kelas turunan cukup mengimplementasikan `rowsForPeriod()`; helper `range()`
 * mengubah tanggal Y-m-d inklusif menjadi rentang datetime setengah terbuka
 * supaya perilaku tanggal tidak berubah. Laporan multi-sheet dapat menimpa
 * `sheetSources()`, `headersForSheet()`, dan `includeEmptySheet()`.
 */
abstract class AbstractXlsxExport implements ReportExport
{
    private int $rowCount = 0;

    private int $sheetCount = 0;

    private ExportLimits $limits;

    /**
     * Nama worksheet cadangan ketika rentang tidak menghasilkan satu baris pun.
     */
    protected string $emptySheetTitle = 'Laporan';

    final public function export(string $path, string $startDate, string $endDate): void
    {
        $this->limits = ExportLimits::fromConfig();

        $writer = new Writer(new Options);
        $writer->openToFile($path);

        $this->rowCount = 0;
        $this->sheetCount = 0;

        try {
            $anySheetOpened = false;

            foreach ($this->sheetSources($startDate, $endDate) as $title => $rows) {
                $title = (string) $title;
                $part = 0;
                $sheetStarted = false;
                $rowsOnSheet = 0;

                foreach ($rows as $row) {
                    // Satu sumber mulai di worksheet baru; sumber yang
                    // melebihi batas baris berlanjut ke worksheet "(2)", "(3)".
                    if (! $sheetStarted || $rowsOnSheet >= $this->limits->maxRowsPerSheet) {
                        $part++;
                        $currentTitle = $part === 1
                            ? $title
                            : $this->continuationTitle($title, $part);

                        $this->openSheet($writer, $currentTitle, $this->headersForSheet($title));
                        $sheetStarted = true;
                        $anySheetOpened = true;
                        $rowsOnSheet = 0;
                    }

                    if ($this->rowCount >= $this->limits->maxFileRows) {
                        throw ExportLimitExceededException::fileRows($this->limits->maxFileRows);
                    }

                    $writer->addRow(Row::fromValues(array_values($row)));
                    $this->rowCount++;
                    $rowsOnSheet++;
                }

                // Laporan dengan kontrak sheet tetap harus menampilkan sheet
                // kosong beserta header agar struktur berkas tidak berubah.
                if (! $sheetStarted && $this->includeEmptySheet($title)) {
                    $this->openSheet($writer, $title, $this->headersForSheet($title));
                    $anySheetOpened = true;
                }
            }

            // Rentang tanpa data tetap harus menghasilkan satu worksheet
            // berisi header agar berkas XLSX valid dan header tetap terbaca.
            if (! $anySheetOpened) {
                $this->openSheet(
                    $writer,
                    $this->emptySheetTitle,
                    $this->headersForSheet($this->emptySheetTitle),
                );
            }
        } finally {
            $writer->close();
        }
    }

    final public function rowCount(): int
    {
        return $this->rowCount;
    }

    final public function rows(string $startDate, string $endDate): iterable
    {
        return $this->rowsForPeriod($startDate, $endDate);
    }

    /**
     * Stream baris untuk satu periode (default: satu bulan kalender).
     *
     * @return iterable<int, array<int, mixed>>
     */
    abstract protected function rowsForPeriod(string $periodStart, string $periodEnd): iterable;

    /**
     * Header per worksheet logis. Default: header laporan yang sama untuk
     * semua worksheet (perilaku laporan bulanan).
     *
     * @return list<string>
     */
    protected function headersForSheet(string $sheetTitle): array
    {
        return $this->headers();
    }

    /**
     * Tentukan apakah worksheet logis tanpa baris tetap ditulis. Laporan
     * bulanan melewati bulan kosong; laporan dengan kontrak sheet memakai
     * `true` agar jumlah dan nama sheet selalu sama.
     */
    protected function includeEmptySheet(string $sheetTitle): bool
    {
        return false;
    }

    /**
     * Satu stream per worksheet. Kunci array menjadi nama worksheet.
     *
     * @return iterable<string, iterable<int, array<int, mixed>>>
     */
    protected function sheetSources(string $startDate, string $endDate): iterable
    {
        $cursor = Carbon::parse($startDate)->startOfDay();
        $last = Carbon::parse($endDate)->startOfDay();

        while ($cursor->lessThanOrEqualTo($last)) {
            $periodEnd = $cursor->copy()->endOfMonth()->startOfDay();

            if ($periodEnd->greaterThan($last)) {
                $periodEnd = $last->copy();
            }

            yield $cursor->format('Y-m') => $this->rowsForPeriod(
                $cursor->toDateString(),
                $periodEnd->toDateString(),
            );

            $cursor = $periodEnd->copy()->addDay();
        }
    }

    /**
     * Ubah rentang Y-m-d inklusif menjadi rentang datetime UTC setengah
     * terbuka berdasarkan hari kalender bisnis (Asia/Jakarta).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function range(string $startDate, string $endDate): array
    {
        [$start] = BusinessTime::dayRangeForDate($startDate);
        [, $end] = BusinessTime::dayRangeForDate($endDate);

        return [$start, $end];
    }

    /**
     * Ukuran chunk query streaming; dibaca dari config agar bisa diturunkan
     * pada mesin dengan memori kecil.
     */
    protected function chunkSize(): int
    {
        return ExportLimits::fromConfig()->chunkSize;
    }

    /**
     * @param  list<string>  $headers
     */
    private function openSheet(Writer $writer, string $title, array $headers): void
    {
        if ($this->sheetCount >= $this->limits->maxSheets) {
            throw ExportLimitExceededException::sheetCount($this->limits->maxSheets);
        }

        if ($this->sheetCount > 0) {
            $writer->addNewSheetAndMakeItCurrent();
        }

        $writer->getCurrentSheet()->setName($title);
        $writer->addRow(Row::fromValues($headers));

        $this->sheetCount++;
    }

    private function continuationTitle(string $title, int $part): string
    {
        $suffix = " ({$part})";
        $maxTitleLength = 31;

        return mb_substr($title, 0, $maxTitleLength - mb_strlen($suffix)).$suffix;
    }
}
