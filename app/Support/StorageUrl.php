<?php

namespace App\Support;

use App\Profiles\Profile;
use DateTimeInterface;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pintu tunggal URL penyimpanan untuk disk logis `media`, `private`, dan
 * `exports`.
 *
 * Pemetaan disk logis ke disk fisik berada di config/filesystems.php dan
 * dipilih menurut profil deployment. Pemanggil tidak membaca APP_PROFILE,
 * tidak menyusun URL `storage/...` sendiri, dan disk logis yang tidak dikenal
 * selalu gagal (fail closed).
 */
final class StorageUrl
{
    public const MEDIA = 'media';

    public const PRIVATE = 'private';

    public const EXPORTS = 'exports';

    public const DEFAULT_TTL_MINUTES = 15;

    /** @var list<string> */
    private const LOGICAL_DISKS = [self::MEDIA, self::PRIVATE, self::EXPORTS];

    private function __construct() {}

    /**
     * Nama disk fisik untuk satu disk logis pada profil aktif.
     */
    public static function disk(string $logical): string
    {
        if (! in_array($logical, self::LOGICAL_DISKS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown logical storage disk [%s]. Allowed disks: %s.',
                $logical,
                implode(', ', self::LOGICAL_DISKS),
            ));
        }

        $profile = Profile::fromConfig()->value;

        $mapping = config('filesystems.logical_disks.'.$profile);

        // config/profiles.php tetap menjadi tempat pemetaan alternatif bila
        // suatu deployment menaruh map storage di sana.
        if (! is_array($mapping) || ! isset($mapping[$logical])) {
            $mapping = config('profiles.profiles.'.$profile.'.storage');
        }

        $physicalDisk = is_array($mapping) ? ($mapping[$logical] ?? null) : null;

        if (! is_string($physicalDisk) || $physicalDisk === '') {
            throw new RuntimeException(sprintf(
                'Logical storage disk [%s] is not mapped for profile [%s].',
                $logical,
                $profile,
            ));
        }

        return $physicalDisk;
    }

    /**
     * URL publik untuk berkas pada disk logis `media`.
     */
    public static function public(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk(self::disk(self::MEDIA))->url($path);
    }

    /**
     * URL bertanda tangan berumur pendek untuk berkas privat.
     *
     * TTL berupa jumlah menit (default 15) atau DateTimeInterface. Disk logis
     * dapat diganti lewat argumen ketiga, misalnya `exports` untuk unduhan
     * laporan.
     */
    public static function temporary(
        ?string $path,
        int|DateTimeInterface $ttl = self::DEFAULT_TTL_MINUTES,
        string $logical = self::PRIVATE,
    ): ?string {
        if ($path === null || $path === '') {
            return null;
        }

        if (is_int($ttl)) {
            if ($ttl < 1) {
                throw new InvalidArgumentException('Temporary URL TTL must be at least one minute.');
            }

            $expiration = now()->addMinutes($ttl);
        } else {
            $expiration = $ttl;
        }

        return Storage::disk(self::disk($logical))->temporaryUrl($path, $expiration);
    }
}
