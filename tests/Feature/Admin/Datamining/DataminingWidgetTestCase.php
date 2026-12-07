<?php

namespace Tests\Feature\Admin\Datamining;

use App\Enums\UserRole;
use App\Models\DataminingRun;
use App\Models\User;
use App\Support\DataminingPayload;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;
use Tests\TestCase;

abstract class DataminingWidgetTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
        $this->actingAsAdmin();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    protected function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin, 'admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    protected function createRun(string $type, ?array $payload = null): DataminingRun
    {
        return DataminingRun::create([
            'type' => $type,
            'status' => 'completed',
            'parameters' => ['date_from' => '2026-11-01', 'date_to' => '2026-11-07'],
            'payload' => $payload ?? $this->fixtureFor($type),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function fixtureFor(string $type): array
    {
        return match ($type) {
            'association' => DataminingWidgetFixtures::association(),
            'clustering' => DataminingWidgetFixtures::menuClustering(),
            'clustering-bahan-baku' => DataminingWidgetFixtures::ingredientClustering(),
            'prediction' => DataminingWidgetFixtures::menuPrediction(),
            'prediction-bahan-baku' => DataminingWidgetFixtures::ingredientPrediction(),
            default => throw new \InvalidArgumentException("Tipe fixture tidak dikenal: {$type}"),
        };
    }

    protected function widget(string $class, array $parameters = []): Testable
    {
        return Livewire::test($class, $parameters);
    }

    protected function invoke(object $widget, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionMethod($widget, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($widget, $arguments);
    }
}
