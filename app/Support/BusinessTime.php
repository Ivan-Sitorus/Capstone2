<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Konversi waktu bisnis MinePOS: penyimpanan UTC, tampilan Asia/Jakarta.
 *
 * Satuan dan zona waktu:
 * - Penyimpanan memakai UTC dengan format `Y-m-d H:i:s`.
 * - Tampilan/pengelompokan memakai `config('app.display_timezone')`
 *   (default `Asia/Jakarta`, UTC+7 tanpa DST).
 * - String tanpa offset yang diberikan ke toDisplay(), dayStart(),
 *   dayEnd(), dayRange(), monthStart(), monthEnd(), dan monthRange()
 *   ditafsirkan sebagai waktu penyimpanan UTC.
 * - String tanpa offset yang diberikan ke fromDisplay() ditafsirkan sebagai
 *   dinding waktu bisnis lalu dikembalikan dalam UTC.
 * - Batas hari/bulan dihitung di zona bisnis. Range untuk query database
 *   dikembalikan dalam UTC dan bersifat half-open `[mulai, selesai)` supaya
 *   tidak ada baris yang terlewat atau terhitung dua kali.
 * - Helper SQL memakai satu offset UTC tetap dari zona bisnis saat dipanggil.
 *   Tepat untuk Asia/Jakarta yang bebas DST; zona dengan DST harus
 *   mengelompokkan per baris memakai offset baris tersebut.
 *
 * Tidak ada pemanggilan global `date_default_timezone_set()`; semua operasi
 * memakai CarbonImmutable dengan zona eksplisit.
 */
final class BusinessTime
{
    public const STORAGE_TIMEZONE = 'UTC';

    public const DEFAULT_DISPLAY_TIMEZONE = 'Asia/Jakarta';

    public static function storageTimezone(): string
    {
        return self::STORAGE_TIMEZONE;
    }

    /**
     * Zona bisnis untuk tampilan/pengelompokan, divalidasi terhadap database
     * zona waktu PHP.
     *
     * @throws InvalidArgumentException ketika nama zona kosong atau tidak dikenal
     */
    public static function displayTimezone(?string $timezone = null): string
    {
        $timezone ??= config('app.display_timezone') ?: self::DEFAULT_DISPLAY_TIMEZONE;
        $timezone = trim((string) $timezone);

        if ($timezone === '') {
            throw new InvalidArgumentException('Timezone tampilan tidak boleh kosong.');
        }

        try {
            new DateTimeZone($timezone);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                "Timezone tampilan [{$timezone}] tidak valid: {$exception->getMessage()}",
                0,
                $exception,
            );
        }

