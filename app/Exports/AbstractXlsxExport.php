<?php

namespace App\Exports;

use App\Exceptions\ExportLimitExceededException;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Penulis XLSX streaming dengan worksheet bulanan dan batas baris.
 *
 * Alur:
 * 1. `sheetSources()` menghasilkan satu stream baris per bulan (stream di
 *    dalam stream), sehingga tiap query hanya memuat satu bulan data dan
 *    memori worker tetap terbatas.
 * 2. `export()` menulis header di setiap worksheet, memecah worksheet ketika
 *    barisnya mencapai `export_max_rows_per_sheet`, dan menghentikan ekspor
 *    dengan `ExportLimitExceededException` ketika batas berkas terlampaui.
 *
 * Kelas turunan cukup mengimplementasikan `rowsForPeriod()`; helper `range()`
 * mengubah tanggal Y-m-d inklusif menjadi rentang datetime setengah terbuka
 * supaya perilaku tanggal tidak berubah.
 */
abstract class AbstractXlsxExport implements ReportExport
{
    private int $rowCount = 0;

    private int $sheetCount = 0;

    /**
     * Nama worksheet cadangan ketika rentang tidak menghasilkan satu baris pun.
     */
    protected string $emptySheetTitle = 'Laporan';

    final public function export(string $path, string $startDate, string $endDate): void
    {
        $limits = ExportLimits::fromConfig();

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
                    // Setiap bulan mulai di worksheet baru; satu bulan yang
                    // melebihi batas baris berlanjut ke worksheet "(2)", "(3)".
                    if (! $sheetStarted || $rowsOnSheet >= $limits->maxRowsPerSheet) {
                        $part++;
                        $currentTitle = $part === 1
                            ? $title
                            : $this->continuationTitle($title, $part);

                        $this->openSheet($writer, $currentTitle, $limits);
                        $sheetStarted = true;
                        $anySheetOpened = true;
                        $rowsOnSheet = 0;
                    }

                    if ($this->rowCount >= $limits->maxFileRows) {
                        throw ExportLimitExceededException::fileRows($limits->maxFileRows);
                    }

                    $writer->addRow(Row::fromValues(array_values($row)));
                    $this->rowCount++;
                    $rowsOnSheet++;
                }
            }

            // Rentang tanpa data tetap harus menghasilkan satu worksheet
            // berisi header agar berkas XLSX valid dan header tetap terbaca.
            if (! $anySheetOpened) {
                $this->openSheet($writer, $this->emptySheetTitle, $limits);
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
     * Ubah rentang Y-m-d inklusif menjadi rentang datetime setengah terbuka.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function range(string $startDate, string $endDate): array
    {
        return [
            Carbon::parse($startDate)->startOfDay(),
            Carbon::parse($endDate)->startOfDay()->addDay(),
        ];
    }

    /**
     * Ukuran chunk query streaming; dibaca dari config agar bisa diturunkan
     * pada mesin dengan memori kecil.
     */
    protected function chunkSize(): int
    {
        return ExportLimits::fromConfig()->chunkSize;
    }

    private function openSheet(Writer $writer, string $title, ExportLimits $limits): void
    {
        if ($this->sheetCount >= $limits->maxSheets) {
            throw ExportLimitExceededException::sheetCount($limits->maxSheets);
        }

        if ($this->sheetCount > 0) {
            $writer->addNewSheetAndMakeItCurrent();
        }

        $writer->getCurrentSheet()->setName($title);
        $writer->addRow(Row::fromValues($this->headers()));

        $this->sheetCount++;
    }

    private function continuationTitle(string $title, int $part): string
    {
        $suffix = " ({$part})";
        $maxTitleLength = 31;

        return mb_substr($title, 0, $maxTitleLength - mb_strlen($suffix)).$suffix;
    }
}
