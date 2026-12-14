<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * Default persisted settings. All branding values use MinePOS (never the
     * legacy POSMine spelling). Re-running this seeder is non-clobbering: a
     * key is only written when it is missing or its stored value is empty, so
     * operator customisations survive deploy/retry reruns.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'receipt_title' => 'MinePOS',
        'receipt_header' => 'STIE Totalwin Semarang',
        'receipt_footer' => 'Terima kasih telah berbelanja',
        'receipt_whatsapp_template' => "Terima kasih telah berbelanja di MinePOS.\nStruk: (link)",
        'qris_image' => 'qris/qris-minepos.png',
        'qris_name' => 'MinePOS',
        'cafe_name' => 'MinePOS',
    ];

    public function run(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            $existing = Setting::query()->where('key', $key)->first();

            if ($existing !== null && trim((string) $existing->value) !== '') {
                continue;
            }

            Setting::set($key, $value);
        }
    }
}