        return $timezone;
    }

    /**
     * Waktu sekarang di zona penyimpanan (UTC).
     */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::STORAGE_TIMEZONE);
    }

    /**
     * Waktu sekarang di zona bisnis.
     */
    public static function nowDisplay(?string $timezone = null): CarbonImmutable
    {
        return self::now()->setTimezone(self::displayTimezone($timezone));
    }

    /**
     * Ubah waktu penyimpanan (UTC) menjadi waktu tampilan di zona bisnis.
     *
     * String tanpa offset dianggap UTC. Objek DateTimeInterface dikonversi
     * berdasarkan instant-nya, bukan dinding waktunya.
     */
    public static function toDisplay(DateTimeInterface|string $value, ?string $timezone = null): CarbonImmutable
    {
        return self::storageInstant($value)->setTimezone(self::displayTimezone($timezone));
    }

    /**
     * Ubah dinding waktu bisnis menjadi waktu penyimpanan (UTC).
     *
     * String tanpa offset dianggap berada di zona bisnis. Objek
     * DateTimeInterface dikonversi berdasarkan instant-nya.
     */
    public static function fromDisplay(DateTimeInterface|string $value, ?string $timezone = null): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        return CarbonImmutable::parse($value, self::displayTimezone($timezone))->utc();
    }

    /**
     * Tanggal kalender bisnis (`Y-m-d`) untuk sebuah instant.
     */
    public static function displayDate(DateTimeInterface|string $value, ?string $timezone = null): string
    {
        return self::toDisplay($value, $timezone)->format('Y-m-d');
    }

    /**
     * Awal hari bisnis (00:00:00.000000) di zona bisnis.
     *
     * Tanpa argumen memakai hari ini; string dianggap waktu penyimpanan UTC.
     */
    public static function dayStart(DateTimeInterface|string|null $at = null, ?string $timezone = null): CarbonImmutable
    {
        return self::displayInstant($at, $timezone)->startOfDay();
    }

    /**
     * Akhir hari bisnis (23:59:59.999999) di zona bisnis.
     *
     * Untuk query database, gunakan dayRange() yang half-open agar presisi
     * mikrodetik dan kolom `Y-m-d H:i:s` tidak kehilangan baris terakhir.
     */
    public static function dayEnd(DateTimeInterface|string|null $at = null, ?string $timezone = null): CarbonImmutable
    {
        return self::displayInstant($at, $timezone)->endOfDay();
    }

    /**
     * Range UTC half-open `[awal, akhir)` untuk satu hari bisnis.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function dayRange(DateTimeInterface|string|null $at = null, ?string $timezone = null): array
    {
        $start = self::dayStart($at, $timezone);

        return [$start->utc(), $start->addDay()->utc()];
    }

    /**
     * Awal bulan bisnis (tanggal 1, 00:00:00.000000) di zona bisnis.
     */
    public static function monthStart(DateTimeInterface|string|null $at = null, ?string $timezone = null): CarbonImmutable
    {
        return self::displayInstant($at, $timezone)->startOfMonth();
    }

    /**
     * Akhir bulan bisnis (hari terakhir, 23:59:59.999999) di zona bisnis.
     */
    public static function monthEnd(DateTimeInterface|string|null $at = null, ?string $timezone = null): CarbonImmutable
    {
        return self::displayInstant($at, $timezone)->endOfMonth();
    }

    /**
     * Range UTC half-open `[awal, akhir)` untuk satu bulan bisnis.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function monthRange(DateTimeInterface|string|null $at = null, ?string $timezone = null): array
    {
        $start = self::monthStart($at, $timezone);

        return [$start->utc(), $start->addMonth()->utc()];
    }

    /**
     * Range UTC half-open untuk tanggal kalender bisnis `Y-m-d`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function dayRangeForDate(string $date, ?string $timezone = null): array
    {
        $start = self::parseDisplayValue($date, 'Y-m-d', self::displayTimezone($timezone), 'Tanggal tampilan');

        return [$start->utc(), $start->addDay()->utc()];
    }

    /**
     * Range UTC half-open untuk bulan kalender bisnis `Y-m`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function monthRangeForMonth(string $month, ?string $timezone = null): array
    {
        $start = self::parseDisplayValue($month, 'Y-m', self::displayTimezone($timezone), 'Bulan tampilan');

        return [$start->utc(), $start->addMonth()->utc()];
    }

    /**
     * Fragmen SQL `DATE(expr, '+07:00')` yang mengelompokkan timestamp UTC
     * berdasarkan tanggal bisnis Asia/Jakarta.
     */
    public static function localDate(string $expression, ?string $timezone = null): string
    {
        return 'DATE('.self::sqlExpression($expression).", '".self::sqlOffset($timezone)."')";
    }

    /**
     * Fragmen SQL `strftime('%Y-%m', expr, '+07:00')` untuk bulan bisnis.
     */
    public static function localMonth(string $expression, ?string $timezone = null): string
    {
        return "strftime('%Y-%m', ".self::sqlExpression($expression).", '".self::sqlOffset($timezone)."')";
    }

    private static function storageInstant(DateTimeInterface|string $value): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        return CarbonImmutable::parse($value, self::STORAGE_TIMEZONE)->utc();
    }

    private static function displayInstant(DateTimeInterface|string|null $at, ?string $timezone): CarbonImmutable
    {
        $timezone = self::displayTimezone($timezone);

        return $at === null
            ? CarbonImmutable::now($timezone)
            : self::storageInstant($at)->setTimezone($timezone);
    }

    private static function parseDisplayValue(string $value, string $format, string $timezone, string $label): CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!'.$format, $value, $timezone);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                "{$label} [{$value}] tidak valid; format yang diharapkan {$format}.",
                0,
                $exception,
            );
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format($format) !== $value) {
            throw new InvalidArgumentException(
                "{$label} [{$value}] tidak valid; format yang diharapkan {$format}.",
            );
        }

        return $parsed;
    }

    private static function sqlExpression(string $expression): string
    {
        $expression = trim($expression);

        if ($expression === '') {
            throw new InvalidArgumentException('Ekspresi SQL tanggal tidak boleh kosong.');
        }

        return $expression;
    }

    private static function sqlOffset(?string $timezone): string
    {
        return CarbonImmutable::now(self::displayTimezone($timezone))->format('P');
    }
}
