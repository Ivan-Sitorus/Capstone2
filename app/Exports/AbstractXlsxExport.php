<?php

namespace App\Exports;

use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

abstract class AbstractXlsxExport implements ReportExport
{
    private int $rowCount = 0;

    public function export(string $path, string $startDate, string $endDate): void
    {
        $this->rowCount = 0;

        $writer = new Writer(new Options);
        $writer->openToFile($path);

        try {
            $writer->addRow(Row::fromValues($this->headers()));

            foreach ($this->rows($startDate, $endDate) as $row) {
                $writer->addRow(Row::fromValues(array_values($row)));
                $this->rowCount++;
            }
        } finally {
            $writer->close();
        }
    }

    public function rowCount(): int
    {
        return $this->rowCount;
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
}
