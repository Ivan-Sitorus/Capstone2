<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\CustomerMenuDataRequest;
use App\Http\Requests\Customer\CustomerMenuIndexRequest;
use App\Http\Requests\Customer\CustomerMenuSnapshotRequest;
use App\Models\CafeTable;
use App\Services\Customer\CustomerMenuCatalog;
use App\Support\CustomerSession;
use Illuminate\Http\JsonResponse;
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

    /**
     * Resolve meja dari query `meja`/`table`, atau pakai meja yang sudah
     * terikat di sesi pelanggan bila query tidak dikirim (mis. membuka menu
     * dari navigasi tanpa parameter meja).
     */
    private function resolveRequestTable(Request $request): ?CafeTable
    {
        $token = $request->query('meja') ?? $request->query('table');

        if ($token === null) {
            return CustomerSession::table();
        }

        return $this->resolveTable($token);
    }

    public function showIdentity(Request $request): Response|RedirectResponse
    {
        $table = $this->resolveTable($request->query('meja'));

        if ($table !== null && CustomerSession::hasIdentity()) {
            return redirect()->route('customer.menu', ['meja' => $table->short_code]);
        }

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

    public function submitIdentity(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'regex:/^[0-9]{10,15}$/'],
            'meja' => 'nullable|string|size:8|exists:cafe_tables,short_code',
            'table_code' => 'nullable|string|size:8|exists:cafe_tables,short_code',
            'has_discount_access' => 'boolean',
        ], [
            'phone.regex' => 'Nomor telepon harus 10–15 digit angka, contoh 081234567890.',
        ]);

        // Simpan identitas anonim di sisi server agar endpoint pesanan dapat
        // mengotorisasi terhadapnya, bukan terhadap nomor telepon dari klien.
        CustomerSession::bind($validated['customer_name'], $validated['phone']);
        CustomerSession::bindDiscountAccess($request->boolean('has_discount_access'));

        // `meja` adalah nama baru; `table_code` tetap didukung untuk klien lama.
        $table = $this->resolveTable(
            $validated['meja'] ?? $validated['table_code'] ?? null,
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Identitas tersimpan.']);
        }

        return $table
            ? redirect()->route('customer.menu', ['meja' => $table->short_code])
            : redirect()->route('customer.menu');
    }

    public function index(CustomerMenuIndexRequest $request, CustomerMenuCatalog $catalog): Response
    {
        $table = $this->resolveRequestTable($request);

        $page = $catalog->paginateMenus(
            $request->categoryId(),
            $request->searchTerm(),
            $request->pageNumber(),
        );

        return Inertia::render('Customer/Menu/Index', [
            'categories' => $catalog->categories(),
            'menus' => $page['menus'],
            'filters' => $page['filters'],
            'pagination' => $page['pagination'],
            'table' => $this->tablePayload($table),
        ]);
    }

    public function data(CustomerMenuDataRequest $request, CustomerMenuCatalog $catalog): JsonResponse
    {
        // Bila klien membawa token meja pada request data, ikuti kontrak
        // resolve/bind yang sama dengan halaman menu; tanpa token, meja sesi
        // yang sudah terikat tetap dipakai.
        $this->resolveRequestTable($request);

        $page = $catalog->paginateMenus(
            $request->categoryId(),
            $request->searchTerm(),
            $request->pageNumber(),
        );

        return response()->json([
            'menus' => $page['menus'],
            'filters' => $page['filters'],
            'pagination' => $page['pagination'],
        ]);
    }

    public function snapshot(CustomerMenuSnapshotRequest $request, CustomerMenuCatalog $catalog): JsonResponse
    {
        return response()->json([
            'menus' => $catalog->menusByIds($request->menuIds()),
        ]);
    }
}
