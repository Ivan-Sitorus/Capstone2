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
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CashierOrderCreateController extends Controller
{
    public function index(Request $request, MenuStockService $menuStock): Response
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

        $categories = $menuStock->decorateCategoriesWithAvailability($categories);

        return Inertia::render('Cashier/CreateOrder', [
            'categories' => $categories,
            // Client-side chunk size; only allowlisted values reach the page.
            'per_page' => PageSize::menuFromRequest($request),
        ]);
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
