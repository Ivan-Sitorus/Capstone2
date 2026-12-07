<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * Default persisted settings. All branding values use MinePOS (never the
     * legacy POSMine spelling). `Setting::set` is an updateOrCreate keyed by
     * `app_settings.key`, so re-running this seeder never creates duplicates.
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
            Setting::set($key, $value);
        }
    }
}
