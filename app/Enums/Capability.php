<?php

namespace App\Enums;

/**
 * Capability registry P0-03 / plan §5.3.
 *
 * Values adalah key string exact yang dipakai `config/profiles.php`. Config
 * tetap berbentuk array string-keyed; enum ini adalah antarmuka typed untuk
 * lookup dan validasi. Setiap key wajib ada eksplisit di ketiga profil.
 */
enum Capability: string
{
    case CustomerWeb = 'customer_web';
    case CustomerApi = 'customer_api';
    case Receipt = 'receipt';
    case QrisProof = 'qris_proof';
    case ImageUpload = 'image_upload';
    case Exports = 'exports';
    case DataminingRun = 'datamining_run';
    case DataminingSnapshot = 'datamining_snapshot';
    case Filament = 'filament';
    case Queue = 'queue';
    case Scheduler = 'scheduler';
    case Auth = 'auth';
    case AdminLite = 'admin_lite';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $capability): string => $capability->value,
            self::cases(),
        );
    }
}
