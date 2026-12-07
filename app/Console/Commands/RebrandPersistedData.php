<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Rebrand data persisten POSMine -> MinePOS: nama admin bawaan, setting
 * QRIS/struk, berkas QRIS lama, dan cache turunannya.
 *
 * Pengganti data migration `2026_10_31_000001_rebrand_persisted_posmine_to_minepos`
 * yang diarsipkan ke `database/migrations-archive/`. Hanya menyentuh baris/berkas
 * yang sudah ada; tidak membuat data seed. Idempoten dan mendukung `--dry-run`
 * tanpa efek samping database, storage, maupun cache.
 */
class RebrandPersistedData extends Command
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

    protected $signature = 'minepos:rebrand-files
        {--dry-run : Laporkan perubahan tanpa menulis database, storage, atau cache}';

    protected $description = 'Rebrand data persisten POSMine menjadi MinePOS (admin, setting, QRIS, cache)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $admin = Schema::hasTable('users')
            ? $this->renameSeededAdmin($dryRun)
            : 0;

        $settings = Schema::hasTable('app_settings')
            ? $this->rebrandSettings($dryRun)
            : 0;

        $qris = $this->renameQrisImage($dryRun);

        if (! $dryRun) {
            $this->forgetCachedSettings();
        }

        $this->info(sprintf(
            'Rebrand complete: admin=%d, settings=%d, qris=%s, cache=%s, dry-run: %s.',
            $admin,
            $settings,
            $qris,
            $dryRun ? 'untouched' : 'cleared',
            $dryRun ? 'yes' : 'no',
        ));

        return self::SUCCESS;
    }

    private function renameSeededAdmin(bool $dryRun): int
    {
        $query = DB::table('users')
            ->where('email', self::ADMIN_EMAIL)
            ->where('role', 'admin')
            ->where('name', self::LEGACY_ADMIN_NAME);

        $count = (clone $query)->count();

        if ($count > 0 && ! $dryRun) {
            (clone $query)->update([
                'name' => self::ADMIN_NAME,
                'updated_at' => now(),
            ]);
        }

        return $count;
    }

    private function rebrandSettings(bool $dryRun): int
    {
        $changed = 0;

        DB::table('app_settings')
            ->whereIn('key', self::SETTING_KEYS)
            ->select('id', 'key', 'value')
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$changed, $dryRun): void {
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

                    $changed++;

                    if ($dryRun) {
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

        return $changed;
    }

    private function renameQrisImage(bool $dryRun): string
    {
        $disk = Storage::disk('public');

        if (! $disk->exists(self::LEGACY_QRIS_IMAGE)) {
            return 'no-file';
        }

        if (! $disk->exists(self::QRIS_IMAGE)) {
            if (! $dryRun) {
                $disk->move(self::LEGACY_QRIS_IMAGE, self::QRIS_IMAGE);
            }

            return $dryRun ? 'would-move' : 'moved';
        }

        // Kedua berkas ada: buang berkas lama hanya bila isinya identik agar
        // tidak ada data yang hilang bila nama baru ternyata berbeda.
        if ($disk->get(self::LEGACY_QRIS_IMAGE) === $disk->get(self::QRIS_IMAGE)) {
            if (! $dryRun) {
                $disk->delete(self::LEGACY_QRIS_IMAGE);
            }

            return $dryRun ? 'would-delete-identical' : 'deleted-identical';
        }

        return 'conflict';
    }

    private function forgetCachedSettings(): void
    {
        foreach (self::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
    }
}
