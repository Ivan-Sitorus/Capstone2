<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Sumber kebenaran tunggal untuk konten "Tentang Aplikasi" yang tampil di
 * panel admin, aplikasi kasir, dan web pelanggan publik. Hanya deskripsi yang
 * dapat diedit; metadata versi/pengembang/kontak berasal dari config agar tetap
 * hanya-baca bagi staf kafe.
 *
 * Transaction: no (baca/tulis setting tunggal).
 * Side effects: app_settings (deskripsi), cache `about_content`.
 * Caller: AboutSettingsPage, HandleInertiaRequests.
 */
class AboutService
{
    public const DESCRIPTION_KEY = 'about_description';

    private const CACHE_KEY = 'about_content';

    private const CACHE_TTL = 3600;

    /**
     * @return array{
     *     description: string,
     *     app_name: string,
     *     version: string,
     *     developer: string,
     *     contacts: array<int, array{label: string, value: string, href: string|null}>
     * }
     */
    public function content(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function (): array {
            return [
                'description' => $this->description(),
                'app_name' => (string) config('app_meta.name', config('app.name', 'MinePOS')),
                'version' => (string) config('app_meta.version', '1.0.0'),
                'developer' => (string) config('app_meta.developer', 'MinePOS'),
                'contacts' => $this->contacts(),
            ];
        });
    }

    public function description(): string
    {
        $description = Setting::get(self::DESCRIPTION_KEY);

        return filled($description) ? (string) $description : (string) config('app_meta.default_description', '');
    }

    public function saveDescription(string $description): void
    {
        Setting::set(self::DESCRIPTION_KEY, trim($description));

        Cache::forget(self::CACHE_KEY);
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Placeholder kontak hanya ditampilkan bila benar-benar dikonfigurasi.
     *
     * @return array<int, array{label: string, value: string, href: string|null}>
     */
    private function contacts(): array
    {
        $email = (string) config('app_meta.contact_email', '');
        $phone = (string) config('app_meta.contact_phone', '');
        $website = (string) config('app_meta.website', '');

        $contacts = [];

        if (filled($email)) {
            $contacts[] = ['label' => 'Email', 'value' => $email, 'href' => 'mailto:'.$email];
        }

        if (filled($phone)) {
            $contacts[] = ['label' => 'Telepon', 'value' => $phone, 'href' => 'tel:'.preg_replace('/[^0-9+]/', '', $phone)];
        }

        if (filled($website)) {
            $contacts[] = ['label' => 'Website', 'value' => $website, 'href' => $website];
        }

        return $contacts;
    }
}
