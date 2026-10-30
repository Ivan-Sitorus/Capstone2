<?php

namespace App\Support;

/**
 * Penentu mode degradasi berdasarkan pemakaian RU atau override manual.
 *
 * Mode:
 * - NORMAL      : semua fitur aktif.
 * - CONSERVE    : dashboard dari cache, data mining berat dan export langsung
 *                 dimatikan/di-queue.
 * - READ_ONLY   : tulis ditolak dengan pesan jelas; baca memakai cache.
 * - MAINTENANCE : 503 + Retry-After; job ditahan sampai kuota/DB pulih.
 *
 * Sumber nilai: config/limits.php (LIMIT_MODE, LIMIT_RU_PERCENT) yang diisi
 * env atau health check. Mode eksplisit selalu menang atas persentase RU.
 */
final class LimitGuard
{
    public const NORMAL = 'NORMAL';

    public const CONSERVE = 'CONSERVE';

    public const READ_ONLY = 'READ_ONLY';

    public const MAINTENANCE = 'MAINTENANCE';

    public const MODES = [
        self::NORMAL,
        self::CONSERVE,
        self::READ_ONLY,
        self::MAINTENANCE,
    ];

    /**
     * Mode aktif aplikasi berdasarkan config.
     */
    public static function mode(): string
    {
        return self::resolve(
            config('limits.mode'),
            (float) config('limits.ru_percent', 0),
        );
    }

    /**
     * Mode dari input eksplisit (env/flag/health check) atau persentase RU.
     * Nilai yang tidak dikenal diabaikan agar typo env tidak membuat 500.
     */
    public static function resolve(?string $explicitMode = null, ?float $ruPercent = null): string
    {
        $explicit = self::normalize($explicitMode);

        if ($explicit !== null) {
            return $explicit;
        }

        $ru = max(0.0, $ruPercent ?? (float) config('limits.ru_percent', 0));

        $thresholds = self::thresholds();

        if ($ru >= $thresholds[self::MAINTENANCE]) {
            return self::MAINTENANCE;
        }

        if ($ru >= $thresholds[self::READ_ONLY]) {
            return self::READ_ONLY;
        }

        if ($ru >= $thresholds[self::CONSERVE]) {
            return self::CONSERVE;
        }

        return self::NORMAL;
    }

    /**
     * Tulis data diizinkan pada NORMAL dan CONSERVE.
     */
    public static function allowsWrites(?string $mode = null): bool
    {
        return in_array(self::current($mode), [self::NORMAL, self::CONSERVE], true);
    }

    /**
     * Analitik berat (data mining, export besar) hanya pada NORMAL.
     */
    public static function allowsHeavyAnalytics(?string $mode = null): bool
    {
        return self::current($mode) === self::NORMAL;
    }

    /**
     * Label bahasa Indonesia untuk banner/status admin.
     */
    public static function label(?string $mode = null): string
    {
        return match (self::current($mode)) {
            self::CONSERVE => 'Hemat sumber daya',
            self::READ_ONLY => 'Hanya baca',
            self::MAINTENANCE => 'Pemeliharaan',
            default => 'Normal',
        };
    }

    /**
     * @return array{NORMAL: float, CONSERVE: float, READ_ONLY: float, MAINTENANCE: float}
     */
    public static function thresholds(): array
    {
        $thresholds = [
            self::NORMAL => 0.0,
            self::CONSERVE => (float) config('limits.conserve_ru_percent', 70),
            self::READ_ONLY => (float) config('limits.read_only_ru_percent', 90),
            self::MAINTENANCE => (float) config('limits.maintenance_ru_percent', 100),
        ];

        return $thresholds;
    }

    private static function current(?string $mode): string
    {
        $normalized = self::normalize($mode);

        if ($normalized !== null) {
            return $normalized;
        }

        return self::mode();
    }

    private static function normalize(?string $mode): ?string
    {
        if ($mode === null) {
            return null;
        }

        $normalized = strtoupper(trim($mode));

        return in_array($normalized, self::MODES, true) ? $normalized : null;
    }
}
