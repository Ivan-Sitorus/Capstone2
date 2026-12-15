<?php

namespace App\Services\Customer;

use App\Enums\MenuStatus;
use App\Models\Category;
use App\Models\Menu;
use App\Services\Stock\MenuStockService;
use App\Support\StorageUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Katalog menu pelanggan: metadata kategori ringan, halaman menu terfilter,
 * dan snapshot menu berdasarkan ID untuk polling/keranjang.
 *
 * Data: hanya kolom aman menu yang dipilih; `cost_price`, resep, dan data
 * pemasok tidak pernah ikut. Ketersediaan selalu dihitung segar per halaman
 * atau per snapshot, bukan disimpan di cache.
 * Side effects: query baca; ketersediaan memicu reaper oportunistik lewat
 * MenuStockService. Metadata kategori disimpan di cache berversi
 * `customer_menu_meta_v2` (kunci lama `customer_menu` tetap dibersihkan saat
 * invalidasi agar entri lama tidak pernah dilayani setelah deploy) yang
 * diinvalidasi MenuObserver, CategoryObserver, dan CreateMenu.
 * Caller: CustomerMenuController.
 */
final class CustomerMenuCatalog
{
    public const CACHE_KEY = 'customer_menu_meta_v2';

    public const CACHE_TTL_SECONDS = 300;

    /**
     * Default ukuran halaman katalog menu pelanggan bila
     * `limits.customer_menu_per_page` tidak diatur. 50 agar katalog kafe kecil
     * (<=50 menu) tampil sekali muat; tetap berbatas untuk katalog besar.
     */
    public const DEFAULT_PER_PAGE = 50;

    /** @var list<string> */
    private const MENU_FIELDS = [
        'id',
        'category_id',
        'name',
        'price',
        'discounted_price',
        'image',
        'status',
    ];

    public function __construct(
        private readonly MenuStockService $menuStock,
    ) {}

    /**
     * Metadata chip kategori: tanpa nested menu, hanya jumlah menu aktif.
     *
     * @return list<array{id: int, name: string, menu_count: int}>
     */
    public function categories(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            return Category::query()
                ->select(['id', 'name'])
                ->withCount([
                    'menus as menu_count' => fn (Builder $query) => $query
                        ->where('status', MenuStatus::Active->value),
                ])
                ->orderBy('name')
                ->get()
                ->map(fn (Category $category): array => [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'menu_count' => (int) $category->menu_count,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * Satu halaman menu aktif dengan filter kategori/pencarian server-side.
     *
     * Query count dan query halaman memakai LIMIT/OFFSET nyata; ketersediaan
     * hanya dihitung untuk menu di halaman ini.
     *
     * Ukuran halaman mengikuti argumen eksplisit bila diberikan; jika null,
     * memakai `limits.customer_menu_per_page` (default 50) yang dijepit minimal
     * 1 agar LIMIT/OFFSET tidak pernah nol atau negatif.
     *
     * @return array{
     *     menus: list<array<string, mixed>>,
     *     filters: array{category: int|null, search: string},
     *     pagination: array{page: int, per_page: int, total: int, has_more: bool}
     * }
     */
    public function paginateMenus(?int $categoryId, string $search, int $page, ?int $perPage = null): array
    {
        $categoryId = $categoryId !== null && $categoryId > 0 ? $categoryId : null;
        $search = trim($search);
        $page = max(1, $page);
        $perPage = $this->resolvePerPage($perPage);

        $query = Menu::query()
            ->select(self::MENU_FIELDS)
            ->where('status', MenuStatus::Active->value)
            ->when($categoryId !== null, fn (Builder $builder) => $builder->where('category_id', $categoryId));

        if ($search !== '') {
            $query->whereRaw(
                "LOWER(name) LIKE ? ESCAPE '\\'",
                ['%'.$this->escapeLike(mb_strtolower($search)).'%'],
            );
        }

        $total = (clone $query)->count();

        $menus = $query
            ->orderBy('name')
            ->orderBy('id')
            ->forPage($page, $perPage)
            ->get();

        $decorated = $this->menuStock->decorateMenusWithAvailability($menus);

        return [
            'menus' => $decorated->map(fn (Menu $menu): array => $this->serializeMenu($menu))->values()->all(),
            'filters' => [
                'category' => $categoryId,
                'search' => $search,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $page * $perPage < $total,
            ],
        ];
    }

    /**
     * Snapshot menu aktif untuk ID tertentu (kartu terlihat + item keranjang).
     *
     * ID dideduplikasi dan yang bukan bilangan bulat positif diabaikan.
     * Menu nonaktif/terhapus tidak dikembalikan agar klien menandainya tidak
     * tersedia lewat refresh, bukan menerima data basi.
     *
     * @param  array<int, mixed>  $ids
     * @return list<array<string, mixed>>
     */
    public function menusByIds(array $ids): array
    {
        $menuIds = [];

        foreach ($ids as $id) {
            $candidate = filter_var($id, FILTER_VALIDATE_INT);

            if ($candidate !== false && $candidate > 0) {
                $menuIds[$candidate] = $candidate;
            }
        }

        if ($menuIds === []) {
            return [];
        }

        $menus = Menu::query()
            ->select(self::MENU_FIELDS)
            ->whereIn('id', array_values($menuIds))
            ->where('status', MenuStatus::Active->value)
            ->orderBy('id')
            ->get();

        $decorated = $this->menuStock->decorateMenusWithAvailability($menus);

        return $decorated->map(fn (Menu $menu): array => $this->serializeMenu($menu))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMenu(Menu $menu): array
    {
        $status = $menu->getAttribute('status');

        return [
            'id' => (int) $menu->getAttribute('id'),
            'category_id' => (int) $menu->getAttribute('category_id'),
            'name' => (string) $menu->getAttribute('name'),
            'price' => (int) $menu->getAttribute('price'),
            'discounted_price' => $menu->getAttribute('discounted_price') !== null
                ? (int) $menu->getAttribute('discounted_price')
                : null,
            'image' => $this->imageUrl($menu->getAttribute('image')),
            'status' => $status instanceof MenuStatus ? $status->value : (string) $status,
            'available_servings' => $menu->getAttribute('available_servings'),
            'is_available' => (bool) $menu->getAttribute('is_available'),
            'availability_status' => (string) $menu->getAttribute('availability_status'),
        ];
    }

    /**
     * Path storage relatif (mis. `menus/foo.webp`) di-resolve ke URL publik
     * disk logis `media`; path/URL absolut yang sudah jadi (`/images/...`,
     * `http(s)://...`, `//...`, `data:...`) dipertahankan apa adanya.
     */
    private function imageUrl(mixed $image): ?string
    {
        if ($image === null || $image === '') {
            return null;
        }

        $path = (string) $image;

        if (str_starts_with($path, '/') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1) {
            return $path;
        }

        return StorageUrl::public($path);
    }

    /**
     * Resolusi ukuran halaman efektif: argumen eksplisit menang, lalu
     * `limits.customer_menu_per_page`, lalu default. Nilai non-positif
     * (termasuk config rusak) dijepit ke 1.
     */
    private function resolvePerPage(?int $perPage): int
    {
        $resolved = $perPage ?? config('limits.customer_menu_per_page', self::DEFAULT_PER_PAGE);

        return max(1, (int) $resolved);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
