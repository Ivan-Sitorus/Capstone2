<?php

namespace Tests\Feature\Customer;

use App\Models\Order;
use App\Models\Setting;
use App\Support\CustomerSession;
use App\Support\StorageUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerPaymentStorageTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA_URL = 'https://media.minepos.test/storage';

    /**
     * @return array<string, list<string>>
     */
    private function sessionFor(Order $order): array
    {
        return [CustomerSession::ORDERS_KEY => [(string) $order->id]];
    }

    public function test_qris_page_resolves_the_static_qris_image_through_the_media_disk(): void
    {
        config(['profiles.active' => 'vps']);

        // Fake both payment disks so a wrong call site cannot fall through to
        // the real storage roots or a `public` disk URL.
        Storage::fake('media', ['url' => self::MEDIA_URL]);
        Storage::fake('private');

        Setting::set('qris_image', 'qris/qris-minepos.png');
        Setting::set('qris_name', 'MinePOS');

        $order = Order::factory()->create([
            'phone' => null,
            'status' => 'pending',
            'payment_method' => 'qris',
        ]);

        $expected = self::MEDIA_URL.'/qris/qris-minepos.png';

        $this->withSession($this->sessionFor($order))
            ->get(route('customer.payment.qris', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('qrisImage', $expected)
                ->where('qrisName', 'MinePOS')
                ->where('totalAmount', $order->total_amount)
            );

        $this->assertSame('media', StorageUrl::disk(StorageUrl::MEDIA));
        $this->assertSame($expected, Storage::disk('media')->url('qris/qris-minepos.png'));
        $this->assertStringNotContainsString('signature=', $expected);
    }

    public function test_qris_page_uses_the_cloud_media_disk_on_vercel_without_signing(): void
    {
        config(['profiles.active' => 'vercel']);

        Storage::fake('media-s3', ['url' => 'https://cdn.minepos.test/media']);
        Storage::fake('private-s3');

        Setting::set('qris_image', 'qris/qris-minepos.png');

        $order = Order::factory()->create([
            'phone' => null,
            'status' => 'pending',
            'payment_method' => 'qris',
        ]);

        $expected = 'https://cdn.minepos.test/media/qris/qris-minepos.png';

        $this->withSession($this->sessionFor($order))
            ->get(route('customer.payment.qris', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('qrisImage', $expected)
            );

        $this->assertSame('media-s3', StorageUrl::disk(StorageUrl::MEDIA));
        $this->assertStringNotContainsString('signature=', $expected);
        $this->assertStringNotContainsString('expiration=', $expected);
    }

    public function test_customer_payment_private_storage_urls_are_signed(): void
    {
        config(['profiles.active' => 'vps']);

        // The local private disk serves signed URLs without touching a file,
        // so this uses the real disk config instead of a fake.
        $url = StorageUrl::temporary('qris-proofs/bukti.png', 5);

        $this->assertNotNull($url);
        $this->assertSame('private', StorageUrl::disk(StorageUrl::PRIVATE));
        $this->assertStringContainsString('/private-storage/qris-proofs/bukti.png', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
    }

    public function test_qris_page_without_a_configured_image_does_not_fall_back_to_a_storage_url(): void
    {
        config(['profiles.active' => 'vps']);

        Storage::fake('media', ['url' => self::MEDIA_URL]);
        Storage::fake('private');

        Setting::set('qris_image', '');
        Setting::set('qris_name', '');

        $order = Order::factory()->create([
            'phone' => null,
            'status' => 'pending',
            'payment_method' => 'qris',
        ]);

        $this->withSession($this->sessionFor($order))
            ->get(route('customer.payment.qris', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('qrisImage', '')
            );
    }

    public function test_customer_payment_controllers_do_not_build_legacy_storage_urls(): void
    {
        $legacyAsset = 'asset'."('storage/";
        $legacyUrl = 'url'."('storage/";

        $files = File::glob(app_path('Http/Controllers/Customer/*.php'));

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);

            $this->assertStringNotContainsString($legacyAsset, $contents, $file);
            $this->assertStringNotContainsString($legacyUrl, $contents, $file);
        }
    }
}
