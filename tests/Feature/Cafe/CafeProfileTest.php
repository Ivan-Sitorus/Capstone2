<?php

namespace Tests\Feature\Cafe;

use App\Filament\Pages\CafeProfileSettingsPage;
use App\Models\Setting;
use App\Models\User;
use App\Services\CafeProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CafeProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_identity_page_renders_and_saves_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/identitas-cafe')
            ->assertOk()
            ->assertSee('Identitas Cafe');

        Livewire::test(CafeProfileSettingsPage::class)
            ->set('data.name', 'Kopi Senja')
            ->set('data.whatsapp', '0812-1111-2222')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Kopi Senja', Setting::get('cafe_name'));
        $this->assertSame('6281211112222', app(CafeProfileService::class)->profile()['whatsapp_number']);
    }

    public function test_brand_falls_back_to_minepos_when_no_setting_exists(): void
    {
        $profile = app(CafeProfileService::class)->profile();

        $this->assertSame('MinePOS', $profile['name']);
        $this->assertNull($profile['logo_url']);
        $this->assertNull($profile['hero_url']);
        $this->assertSame('', $profile['whatsapp_number']);
    }

    public function test_uploaded_images_are_converted_to_webp_with_a_hashed_filename(): void
    {
        Storage::fake('public');

        $service = app(CafeProfileService::class);

        $logo = $service->storeImage(UploadedFile::fake()->image('logo.jpg', 1200, 800), 'logo');
        $hero = $service->storeImage(UploadedFile::fake()->image('hero.jpg', 2000, 1200), 'hero');

        $this->assertStringStartsWith('cafe/logo-', $logo);
        $this->assertStringEndsWith('.webp', $logo);
        $this->assertStringStartsWith('cafe/hero-', $hero);
        $this->assertStringEndsWith('.webp', $hero);

        Storage::disk('public')->assertExists($logo);
        Storage::disk('public')->assertExists($hero);

        // Berkas WebP diawali RIFF....WEBP; ini membuktikan konversi berjalan.
        $this->assertSame('RIFF', substr(Storage::disk('public')->get($logo), 0, 4));
        $this->assertSame('WEBP', substr(Storage::disk('public')->get($logo), 8, 4));
    }

    public function test_identity_save_persists_fields_and_invalidates_the_profile_cache(): void
    {
        Storage::fake('public');

        $service = app(CafeProfileService::class);
        $path = $service->storeImage(UploadedFile::fake()->image('logo.png', 800, 800), 'logo');

        // Hangatkan cache sebelum menyimpan agar dapat dibuktikan cache diperbarui.
        $this->assertSame('MinePOS', $service->profile()['name']);

        $service->saveIdentity([
            'name' => 'Kopi Kita',
            'address' => 'Jl. Melati 1',
            'phone' => '0812-3456-789',
            'instagram' => '@kopikita',
            'whatsapp' => '081234567890',
            'email' => 'halo@kopikita.test',
            'logo_path' => $path,
        ]);

        $profile = $service->profile();

        $this->assertSame('Kopi Kita', $profile['name']);
        $this->assertSame('Jl. Melati 1', $profile['address']);
        $this->assertSame('0812-3456-789', $profile['phone']);
        $this->assertSame('@kopikita', $profile['instagram']);
        $this->assertSame('6281234567890', $profile['whatsapp_number']);
        $this->assertSame('halo@kopikita.test', $profile['email']);
        $this->assertSame($path, $profile['logo_path']);
        $this->assertNotNull($profile['logo_url']);
    }

    public function test_replacing_a_logo_deletes_the_previous_file(): void
    {
        Storage::fake('public');

        $service = app(CafeProfileService::class);

        $first = 'cafe/logo-old.webp';
        $second = 'cafe/logo-new.webp';

        Storage::disk('public')->put($first, 'old-binary');
        Storage::disk('public')->put($second, 'new-binary');

        $service->saveIdentity(['logo_path' => $first]);
        $service->saveIdentity(['logo_path' => $second]);

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertSame($second, $service->profile()['logo_path']);
    }

    public function test_reset_removes_the_image_and_restores_the_default_state(): void
    {
        Storage::fake('public');

        $service = app(CafeProfileService::class);
        $path = $service->storeImage(UploadedFile::fake()->image('logo.webp', 512, 512), 'logo');
        $service->saveIdentity(['logo_path' => $path]);

        $service->resetImage('logo');

        Storage::disk('public')->assertMissing($path);

        $profile = $service->profile();
        $this->assertNull($profile['logo_path']);
        $this->assertNull($profile['logo_url']);
    }

    public function test_reset_flag_on_save_removes_the_current_image(): void
    {
        Storage::fake('public');

        $service = app(CafeProfileService::class);
        $path = $service->storeImage(UploadedFile::fake()->image('logo.webp', 512, 512), 'logo');
        $service->saveIdentity(['logo_path' => $path]);

        $service->saveIdentity(['logo_path' => $path], ['logo' => true]);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull($service->profile()['logo_path']);
    }
}
