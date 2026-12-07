<?php

namespace App\Support;

use App\Enums\Capability;
use App\Profiles\ProfileManager;

/**
 * Pembaca feature flag dari config/features.php.
 *
 * Hanya enam flag allowlist P0-03 yang dikenal. Setiap flag dipetakan
 * eksplisit ke satu capability profil; hasil enabled() adalah capability DAN
 * kill switch, sehingga:
 *
 * - capability false selalu menang (Android tidak dapat dinyalakan lewat env);
 * - kill switch false dapat mematikan fitur yang capability-nya true;
 * - nama di luar allowlist selalu false (fail closed), termasuk key config
 *   asing dan nama lama seperti `prophet`.
 *
 * Pemetaan:
 *   customer_web     -> customer_web
 *   customer_api     -> customer_api
 *   qris_proof       -> qris_proof
 *   receipt_whatsapp -> receipt (hanya link/share WhatsApp)
 *   datamining       -> datamining_run
 *   exports          -> exports
 *
 * Pemakaian:
 *   if (Feature::enabled('customer_web')) {
 *       // daftarkan route web pelanggan
 *   }
 *
 *   abort_unless(Feature::enabled('qris_proof'), 404);
 *
 * Jangan membaca env('FEATURE_*') langsung di call site agar nilai konsisten
 * setelah `php artisan config:cache`.
 */
final class Feature
{
    /**
     * Satu-satunya allowlist flag deployment P0-03.
     *
     * @var array<string, Capability>
     */
    private const FLAG_TO_CAPABILITY = [
        'customer_web' => Capability::CustomerWeb,
        'customer_api' => Capability::CustomerApi,
        'qris_proof' => Capability::QrisProof,
        'receipt_whatsapp' => Capability::Receipt,
        'datamining' => Capability::DataminingRun,
        'exports' => Capability::Exports,
    ];

    /**
     * Nilai efektif flag: capability profil DAN kill switch config.
     *
     * Flag yang tidak ada di allowlist selalu false. Untuk flag allowlist,
     * kill switch yang tidak ada di config dianggap true (fail-safe server);
     * `$default` dipertahankan untuk kompatibilitas call site lama, tetapi
     * tidak dapat menyalakan flag di luar allowlist maupun capability yang
     * dipotong profil.
     */
    public static function enabled(string $flag, bool $default = false): bool
    {
        $capability = self::FLAG_TO_CAPABILITY[$flag] ?? null;

        if (! $capability instanceof Capability) {
            return false;
        }

        if (! app(ProfileManager::class)->capability($capability)) {
            return false;
        }

        return self::toBool(config("features.{$flag}", true), true);
    }

    /**
     * Enam flag allowlist sebagai map nama => nilai efektif, berguna untuk
     * halaman status. Key mentah lain di config/features.php tidak ikut.
     *
     * @return array<string, bool>
     */
    public static function all(): array
    {
        $result = [];

        foreach (array_keys(self::FLAG_TO_CAPABILITY) as $flag) {
            $result[$flag] = self::enabled($flag);
        }

        return $result;
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $parsed ?? $default;
        }

        if (is_int($value) || is_float($value)) {
            return $value !== 0 && $value !== 0.0;
        }

        return $default;
    }
}
