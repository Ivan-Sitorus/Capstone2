<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Filament\Resources\PrediksiBahanBakuResource;
use App\Filament\Resources\PrediksiMenuResource;
use App\Models\User;
use App\Profiles\ProfileManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PredictionResourceGateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<class-string>
     */
    private const RESOURCES = [
        PrediksiMenuResource::class,
        PrediksiBahanBakuResource::class,
    ];

    protected function tearDown(): void
    {
        config(['profiles.active' => 'vps']);
        $this->app->forgetInstance(ProfileManager::class);

        parent::tearDown();
    }

    #[DataProvider('profileAccess')]
    public function test_prediction_resource_visibility_follows_datamining_capability(string $profile, bool $expected): void
    {
        $this->useProfile($profile);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach (self::RESOURCES as $resource) {
            $this->assertSame(
                $expected,
                $resource::canViewAny(),
                "{$resource}::canViewAny() must be ".($expected ? 'true' : 'false')." on profile [{$profile}].",
            );
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function profileAccess(): array
    {
        return [
            'vps allows datamining_run' => ['vps', true],
            'vercel allows datamining_run' => ['vercel', true],
            'android cuts datamining_run' => ['android', false],
        ];
    }

    private function useProfile(string $profile): void
    {
        config(['profiles.active' => $profile]);
        $this->app->forgetInstance(ProfileManager::class);
    }
}
