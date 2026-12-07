<?php

namespace Tests\Feature\Storage;

use App\Models\Setting;
use App\Services\CafeProfileService;
use App\Support\StorageUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Storage\Support\RecordsStorageIo;
use Tests\TestCase;

/**
 * P4-03: cafe logo/hero assets live on the profile-aware logical `media` disk,
 * resolve through StorageUrl, and old files are removed only after the DB
 * transaction that saves their replacement has completed.
 */
class CafeProfileStorageTest extends TestCase
{
    use RecordsStorageIo, RefreshDatabase;

    public function test_logo_and_hero_follow_the_media_logical_disk_per_profile(): void
    {
        foreach (['vps', 'android', 'vercel'] as $profile) {
            config(['profiles.active' => $profile]);

            $physicalDisk = StorageUrl::disk(StorageUrl::MEDIA);
            $mediaUrl = 'https://media.example/'.$profile;

            Storage::fake($physicalDisk, ['url' => $mediaUrl]);
            Storage::fake('public');
            Storage::fake('local');

            $service = app(CafeProfileService::class);
            $service->forget();

            $logo = $service->storeImage(UploadedFile::fake()->image('logo.png', 1200, 800), 'logo');
            $hero = $service->storeImage(UploadedFile::fake()->image('hero.png', 2000, 1200), 'hero');

            $this->assertStringStartsWith('cafe/logo-', $logo, $profile);
            $this->assertStringStartsWith('cafe/hero-', $hero, $profile);
            $this->assertStringEndsWith('.webp', $logo, $profile);
            $this->assertStringEndsWith('.webp', $hero, $profile);

            Storage::disk($physicalDisk)->assertExists($logo);
            Storage::disk($physicalDisk)->assertExists($hero);
            Storage::disk('public')->assertMissing($logo);
            Storage::disk('public')->assertMissing($hero);
            Storage::disk('local')->assertMissing($logo);
            Storage::disk('local')->assertMissing($hero);

            $this->assertSame(
                $mediaUrl.'/'.$logo,
                $service->imageUrl($logo),
                $profile,
            );
            $this->assertSame(
                Storage::disk($physicalDisk)->url($logo),
                $service->imageUrl($logo),
                $profile,
            );
        }
    }

    public function test_replacing_and_resetting_images_use_the_media_logical_disk(): void
    {
        config(['profiles.active' => 'vps']);

        Storage::fake(StorageUrl::disk(StorageUrl::MEDIA));
        Storage::fake('public');

        $service = app(CafeProfileService::class);
        $service->forget();

        $oldPath = 'cafe/logo-old.webp';
        $newPath = 'cafe/logo-new.webp';

        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->put($oldPath, 'old-media');
        Storage::disk('public')->put($oldPath, 'old-public');
        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->put($newPath, 'new-media');

        Setting::set('cafe_logo_path', $oldPath);

        $service->saveIdentity(['logo_path' => $newPath]);

        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->assertMissing($oldPath);
        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->assertExists($newPath);
        Storage::disk('public')->assertExists($oldPath);
        $this->assertSame($newPath, $service->profile()['logo_path']);

        $service->resetImage('logo');

        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->assertMissing($newPath);
        $this->assertNull($service->profile()['logo_path']);
        $this->assertNull($service->profile()['logo_url']);
    }

    public function test_identity_save_does_not_touch_files_inside_its_database_transaction(): void
    {
        config(['profiles.active' => 'vps']);

        $spy = $this->recordingDisk(StorageUrl::disk(StorageUrl::MEDIA));

        $oldPath = 'cafe/logo-old.webp';
        $newPath = 'cafe/logo-new.webp';

        $spy->put($oldPath, 'old-media');
        $spy->put($newPath, 'new-media');
        $spy->operations = [];

        Setting::set('cafe_logo_path', $oldPath);
        app(CafeProfileService::class)->forget();

        $baselineTransactionLevel = DB::transactionLevel();
        app(CafeProfileService::class)->saveIdentity(['logo_path' => $newPath]);

        $this->assertNotSame([], $spy->operations);

        foreach ($spy->operations as $operation) {
            $this->assertSame(
                $baselineTransactionLevel,
                $operation['level'],
                $operation['operation'].' berjalan di dalam transaksi simpan identitas.',
            );
        }

        $this->assertContains('delete', array_column($spy->operations, 'operation'));
        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->assertMissing($oldPath);
        Storage::disk(StorageUrl::disk(StorageUrl::MEDIA))->assertExists($newPath);
    }
}
