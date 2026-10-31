<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rebrand persisted data dari POSMine ke MinePOS.
 *
 * - Mengganti nama hanya baris admin bawaan (email admin@minepos.com) yang
 *   masih memakai nama lama persis, sehingga nama pengguna kustom tidak ikut
 *   tertimpa.
 * - Mengganti branding lama persis pada setting QRIS/struk dan memindahkan
 *   path gambar QRIS lama ke nama berkas baru.
 * - Memindahkan berkas QRIS lama bila ada; bila tidak ada, path tetap
 *   diperbarui tanpa membuat berkas palsu.
 * - Membersihkan cache setting terkait agar nilai lama tidak tersaji lagi.
 *
 * Idempoten dan aman bila baris/berkas lama sudah tidak ada.
 */
return new class extends Migration
{
    private const LEGACY_BRAND = 'POSMine';

    private const BRAND = 'MinePOS';

    private const ADMIN_EMAIL = 'admin@minepos.com';

    private const LEGACY_ADMIN_NAME = 'Admin POSMine';

    private const ADMIN_NAME = 'Admin MinePOS';

    /** Setting QRIS/struk yang boleh memuat branding lama. */
    private const SETTING_KEYS = [
        'qris_name',
        'qris_image',
        'receipt_title',
        'receipt_header',
        'receipt_footer',
        'receipt_whatsapp_template',
    ];

    private const LEGACY_QRIS_IMAGE = 'qris/qris-posmine.png';

    private const QRIS_IMAGE = 'qris/qris-minepos.png';

    /** Cache turunan yang harus dibangun ulang setelah nilai setting berubah. */
    private const CACHE_KEYS = [
        'qris_settings',
        'setting_qris_name',
        'setting_qris_image',
        'setting_receipt_title',
        'setting_receipt_header',
        'setting_receipt_footer',
        'setting_receipt_whatsapp_template',
        'cafe_profile',
    ];

    public function up(): void
    {
        $this->renameSeededAdmin();
        $this->rebrandSettings();
        $this->renameQrisImage();
        $this->forgetCachedSettings();
    }

    public function down(): void
    {
        // Sengaja tidak membalik branding: nilai baru dapat sudah diedit
        // operator setelah migrasi ini, sehingga rollback data berisiko
        // menimpa perubahan yang sah.
    }

    private function renameSeededAdmin(): void
    {
        DB::table('users')
            ->where('email', self::ADMIN_EMAIL)
            ->where('role', 'admin')
            ->where('name', self::LEGACY_ADMIN_NAME)
            ->update([
                'name' => self::ADMIN_NAME,
                'updated_at' => now(),
            ]);
    }

    private function rebrandSettings(): void
    {
        DB::table('app_settings')
            ->whereIn('key', self::SETTING_KEYS)
            ->select('id', 'key', 'value')
            ->orderBy('id')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $value = (string) $row->value;
                    $rebranded = str_replace(self::LEGACY_BRAND, self::BRAND, $value);

                    if ($row->key === 'qris_image') {
                        $rebranded = str_replace(
                            self::LEGACY_QRIS_IMAGE,
                            self::QRIS_IMAGE,
                            $rebranded,
                        );
                    }

                    if ($rebranded === $value) {
                        continue;
                    }

                    DB::table('app_settings')
                        ->where('id', $row->id)
                        ->update([
                            'value' => $rebranded,
                            'updated_at' => now(),
                        ]);
                }
            });
    }

    private function renameQrisImage(): void
    {
        $disk = Storage::disk('public');

        if (! $disk->exists(self::LEGACY_QRIS_IMAGE)) {
            return;
        }

        if (! $disk->exists(self::QRIS_IMAGE)) {
            $disk->move(self::LEGACY_QRIS_IMAGE, self::QRIS_IMAGE);

            return;
        }

        // Kedua berkas ada: buang berkas lama hanya bila isinya identik agar
        // tidak ada data yang hilang bila nama baru ternyata berbeda.
        if ($disk->get(self::LEGACY_QRIS_IMAGE) === $disk->get(self::QRIS_IMAGE)) {
            $disk->delete(self::LEGACY_QRIS_IMAGE);
        }
    }

    private function forgetCachedSettings(): void
    {
        foreach (self::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
    }
};
