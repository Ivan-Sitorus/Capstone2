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

    /**
     * Resolve token meja sekaligus mengikatnya ke sesi.
     *
     * Token ada tapi tidak valid/tidak ditemukan -> 404, bukan 500.
     */
    private function resolveTable(mixed $token): ?CafeTable
    {
        $table = $this->findTable($token);

        if ($token !== null && ! $table) {
            abort(404);
        }

        if ($table) {
            // Simpan meja hasil scan di sesi: pembuatan pesanan tidak boleh
            // mempercayai id meja kiriman klien.
            CustomerSession::bindTable($table);
        }

        return $table;
    }

    public function showIdentity(Request $request): Response
    {
        $table = $this->resolveTable($request->query('meja'));

        return Inertia::render('Customer/Identity', ['table' => $this->tablePayload($table)]);
    }

    /**
     * URL QR lama: /pelanggan/identitas?table=<short_code>.
     * Kode meja yang sama dibawa ke titik masuk kanonik /pelanggan?meja=<short_code>.
     */
    public function redirectLegacyIdentity(Request $request): RedirectResponse
    {
        $table = $this->resolveTable($request->query('table'));

        return redirect()->route(
            'customer.entry',
            $table ? ['meja' => $table->short_code] : [],
        );
    }

    public function submitIdentity(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'regex:/^[0-9]{10,15}$/'],
            'meja' => 'nullable|string|size:8|exists:cafe_tables,short_code',
            'table_code' => 'nullable|string|size:8|exists:cafe_tables,short_code',
        ], [
            'phone.regex' => 'Nomor telepon harus 10–15 digit angka, contoh 081234567890.',
        ]);

        // Simpan identitas anonim di sisi server agar endpoint pesanan dapat
        // mengotorisasi terhadapnya, bukan terhadap nomor telepon dari klien.
        CustomerSession::bind($validated['customer_name'], $validated['phone']);

        // `meja` adalah nama baru; `table_code` tetap didukung untuk klien lama.
        $table = $this->resolveTable(
            $validated['meja'] ?? $validated['table_code'] ?? null,
        );

        return $table
            ? redirect()->route('customer.menu', ['meja' => $table->short_code])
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

        $categories = $menuStock->decorateCategoriesWithAvailability($categories);

        $table = $this->resolveTable($request->query('meja') ?? $request->query('table'));

        return Inertia::render('Customer/Menu/Index', [
            'categories' => $categories,
            'table' => $this->tablePayload($table),
        ]);
    }
}
