<?php

namespace Tests\Feature\Models;

use App\Models\Menu;
use App\Support\StorageUrl;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MenuStorageUrlTest extends TestCase
{
    public function test_image_url_uses_the_local_media_disk_url(): void
    {
        config(['profiles.active' => 'vps']);
        Storage::fake('media', ['url' => 'https://media.minepos.test/storage']);

        $menu = new Menu(['image' => 'menus/kopi-robusta.webp']);

        $expected = 'https://media.minepos.test/storage/menus/kopi-robusta.webp';

        $this->assertSame('media', StorageUrl::disk(StorageUrl::MEDIA));
        $this->assertSame($expected, $menu->image_url);
        $this->assertSame($expected, Storage::disk('media')->url('menus/kopi-robusta.webp'));
        $this->assertSame($expected, $menu->toArray()['image_url']);
    }

    public function test_image_url_uses_the_s3_media_disk_url_on_vercel_without_signing(): void
    {
        config(['profiles.active' => 'vercel']);
        Storage::fake('media-s3', ['url' => 'https://cdn.minepos.test/media']);

        $menu = new Menu(['image' => 'menus/kopi-robusta.webp']);

        $url = $menu->image_url;

        $this->assertSame('media-s3', StorageUrl::disk(StorageUrl::MEDIA));
        $this->assertSame('https://cdn.minepos.test/media/menus/kopi-robusta.webp', $url);
        $this->assertSame(Storage::disk('media-s3')->url('menus/kopi-robusta.webp'), $url);
        $this->assertStringNotContainsString('signature=', (string) $url);
        $this->assertStringNotContainsString('expiration=', (string) $url);
        $this->assertStringNotContainsString('X-Amz-Signature=', (string) $url);
    }

    public function test_null_and_empty_image_keep_the_null_fallback(): void
    {
        config(['profiles.active' => 'vps']);
        Storage::fake('media');

        foreach ([null, ''] as $image) {
            $menu = new Menu(['image' => $image]);

            $this->assertNull($menu->image_url);
            $this->assertArrayHasKey('image_url', $menu->toArray());
            $this->assertNull($menu->toArray()['image_url']);
        }

        $this->assertNull((new Menu)->image_url);
    }

    public function test_model_sources_do_not_build_legacy_storage_urls(): void
    {
        $legacyAsset = 'asset'."('storage/";
        $legacyUrl = 'url'."('storage/";

        foreach (File::allFiles(app_path('Models')) as $file) {
            $contents = (string) file_get_contents($file->getPathname());

            $this->assertStringNotContainsString($legacyAsset, $contents, $file->getPathname());
            $this->assertStringNotContainsString($legacyUrl, $contents, $file->getPathname());
        }
    }
}
