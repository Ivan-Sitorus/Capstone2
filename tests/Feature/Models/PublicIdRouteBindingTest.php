<?php

namespace Tests\Feature\Models;

use App\Models\Menu;
use App\Models\Order;
use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicIdRouteBindingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(SubstituteBindings::class)
            ->get('/__p2_11/menus/{menu}', fn (Menu $menu) => response()->json(['id' => $menu->id]));

        Route::middleware(SubstituteBindings::class)
            ->get('/__p2_11/orders/{order}', fn (Order $order) => response()->json(['id' => $order->id]));
    }

    public function test_route_binding_resolves_public_id_instead_of_auto_increment_id(): void
    {
        $menu = Menu::factory()->create();

        $this->getJson('/__p2_11/menus/'.$menu->public_id)
            ->assertOk()
            ->assertJson(['id' => $menu->id]);

        $this->getJson('/__p2_11/menus/'.$menu->id)->assertNotFound();
    }

    public function test_unknown_public_id_returns_404(): void
    {
        Menu::factory()->create();

        $this->getJson('/__p2_11/menus/'.PublicId::generate())->assertNotFound();
    }

    public function test_order_with_has_uuids_also_binds_by_public_id(): void
    {
        $order = Order::factory()->create();

        $this->getJson('/__p2_11/orders/'.$order->public_id)
            ->assertOk()
            ->assertJson(['id' => $order->id]);

        $this->getJson('/__p2_11/orders/'.Str::uuid())->assertNotFound();
    }

    public function test_route_key_is_public_id_not_receipt_token(): void
    {
        $order = Order::factory()->create();

        $this->getJson('/__p2_11/orders/'.$order->receipt_token)->assertNotFound();
    }
}
