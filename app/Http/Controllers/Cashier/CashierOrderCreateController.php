<?php

namespace App\Http\Controllers\Cashier;

use App\Actions\PlaceCashierOrderAction;
use App\Enums\MenuStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MenuUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Category;
use App\Services\Stock\MenuStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CashierOrderCreateController extends Controller
{
    public function index(MenuStockService $menuStock): Response
    {
        // Cache 5 menit: menu jarang berubah, admin dapat membersihkan cache saat
        // memperbarui menu.
        //
        // Hanya kolom yang benar-benar dibaca grid POS yang dipilih. Halaman
        // kasir tidak membutuhkan cost_price atau graf bahan/batch (yang
        // membawa nama pemasok, biaya batch, dan status pembayaran), sehingga
        // tidak ada data itu yang keluar dari server.
        $categories = Cache::remember('menu_categories_cashier', 300, fn () => Category::query()
            ->select(['id', 'name'])
            ->with([
                'menus' => fn ($q) => $q
                    ->select(['id', 'category_id', 'name', 'price', 'discounted_price'])
                    ->where('status', MenuStatus::Active->value)
                    ->orderBy('name'),
            ])
            ->orderBy('name')
            ->get()
        );

        $categories = $this->withAvailability($categories, $menuStock);

        return Inertia::render('Cashier/CreateOrder', ['categories' => $categories]);
    }

    /**
     * Tempel ketersediaan server segar ke katalog yang mungkin berasal dari cache.
     * Model di-clone agar cache tidak ikut menyimpan angka stok lama.
     *
     * @param  Collection<int, mixed>  $categories
     * @return Collection<int, mixed>
     */
    private function withAvailability(Collection $categories, MenuStockService $stock): Collection
    {
        $decorated = $categories->map(function ($category) {
            $copy = clone $category;
            $copy->setRelation('menus', $category->menus->map(fn ($menu) => clone $menu));

            return $copy;
        });

        $availability = $stock->availableServingsForMenus(
            $decorated->flatMap(fn ($category) => $category->menus->pluck('id'))->all()
        );

        $decorated->each(function ($category) use ($availability): void {
            foreach ($category->menus as $menu) {
                $servings = array_key_exists($menu->id, $availability)
                    ? $availability[$menu->id]
                    : 0;

                $menu->setAttribute('available_servings', $servings);
                $menu->setAttribute('is_available', $servings === null || $servings > 0);
            }
        });

        return $decorated;
    }

    public function store(StoreOrderRequest $request, PlaceCashierOrderAction $action): RedirectResponse
    {
        try {
            $result = $action->handle($request);

            return back()
                ->with('success', 'Pesanan berhasil dibuat')
                ->with('order_id', $result['order_id'])
                ->with('order_total', $result['order_total'])
                ->with('order_code', $result['order_code']);
        } catch (MenuUnavailableException|InsufficientStockException $e) {
            return back()
                ->with('error', $e->getMessage());
        } catch (\RuntimeException $e) {
            return back()
                ->with('error', 'Gagal memproses pesanan: '.$e->getMessage());
        }
    }
}
