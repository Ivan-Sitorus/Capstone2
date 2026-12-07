<?php

namespace App\Support;

use App\Profiles\Profile;
use InvalidArgumentException;

/**
 * Cache key data mining yang deterministik dan ter-scope per profil deployment.
 *
 * Key memuat profil, tipe run, rentang tanggal, pilihan menu/bahan baku,
 * fingerprint data, dan versi pipeline. Profil diikat ke fingerprint oleh
 * `DataMiningFingerprint` (`vps@<sha256>`), sehingga service Python — yang
 * tidak menerima profil deployment secara eksplisit — menghasilkan string
 * yang sama dari field `fingerprint` pada body request. Dengan begitu cache
 * hit tetap benar dan data antar profil tidak pernah tercampur.
 *
 * TTL mengikuti `datamining.profiles.<profile>.cache_ttl`; Vercel/Android
 * memakai 0 karena cache array Vercel hanya per request dan Android tidak
 * menjalankan mining. Menaikkan `datamining.code_version` otomatis
 * menginvalidasi key lama.
 *
 * Side effects: none.
 */
final readonly class DataminingCacheKey
{
    public string $profile;

    public function __construct(
        public string $type,
        public ?string $dateFrom,
        public ?string $dateTo,
        public DataminingSelection $selection,
        public string $fingerprint,
        public string $codeVersion,
        ?string $profile = null,
    ) {
        $profile = trim($profile ?? Profile::fromConfig()->value);

        if (Profile::tryFrom($profile) === null) {
            throw new InvalidArgumentException(
                "Profil data mining tidak dikenal: {$profile}.",
            );
        }

        $this->profile = $profile;
    }

    public function toString(): string
    {
        $parts = [
            'datamining',
            self::segment($this->type),
            self::segment($this->dateFrom),
            self::segment($this->dateTo),
        ];

        foreach ($this->selection->cacheSegments() as $segment) {
            $parts[] = $segment;
        }

        $codeVersion = self::segment($this->codeVersion);

        $parts[] = self::segment($this->fingerprint);
        $parts[] = $codeVersion === '-' ? '3a' : $codeVersion;

        return implode(':', $parts);
    }

    /**
     * TTL cache efektif untuk profil key ini.
     */
    public function ttlSeconds(): int
    {
        $ttl = config('datamining.profiles.'.$this->profile.'.cache_ttl');

        if (! is_numeric($ttl)) {
            $ttl = config('datamining.cache_ttl', 0);
        }

        return max(0, (int) $ttl);
    }

    private static function segment(?string $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? '-' : $trimmed;
    }
}
