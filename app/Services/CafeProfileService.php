<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Format;
use Intervention\Image\Laravel\Facades\Image;

/**
 * Identitas kafe (nama, logo, gambar hero, alamat, kontak, sosial) dari satu
 * sumber yang dapat diedit. Gambar selalu dikonversi ke WebP di disk publik
 * dan disimpan dengan hash konten pada nama berkas agar penggantian berkas
 * merusak cache browser tanpa perlu flush cache global.
 *
 * Transaction: no.
 * Side effects: app_settings, cache `cafe_profile`, public disk images.
 * Caller: CafeProfileSettingsPage, HandleInertiaRequests, ReceiptController.
 */
class CafeProfileService
{
    public const DEFAULT_NAME = 'MinePOS';

    private const CACHE_KEY = 'cafe_profile';

    private const CACHE_TTL = 3600;

    /** @var array<string, string> */
    private const TEXT_KEYS = [
        'name' => 'cafe_name',
        'address' => 'cafe_address',
        'phone' => 'cafe_phone',
        'instagram' => 'cafe_instagram',
        'whatsapp' => 'cafe_whatsapp',
        'email' => 'cafe_email',
    ];

    /** @var array<string, string> */
    private const IMAGE_KEYS = [
        'logo' => 'cafe_logo_path',
        'hero' => 'cafe_hero_path',
    ];

    /**
     * @return array{
     *     name: string,
     *     logo_path: string|null,
     *     logo_url: string|null,
     *     hero_path: string|null,
     *     hero_url: string|null,
     *     address: string,
     *     phone: string,
     *     instagram: string,
     *     whatsapp: string,
     *     whatsapp_number: string,
     *     email: string
     * }
     */
    public function profile(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function (): array {
            $logoPath = $this->storedPath('logo');
            $heroPath = $this->storedPath('hero');
            $name = trim((string) Setting::get(self::TEXT_KEYS['name'], ''));

            return [
                'name' => $name !== '' ? $name : self::DEFAULT_NAME,
                'logo_path' => $logoPath,
                'logo_url' => $this->imageUrl($logoPath),
                'hero_path' => $heroPath,
                'hero_url' => $this->imageUrl($heroPath),
                'address' => (string) Setting::get(self::TEXT_KEYS['address'], ''),
                'phone' => (string) Setting::get(self::TEXT_KEYS['phone'], ''),
                'instagram' => (string) Setting::get(self::TEXT_KEYS['instagram'], ''),
                'whatsapp' => (string) Setting::get(self::TEXT_KEYS['whatsapp'], ''),
                'whatsapp_number' => $this->normalizeWhatsAppNumber(
                    (string) Setting::get(self::TEXT_KEYS['whatsapp'], '')
                    ?: (string) Setting::get(self::TEXT_KEYS['phone'], ''),
                ),
                'email' => (string) Setting::get(self::TEXT_KEYS['email'], ''),
            ];
        });
    }

    /**
     * Simpan field identitas yang dapat diedit. `$data` dapat berisi name, address,
     * phone, instagram, whatsapp, email, logo_path, dan hero_path. Memberikan
     * flag `$reset` untuk sebuah gambar menghapus berkas tersimpan dan memulihkan
     * placeholder default.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, bool>  $reset
     */
    public function saveIdentity(array $data, array $reset = []): void
    {
        foreach (self::TEXT_KEYS as $field => $settingKey) {
            if (array_key_exists($field, $data)) {
                Setting::set($settingKey, trim((string) $data[$field]));
            }
        }

        foreach (self::IMAGE_KEYS as $kind => $settingKey) {
            if (! empty($reset[$kind])) {
                $this->deleteStoredFile($this->storedPath($kind));
                Setting::set($settingKey, '');

                continue;
            }

            $newPath = array_key_exists($kind.'_path', $data) ? (string) $data[$kind.'_path'] : null;

            if ($newPath === null || $newPath === '') {
                // File dihapus lewat tombol hapus FileUpload (tanpa menekan
                // tombol Reset): perlakukan sama seperti reset.
                if (array_key_exists($kind.'_path', $data)) {
                    $oldPath = $this->storedPath($kind);

                    if ($oldPath !== null) {
                        $this->deleteStoredFile($oldPath);
                        Setting::set($settingKey, '');
                    }
                }

                continue;
            }

            $oldPath = $this->storedPath($kind);

            if ($newPath !== $oldPath) {
                $this->deleteStoredFile($oldPath);
                Setting::set($settingKey, $newPath);
            }
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Konversi gambar yang diunggah ke WebP dan simpan di disk publik.
     * Hash konten pada nama berkas berfungsi sebagai versi pemecah cache.
     */
    public function storeImage(UploadedFile $file, string $kind): string
    {
        [$width, $height] = $kind === 'logo' ? [512, 512] : [1600, 900];

        $image = Image::decode($file);
        $image->cover($width, $height);

        $encoded = $image->encodeUsingFormat(Format::WEBP, quality: 82);
        $binary = base64_decode($encoded->toBase64());
        $hash = substr(hash('sha256', $binary), 0, 12);

        $path = "cafe/{$kind}-{$hash}.webp";
        Storage::disk('public')->put($path, $binary);

        return $path;
    }

    public function resetImage(string $kind): void
    {
        $settingKey = self::IMAGE_KEYS[$kind] ?? null;

        if ($settingKey === null) {
            return;
        }

        $this->deleteStoredFile($this->storedPath($kind));
        Setting::set($settingKey, '');

        Cache::forget(self::CACHE_KEY);
    }

    public function imageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function storedPath(string $kind): ?string
    {
        $settingKey = self::IMAGE_KEYS[$kind] ?? null;

        if ($settingKey === null) {
            return null;
        }

        $path = Setting::get($settingKey);

        return filled($path) ? (string) $path : null;
    }

    private function deleteStoredFile(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * Normalkan nomor telepon Indonesia menjadi digit internasional (62...)
     * agar dapat langsung dimasukkan ke URL wa.me.
     */
    private function normalizeWhatsAppNumber(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }
}
