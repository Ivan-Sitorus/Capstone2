<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\StorageUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Format;
use Intervention\Image\Laravel\Facades\Image;

/**
 * Identitas kafe (nama, logo, gambar hero, alamat, kontak, sosial) dari satu
 * sumber yang dapat diedit. Gambar selalu dikonversi ke WebP di disk logis
 * `media` dan disimpan dengan hash konten pada nama berkas agar penggantian
 * berkas merusak cache browser tanpa perlu flush cache global.
 *
 * Transaction: satu transaksi DB untuk menyimpan identitas; berkas lama baru
 * dihapus setelah transaksi selesai. Tidak ada I/O berkas di dalam transaksi.
 * Side effects: app_settings, cache `cafe_profile`, disk logis `media`.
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
        /** @var array<string, true> $pathsToDelete */
        $pathsToDelete = [];

        DB::transaction(function () use ($data, $reset, &$pathsToDelete): void {
            foreach (self::TEXT_KEYS as $field => $settingKey) {
                if (array_key_exists($field, $data)) {
                    Setting::set($settingKey, trim((string) $data[$field]));
                }
            }

            foreach (self::IMAGE_KEYS as $kind => $settingKey) {
                if (! empty($reset[$kind])) {
                    $oldPath = $this->storedPath($kind);

                    if ($oldPath !== null) {
                        $pathsToDelete[$oldPath] = true;
                    }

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
                            $pathsToDelete[$oldPath] = true;
                            Setting::set($settingKey, '');
                        }
                    }

                    continue;
                }

                $oldPath = $this->storedPath($kind);

                if ($newPath !== $oldPath) {
                    if ($oldPath !== null) {
                        $pathsToDelete[$oldPath] = true;
                    }

                    Setting::set($settingKey, $newPath);
                }
            }
        });

        // I/O berkas sengaja dilakukan setelah transaksi: jika penyimpanan DB
        // gagal, berkas lama tetap utuh dan masih cocok dengan path di DB.
        foreach (array_keys($pathsToDelete) as $path) {
            $this->deleteStoredFile($path);
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Konversi gambar yang diunggah ke WebP dan simpan di disk logis `media`.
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
        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->put($path, $binary);

        return $path;
    }

    public function resetImage(string $kind): void
    {
        $settingKey = self::IMAGE_KEYS[$kind] ?? null;

        if ($settingKey === null) {
            return;
        }

        $oldPath = $this->storedPath($kind);

        Setting::set($settingKey, '');
        $this->deleteStoredFile($oldPath);

        Cache::forget(self::CACHE_KEY);
    }

    public function imageUrl(?string $path): ?string
    {
        return StorageUrl::public($path);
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
        if ($path === null || $path === '') {
            return;
        }

        $disk = Storage::disk(StorageUrl::disk(StorageUrl::MEDIA));

        if ($disk->exists($path)) {
            $disk->delete($path);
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
