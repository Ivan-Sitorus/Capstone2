<?php

namespace Tests\Feature\Storage;

use App\Services\MenuImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Storage\Support\RecordsStorageIo;
use Tests\TestCase;

class MenuImageServiceStorageTest extends TestCase
{
    use RecordsStorageIo;

    protected function setUp(): void
    {
        parent::setUp();

        config(['profiles.active' => 'vps']);
    }

    public function test_conversion_writes_webp_to_the_media_logical_disk(): void
    {
        Storage::fake('media');
        Storage::fake('public');

        $path = app(MenuImageService::class)
            ->convertAndStore(UploadedFile::fake()->image('menu.png', 1200, 900));

        $this->assertNotNull($path);
        $this->assertStringStartsWith('menus/', $path);
        $this->assertStringEndsWith('.webp', $path);

        Storage::disk('media')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        $binary = (string) Storage::disk('media')->get($path);
        $this->assertSame('RIFF', substr($binary, 0, 4));
        $this->assertSame('WEBP', substr($binary, 8, 4));
    }

    public function test_replacement_and_delete_use_the_media_logical_disk(): void
    {
        Storage::fake('media');
        Storage::fake('public');

        Storage::disk('media')->put('menus/old.webp', 'old');
        Storage::disk('public')->put('menus/old.webp', 'old-public');

        $service = app(MenuImageService::class);
        $newPath = $service->convertAndStore(
            UploadedFile::fake()->image('menu.png', 1200, 900),
            'menus/old.webp',
        );

        $this->assertNotNull($newPath);
        Storage::disk('media')->assertMissing('menus/old.webp');
        Storage::disk('public')->assertExists('menus/old.webp');
        Storage::disk('media')->assertExists($newPath);

        $service->delete($newPath);

        Storage::disk('media')->assertMissing($newPath);
        $this->assertNull($service->getImageUrl(null));
        $this->assertNull($service->getImageUrl(''));
    }

    public function test_image_url_uses_the_media_disk_url(): void
    {
        Storage::fake('media');

        $service = app(MenuImageService::class);

        $this->assertSame(
            Storage::disk('media')->url('menus/foto.webp'),
            $service->getImageUrl('menus/foto.webp'),
        );
    }

    public function test_vercel_media_uploads_use_the_cloud_media_disk(): void
    {
        config(['profiles.active' => 'vercel']);

        Storage::fake('media-s3', ['url' => 'https://cdn.example']);
        Storage::fake('public');
        Storage::fake('local');

        $service = app(MenuImageService::class);

        $path = $service->convertAndStore(UploadedFile::fake()->image('menu.png', 1200, 900));

        $this->assertNotNull($path);
        Storage::disk('media-s3')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(
            Storage::disk('media-s3')->url($path),
            $service->getImageUrl($path),
        );
    }

    public function test_replacement_writes_the_new_file_before_deleting_the_old_file(): void
    {
        $spy = $this->recordingDisk('media');

        $spy->put('menus/old.webp', 'old');
        $spy->operations = [];

        $path = app(MenuImageService::class)->convertAndStore(
            UploadedFile::fake()->image('menu.png', 1200, 900),
            'menus/old.webp',
        );

        $this->assertNotNull($path);

        $operations = array_column($spy->operations, 'operation');

        $this->assertSame('put', $operations[0]);
        $this->assertContains('delete', $operations);
        $this->assertLessThan(
            array_search('delete', $operations, true),
            array_search('put', $operations, true),
        );

        Storage::disk('media')->assertMissing('menus/old.webp');
        Storage::disk('media')->assertExists($path);
    }
}
