<?php

namespace App\Support\Datamining\Summary;

use App\Support\Formatter;

/**
 * Bentuk keluaran ringkasan bisnis dan format angka yang dipakai semua
 * projector tipe run.
 */
final class SummaryShape
{
    public static function make(
        string $title,
        string $headline,
        array $metrics,
        array $meaning,
        array $confidence,
        array $caveats,
        array $details,
    ): array {
        return [
            'title' => $title,
            'headline' => $headline,
            'metrics' => $metrics,
            'meaning' => $meaning,
            'confidence' => $confidence,
            'caveats' => $caveats,
            'details' => $details,
        ];
    }

    public static function metric(string $label, string $value, string $description): array
    {
        return ['label' => $label, 'value' => $value, 'description' => $description];
    }

    public static function unsupported(): array
    {
        return self::make(
            'Ringkasan Bisnis',
            'Payload data mining ini tidak didukung.',
            [],
            ['Hanya payload v2 (summary/tables kanonis) yang dibaca. Jalankan ulang analisis; data lama tidak dijadikan fallback.'],
            ['level' => '-', 'note' => 'Payload bukan kontrak v2.'],
            [],
            [],
        );
    }

    public static function empty(): array
    {
        return self::make(
            'Ringkasan Bisnis',
            'Belum ada hasil analisis.',
            [],
            ['Jalankan analisis terlebih dahulu untuk melihat ringkasan bisnis.'],
            ['level' => '-', 'note' => 'Belum ada data.'],
            [],
            [],
        );
    }

    public static function num(float|int|string|null $value): string
    {
        return Formatter::number((float) ($value ?? 0), 0);
    }

    public static function pct(float|int|string|null $ratio): string
    {
        return Formatter::percent((float) ($ratio ?? 0));
    }
}
