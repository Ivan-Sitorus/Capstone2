<?php

namespace Tests\Feature\Storage;

use App\Support\StorageUrl;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class StorageUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['profiles.active' => 'vps']);
    }

    public function test_scoped_files_do_not_build_legacy_storage_urls(): void
    {
        $legacyAsset = 'asset'."('storage/";
        $legacyUrl = 'url'."('storage/";

        $files = [
            base_path('app/Support/StorageUrl.php'),
            base_path('config/filesystems.php'),
            base_path('app/Actions/UploadQrisProofAction.php'),
            base_path('app/Services/CafeProfileService.php'),
            base_path('app/Services/MenuImageService.php'),
        ];

        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);

            $this->assertStringNotContainsString($legacyAsset, $contents, $file);
            $this->assertStringNotContainsString($legacyUrl, $contents, $file);
        }
    }

    public function test_every_profile_maps_exactly_the_three_logical_disks(): void
    {
        foreach (['vps', 'vercel', 'android'] as $profile) {
            $this->assertSame(
                ['media', 'private', 'exports'],
                array_keys((array) config('filesystems.logical_disks.'.$profile)),
                $profile,
            );
        }
    }

    public function test_vps_and_android_profiles_use_local_disks(): void
    {
        foreach (['vps', 'android'] as $profile) {
            config(['profiles.active' => $profile]);

            $this->assertSame('media', StorageUrl::disk('media'), $profile);
            $this->assertSame('private', StorageUrl::disk('private'), $profile);
            $this->assertSame('exports', StorageUrl::disk('exports'), $profile);

            $this->assertSame('local', config('filesystems.disks.media.driver'), $profile);
            $this->assertSame('local', config('filesystems.disks.private.driver'), $profile);
            $this->assertSame('local', config('filesystems.disks.exports.driver'), $profile);
        }
    }

    public function test_vercel_profile_uses_cloud_disks(): void
    {
        config(['profiles.active' => 'vercel']);

        $this->assertSame('media-s3', StorageUrl::disk('media'));
        $this->assertSame('private-s3', StorageUrl::disk('private'));
        $this->assertSame('exports-s3', StorageUrl::disk('exports'));

        foreach (['media-s3', 'private-s3', 'exports-s3'] as $disk) {
            $this->assertSame('s3', config('filesystems.disks.'.$disk.'.driver'), $disk);
        }

        $this->assertSame('public', config('filesystems.disks.media-s3.visibility'));
        $this->assertSame('private', config('filesystems.disks.private-s3.visibility'));
        $this->assertSame('private', config('filesystems.disks.exports-s3.visibility'));
    }

    public function test_public_url_uses_the_media_disk(): void
    {
        Storage::fake('media');

        $url = StorageUrl::public('menus/contoh.webp');

        $this->assertNotNull($url);
        $this->assertStringContainsString('menus/contoh.webp', $url);
        $this->assertSame(Storage::disk('media')->url('menus/contoh.webp'), $url);
        $this->assertNull(StorageUrl::public(null));
        $this->assertNull(StorageUrl::public(''));
    }

    public function test_public_url_uses_the_cloud_media_disk_on_vercel(): void
    {
        config(['profiles.active' => 'vercel']);
        Storage::fake('media-s3');

        $url = StorageUrl::public('menus/contoh.webp');

        $this->assertNotNull($url);
        $this->assertStringContainsString('menus/contoh.webp', $url);
        $this->assertSame(Storage::disk('media-s3')->url('menus/contoh.webp'), $url);
    }

    public function test_temporary_url_uses_the_private_disk_with_a_ttl(): void
    {
        Storage::fake('private');

        $before = now()->addMinutes(5)->getTimestamp();
        $url = StorageUrl::temporary('qris-proofs/bukti.png', 5);
        $after = now()->addMinutes(5)->getTimestamp();

        $this->assertNotNull($url);
        $this->assertStringContainsString('qris-proofs/bukti.png', $url);
        $this->assertStringContainsString('expiration=', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('expiration', $query);
        $this->assertGreaterThanOrEqual($before, (int) $query['expiration']);
        $this->assertLessThanOrEqual($after, (int) $query['expiration']);
        $this->assertNull(StorageUrl::temporary(null, 5));
        $this->assertNull(StorageUrl::temporary('', 5));
    }

    public function test_temporary_url_uses_the_cloud_private_disk_on_vercel(): void
    {
        config(['profiles.active' => 'vercel']);
        Storage::fake('private-s3');

        $before = now()->addMinutes(10)->getTimestamp();
        $url = StorageUrl::temporary('qris-proofs/bukti.png', 10);
        $after = now()->addMinutes(10)->getTimestamp();

        $this->assertNotNull($url);
        $this->assertStringContainsString('qris-proofs/bukti.png', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('expiration', $query);
        $this->assertGreaterThanOrEqual($before, (int) $query['expiration']);
        $this->assertLessThanOrEqual($after, (int) $query['expiration']);
    }

    public function test_temporary_url_can_target_the_exports_disk(): void
    {
        Storage::fake('exports');

        $url = StorageUrl::temporary('reports/laporan.xlsx', 10, 'exports');

        $this->assertNotNull($url);
        $this->assertStringContainsString('reports/laporan.xlsx', $url);
    }

    public function test_local_private_temporary_url_is_signed(): void
    {
        $url = StorageUrl::temporary('qris-proofs/bukti.png', 5);

        $this->assertNotNull($url);
        $this->assertStringContainsString('/private-storage/qris-proofs/bukti.png', $url);
        $this->assertStringContainsString('signature=', $url);
    }

    public function test_unknown_logical_disk_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StorageUrl::disk('unknown');
    }

    public function test_missing_profile_mapping_fails_closed(): void
    {
        config(['filesystems.logical_disks.vps' => []]);

        $this->expectException(RuntimeException::class);

        StorageUrl::disk('media');
    }

    public function test_invalid_temporary_ttl_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StorageUrl::temporary('qris-proofs/bukti.png', 0);
    }
}
