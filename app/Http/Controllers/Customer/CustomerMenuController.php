<?php

namespace App\Http\Controllers\Customer;

use App\Enums\MenuStatus;
use App\Http\Controllers\Controller;
use App\Models\CafeTable;
use App\Models\Category;
use App\Services\Stock\MenuStockService;
use App\Support\CustomerSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CustomerMenuController extends Controller
{
    private function findTable(mixed $token): ?CafeTable
    {
        // Hanya short code base62 8 karakter yang valid. UUID, id numerik, dan
        // tautan lama sengaja tidak didukung agar QR cetak lama tidak bisa
        // dipakai lagi.
        if (! is_string($token) || ! preg_match('/^[0-9A-Za-z]{8}$/', $token)) {
            return null;
        }

        return Cache::remember("cafe_table_{$token}", 600, fn () => CafeTable::select(['id', 'table_number', 'short_code'])->where('short_code', $token)->first()
        );
    }

    /**
     * Hanya field yang benar-benar dirender/dibutuhkan halaman pelanggan untuk navigasi.
     */
    private function tablePayload(?CafeTable $table): ?array
    {
        if (! $table) {
            return null;
        }

        return [
            'table_number' => $table->table_number,
            'short_code' => $table->short_code,
        ];
    }

    public function showIdentity(Request $request): Response
    {
        $tableParam = $request->query('table');
        $table = $this->findTable($tableParam);

        // Token ada tapi tidak valid/tidak ditemukan -> 404, bukan 500.
        if ($tableParam !== null && ! $table) {
            abort(404);
        }

        if ($table) {
            // Simpan meja hasil scan di sesi: pembuatan pesanan tidak boleh
            // mempercayai id meja kiriman klien.
            CustomerSession::bindTable($table);
        }

        return Inertia::render('Customer/Identity', ['table' => $this->tablePayload($table)]);
    }

    public function submitIdentity(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'table_code' => 'nullable|string|size:8|exists:cafe_tables,short_code',
        ]);

        // Simpan identitas anonim di sisi server agar endpoint pesanan dapat
        // mengotorisasi terhadapnya, bukan terhadap nomor telepon dari klien.
        CustomerSession::bind($validated['customer_name'], $validated['phone']);

        $table = $this->findTable($validated['table_code'] ?? null);

        if ($table) {
            CustomerSession::bindTable($table);
        }

        return $table
            ? redirect()->route('customer.menu', ['table' => $table->short_code])
            : redirect()->route('customer.menu');
    }

    public function index(Request $request, MenuStockService $menuStock): Response
    {
        $categories = Cache::remember('customer_menu', 300, function () {
            return Category::with([
                'menus' => fn ($q) => $q
                    ->select(['id', 'category_id', 'name', 'price', 'discounted_price', 'image', 'status'])
                    ->where('status', MenuStatus::Active->value)
                    ->orderBy('name'),
            ])
                ->select(['id', 'name'])
                ->orderBy('name')
                ->get();
        });

        $categories = $this->withAvailability($categories, $menuStock);

        $tableParam = $request->query('table');
        $table = $this->findTable($tableParam);

        if ($tableParam !== null && ! $table) {
            abort(404);
        }

        if ($table) {
            CustomerSession::bindTable($table);
        }

        return Inertia::render('Customer/Menu/Index', [
            'categories' => $categories,
            'table' => $this->tablePayload($table),
        ]);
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
}
