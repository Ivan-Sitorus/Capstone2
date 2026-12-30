<?php

namespace Database\Seeders;

use App\Actions\Receivable\CreateReceivableAction;
use App\Actions\Receivable\RecordReceivablePaymentAction;
use App\Actions\Receivable\VoidReceivablePaymentAction;
use App\Enums\AdjustmentType;
use App\Enums\BatchMode;
use App\Enums\PaymentMethod;
use App\Exceptions\InsufficientStockException;
use App\Models\CafeTable;
use App\Models\CashierHistory;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\CashierOrderPlacement;
use App\Services\Orders\CustomerOrderPlacement;
use App\Services\Orders\OrderPaymentChoice;
use App\Services\Orders\OrderStateMachine;
use App\Services\Stock\AggregateStockValidator;
use App\Services\Stock\BatchLifecycleService;
use App\Services\Stock\StockReservationService;
use App\Services\StockReconciliationService;
use Carbon\Carbon;
use Database\Seeders\Concerns\ReadsSeederEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Demo dataset seeded entirely through production order use cases.
 *
 * Order lifecycle replayed here:
 * - cashier order: place(pending) -> processing -> completed, or cancelled
 *   from pending; a QRIS cashier order must be accepted (acceptQris) before
 *   startProcessing() because pending QRIS requires qris_status accepted.
 * - QR order: draft -> choose -> submitted (cashier_id null, reservation held)
 *   -> cashier accept: acceptSubmitted() for cash (or acceptQris() for QRIS,
 *   which sets qris_status accepted) -> pending with cashier_id set.
 *   From pending: startProcessing() -> processing -> completed, or cancel();
 *   cancelling from submitted releases the active reservation directly.
 *
 * Event times replay through Carbon::setTestNow so every transition lands in
 * the simulated history. Request-path opportunistic reapers are paused during
 * replay so historical submitted/pending states survive until the explicit
 * final expired-reservation cleanup at runNow.
 *
 * Fresh coverage: the guaranteed recent QR submitted/pending plans (cash and
 * QRIS) are pinned to `runNow - 8 minutes` (clamped to the first seeded day)
 * through their normal events. Their submitted `updated_at` lands inside the
 * 15-minute cashier acceptance TTL and their 30-minute stock reservations stay
 * active after seeding, so the first real request that runs
 * SubmittedOrderReaper at runNow still shows submitted QR cash/QRIS demo
 * orders without raw-forcing any status.
 */
class DemoCafeSeeder extends Seeder
{
    use ReadsSeederEnvironment;

    /**
     * Demo dataset window defaults. All three values remain overridable at
     * runtime via SEED_START_DATE, SEED_END_DATE, and SEED_ORDERS_PER_DAY.
     * When SEED_START_DATE is unset the range is the last 90 days ending at
     * SEED_END_DATE (or today), enough for 30-day charts and 90-day Prophet
     * training (~1,080 orders at the default 12 orders/day).
     */
    private const SEED_START_DATE = null;

    private const SEED_END_DATE = null;

    private const DEFAULT_RANGE_DAYS = 90;

    private const ORDERS_PER_DAY = 12;

    private const DAILY_JITTER = 0.15;

    private const WEEKEND_MULTIPLIER = 1.4;

    private const MONTHLY_SEASONALITY = [
        1 => 1.00,
        2 => 1.00,
        3 => 1.05,
        4 => 1.10,
        5 => 1.00,
        6 => 1.05,
        7 => 1.00,
        8 => 1.00,
        9 => 0.95,
        10 => 1.00,
        11 => 1.00,
        12 => 1.15,
    ];

    private const ITEMS_MIN = 2;

    private const ITEMS_MAX = 6;

    private const QTY_MIN = 1;

    private const QTY_MAX = 3;

    private const DISCOUNT_RATE = 0.25;

    private const ORDER_KIND_MIX = [
        'qr' => 50,
        'cashier' => 35,
        'pay_later' => 15,
    ];

    private const QR_PAYMENT_MIX = [
        'cash' => 55,
        'qris' => 45,
    ];

    private const CASHIER_PAYMENT_MIX = [
        'cash' => 60,
        'qris' => 40,
    ];

    private const RECENT_STATUS_MIX = [
        'completed' => 50,
        'processing' => 12,
        'pending' => 15,
        'submitted' => 10,
        'cancelled' => 13,
    ];

    private const PAY_LATER_OUTCOME_MIX = [
        'full' => 45,
        'partial' => 25,
        'none' => 15,
        'void_full' => 8,
        'void_partial' => 7,
    ];

    private const RECENT_WINDOW_DAYS = 30;

    private const FRESH_QR_LEAD_MINUTES = 8;

    private const PAYABLE_UNPAID_RATIO = 0.30;

    private const MENUS = [
        'Espresso' => [
            'category' => 'kopi', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Espresso murni dari biji kopi Arabika pilihan',
            'ingredients' => ['biji_kopi_arabika' => 0.015],
        ],
        'Americano Panas' => [
            'category' => 'kopi', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Espresso dengan tambahan air panas',
            'ingredients' => ['biji_kopi_arabika' => 0.015],
        ],
        'Kopi Susu' => [
            'category' => 'kopi', 'price' => 16000, 'discount' => 3000,
            'desc' => 'Kopi Robusta dengan susu UHT dan krimer',
            'ingredients' => ['biji_kopi_robusta' => 0.015, 'susu_uht' => 0.1, 'krimer_kental_manis' => 1],
        ],
        'Es Kopi Susu' => [
            'category' => 'kopi', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Kopi Susu dingin dengan es batu',
            'ingredients' => ['biji_kopi_robusta' => 0.015, 'susu_uht' => 0.1, 'krimer_kental_manis' => 1],
        ],
        'Teh Tawar' => [
            'category' => 'teh', 'price' => 4000, 'discount' => 1000,
            'desc' => 'Teh celup seduh tanpa gula',
            'ingredients' => ['teh_celup' => 1],
        ],
        'Teh Manis' => [
            'category' => 'teh', 'price' => 5000, 'discount' => 1000,
            'desc' => 'Teh celup seduh dengan gula pasir',
            'ingredients' => ['teh_celup' => 1, 'gula_pasir' => 0.015],
        ],
        'Teh Susu' => [
            'category' => 'teh', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Teh celup dengan susu UHT dan gula',
            'ingredients' => ['teh_celup' => 1, 'susu_uht' => 0.1, 'gula_pasir' => 0.01],
        ],
        'Susu Segar' => [
            'category' => 'minuman_susu', 'price' => 10000, 'discount' => 2000,
            'desc' => 'Susu UHT segar dengan sedikit gula',
            'ingredients' => ['susu_uht' => 0.25, 'gula_pasir' => 0.01],
        ],
        'Matcha Latte' => [
            'category' => 'minuman_susu', 'price' => 15000, 'discount' => 3000,
            'desc' => 'Bubuk matcha Jepang dengan susu UHT',
            'ingredients' => ['bubuk_matcha' => 1, 'susu_uht' => 0.2, 'gula_pasir' => 0.01],
        ],
        'Red Velvet' => [
            'category' => 'minuman_susu', 'price' => 16000, 'discount' => 3000,
            'desc' => 'Sirup vanilla dengan susu UHT creamy',
            'ingredients' => ['sirup_vanilla' => 0.03, 'susu_uht' => 0.2, 'gula_pasir' => 0.01],
        ],
        'Coklat Panas' => [
            'category' => 'coklat', 'price' => 10000, 'discount' => 2000,
            'desc' => 'Bubuk coklat premium dengan susu hangat',
            'ingredients' => ['bubuk_coklat' => 0.03, 'susu_uht' => 0.15, 'gula_pasir' => 0.01],
        ],
        'Coklat Susu' => [
            'category' => 'coklat', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Coklat creamy dengan susu UHT ekstra',
            'ingredients' => ['bubuk_coklat' => 0.03, 'susu_uht' => 0.2, 'gula_pasir' => 0.01],
        ],
        'Moccacino' => [
            'category' => 'coklat', 'price' => 15000, 'discount' => 3000,
            'desc' => 'Perpaduan coklat dan espresso Arabika',
            'ingredients' => ['bubuk_coklat' => 0.02, 'biji_kopi_arabika' => 0.01, 'susu_uht' => 0.15, 'gula_pasir' => 0.01],
        ],
        'Jeruk Nipis Peras' => [
            'category' => 'jus_segar', 'price' => 7000, 'discount' => 2000,
            'desc' => 'Perasan jeruk nipis segar dengan gula',
            'ingredients' => ['jeruk_nipis' => 0.1, 'gula_pasir' => 0.015],
        ],
        'Es Jeruk Nipis' => [
            'category' => 'jus_segar', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Jeruk nipis peras dingin menyegarkan',
            'ingredients' => ['jeruk_nipis' => 0.1, 'gula_pasir' => 0.015],
        ],
        'Nasi Goreng Telur' => [
            'category' => 'makanan_berat', 'price' => 15000, 'discount' => 2000,
            'desc' => 'Nasi goreng dengan telur dan kecap manis',
            'ingredients' => ['beras' => 0.15, 'telur' => 1, 'minyak_goreng' => 0.02, 'kecap_manis' => 0.01],
        ],
        'Mie Goreng Telur' => [
            'category' => 'makanan_berat', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Indomie goreng dengan telur ceplok',
            'ingredients' => ['indomie_goreng' => 1, 'telur' => 1, 'minyak_goreng' => 0.01, 'kecap_manis' => 0.005],
        ],
        'Nasi Ayam Geprek' => [
            'category' => 'makanan_berat', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Ayam geprek crispy dengan nasi dan sambal',
            'ingredients' => ['beras' => 0.15, 'dada_ayam' => 0.2, 'tepung_bumbu' => 0.05, 'minyak_goreng' => 0.03, 'saus_sambal' => 0.01],
        ],
        'Pisang Coklat Keju' => [
            'category' => 'makanan_ringan', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Pisang goreng crispy dengan keju parut',
            'ingredients' => ['pisang' => 1, 'keju_parut' => 0.03, 'tepung_terigu' => 0.02, 'minyak_goreng' => 0.015],
        ],
        'Tempe Mendoan' => [
            'category' => 'makanan_ringan', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Tempe goreng tepung khas Banyumas',
            'ingredients' => ['tempe' => 2, 'tepung_terigu' => 0.03, 'minyak_goreng' => 0.02],
        ],
        'Kentang Goreng' => [
            'category' => 'makanan_ringan', 'price' => 14000, 'discount' => 2000,
            'desc' => 'Kentang goreng renyah ala French Fries',
            'ingredients' => ['kentang' => 0.2, 'minyak_goreng' => 0.02],
        ],
        'Air Mineral Botol' => [
            'category' => 'minuman_kemasan', 'price' => 5000, 'discount' => 1000,
            'desc' => 'Air mineral kemasan botol 600ml',
            'ingredients' => ['air_mineral_gelas' => 1],
        ],
        'Cappuccino' => [
            'category' => 'kopi', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Espresso dengan busa susu lembut',
            'ingredients' => ['biji_kopi_arabika' => 0.015, 'susu_uht' => 0.15, 'krimer_kental_manis' => 1],
        ],
        'Cafe Latte' => [
            'category' => 'kopi', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Espresso dengan susu UHT steamed',
            'ingredients' => ['biji_kopi_arabika' => 0.015, 'susu_uht' => 0.2],
        ],
        'Kopi Tubruk' => [
            'category' => 'kopi', 'price' => 10000, 'discount' => 2000,
            'desc' => 'Kopi robusta seduh tradisional',
            'ingredients' => ['biji_kopi_robusta' => 0.02],
        ],
        'Caramel Macchiato' => [
            'category' => 'kopi', 'price' => 20000, 'discount' => 3000,
            'desc' => 'Espresso dengan susu dan sirup vanilla',
            'ingredients' => ['biji_kopi_arabika' => 0.015, 'susu_uht' => 0.2, 'sirup_vanilla' => 0.02],
        ],
        'Lemon Tea' => [
            'category' => 'teh', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Teh dengan perasan jeruk nipis',
            'ingredients' => ['teh_celup' => 1, 'gula_pasir' => 0.015, 'jeruk_nipis' => 0.05],
        ],
        'Teh Melati' => [
            'category' => 'teh', 'price' => 5000, 'discount' => 1000,
            'desc' => 'Teh melati seduh hangat',
            'ingredients' => ['teh_celup' => 1],
        ],
        'Green Tea' => [
            'category' => 'teh', 'price' => 7000, 'discount' => 1000,
            'desc' => 'Teh hijau dengan sedikit gula',
            'ingredients' => ['teh_celup' => 1, 'gula_pasir' => 0.01],
        ],
        'Milk Tea' => [
            'category' => 'minuman_susu', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Teh susu dengan krimer',
            'ingredients' => ['teh_celup' => 1, 'susu_uht' => 0.15, 'krimer_kental_manis' => 1, 'gula_pasir' => 0.01],
        ],
        'Strawberry Milk' => [
            'category' => 'minuman_susu', 'price' => 15000, 'discount' => 3000,
            'desc' => 'Susu UHT dengan sirup stroberi',
            'ingredients' => ['susu_uht' => 0.2, 'sirup_strawberry' => 0.03, 'gula_pasir' => 0.01],
        ],
        'Vanilla Latte' => [
            'category' => 'minuman_susu', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Espresso, susu, dan sirup vanilla',
            'ingredients' => ['biji_kopi_arabika' => 0.015, 'susu_uht' => 0.2, 'sirup_vanilla' => 0.02],
        ],
        'Chocolate Latte' => [
            'category' => 'coklat', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Coklat dengan espresso dan susu',
            'ingredients' => ['bubuk_coklat' => 0.03, 'biji_kopi_arabika' => 0.01, 'susu_uht' => 0.2, 'gula_pasir' => 0.01],
        ],
        'Dark Chocolate' => [
            'category' => 'coklat', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Coklat pekat dengan sedikit gula',
            'ingredients' => ['bubuk_coklat' => 0.04, 'gula_pasir' => 0.015],
        ],
        'Es Lemon Tea' => [
            'category' => 'jus_segar', 'price' => 9000, 'discount' => 2000,
            'desc' => 'Teh dingin dengan jeruk nipis',
            'ingredients' => ['teh_celup' => 1, 'jeruk_nipis' => 0.08, 'gula_pasir' => 0.015],
        ],
        'Es Jeruk Peras' => [
            'category' => 'jus_segar', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Es perasan jeruk dengan gula',
            'ingredients' => ['jeruk_nipis' => 0.12, 'gula_pasir' => 0.02],
        ],
        'Nasi Goreng Ayam' => [
            'category' => 'makanan_berat', 'price' => 18000, 'discount' => 3000,
            'desc' => 'Nasi goreng dengan ayam dan telur',
            'ingredients' => ['beras' => 0.15, 'telur' => 1, 'dada_ayam' => 0.1, 'minyak_goreng' => 0.02, 'kecap_manis' => 0.01],
        ],
        'Mie Goreng Spesial' => [
            'category' => 'makanan_berat', 'price' => 15000, 'discount' => 2000,
            'desc' => 'Mie goreng dengan telur dan ayam',
            'ingredients' => ['indomie_goreng' => 1, 'telur' => 1, 'dada_ayam' => 0.08, 'minyak_goreng' => 0.01, 'kecap_manis' => 0.005],
        ],
        'Nasi Telur Kecap' => [
            'category' => 'makanan_berat', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Nasi dengan telur kecap manis',
            'ingredients' => ['beras' => 0.15, 'telur' => 1, 'kecap_manis' => 0.01, 'minyak_goreng' => 0.02],
        ],
        'Pisang Goreng' => [
            'category' => 'makanan_ringan', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Pisang goreng renyah',
            'ingredients' => ['pisang' => 1, 'tepung_terigu' => 0.02, 'minyak_goreng' => 0.015],
        ],
        'Tahu Crispy' => [
            'category' => 'makanan_ringan', 'price' => 8000, 'discount' => 2000,
            'desc' => 'Tahu goreng tepung crispy',
            'ingredients' => ['tahu' => 3, 'tepung_bumbu' => 0.03, 'minyak_goreng' => 0.02],
        ],
        'Singkong Goreng' => [
            'category' => 'makanan_ringan', 'price' => 9000, 'discount' => 2000,
            'desc' => 'Singkong goreng gurih',
            'ingredients' => ['singkong' => 0.2, 'minyak_goreng' => 0.02],
        ],
        'Roti Bakar' => [
            'category' => 'makanan_ringan', 'price' => 12000, 'discount' => 2000,
            'desc' => 'Roti bakar keju dengan gula',
            'ingredients' => ['roti_tawar' => 2, 'keju_parut' => 0.03, 'gula_pasir' => 0.01],
        ],
        'Teh Kemasan' => [
            'category' => 'minuman_kemasan', 'price' => 6000, 'discount' => 1000,
            'desc' => 'Teh kemasan botol dingin',
            'ingredients' => ['teh_kemasan' => 1],
        ],
    ];

    private const CATEGORIES = [
        'kopi' => 'Kopi',
        'teh' => 'Teh',
        'minuman_susu' => 'Minuman Susu',
        'coklat' => 'Coklat',
        'jus_segar' => 'Jus & Segar',
        'makanan_berat' => 'Makanan Berat',
        'makanan_ringan' => 'Makanan Ringan',
        'minuman_kemasan' => 'Minuman Kemasan',
    ];

    /**
     * Pemetaan kosakata satuan (request #12):
     * - `buah` khusus untuk buah/produk segar diskret (mis. Pisang).
     * - `pcs` untuk barang terkemas/terproses yang dapat dihitung (teh celup, telur,
     *   tahu, mi instan, minuman botol, dll.).
     * Pemisahan ini hanya mengubah label yang disimpan untuk seed baru;
     * baris lama tetap memakai nilai `pcs` (kolom string bebas).
     */
    private const INGREDIENTS = [
        'biji_kopi_arabika' => ['Biji Kopi Arabika', 'kg', 2],
        'biji_kopi_robusta' => ['Biji Kopi Robusta', 'kg', 2],
        'gula_pasir' => ['Gula Pasir', 'kg', 8],
        'susu_uht' => ['Susu UHT', 'liter', 10],
        'krimer_kental_manis' => ['Krimer Kental Manis', 'sachet', 30],
        'bubuk_coklat' => ['Bubuk Coklat', 'kg', 2],
        'bubuk_matcha' => ['Bubuk Matcha', 'sachet', 15],
        'sirup_vanilla' => ['Sirup Vanilla', 'liter', 1],
        'teh_celup' => ['Teh Celup', 'pcs', 50],
        'jeruk_nipis' => ['Jeruk Nipis', 'kg', 3],
        'keju_parut' => ['Keju Parut', 'kg', 2],
        'pisang' => ['Pisang', 'buah', 15],
        'tempe' => ['Tempe', 'pcs', 10],
        'kentang' => ['Kentang', 'kg', 5],
        'indomie_goreng' => ['Indomie Goreng', 'pcs', 30],
        'telur' => ['Telur', 'pcs', 40],
        'beras' => ['Beras', 'kg', 10],
        'dada_ayam' => ['Dada Ayam', 'kg', 5],
        'minyak_goreng' => ['Minyak Goreng', 'liter', 5],
        'kecap_manis' => ['Kecap Manis', 'ml', 500],
        'tepung_bumbu' => ['Tepung Bumbu', 'kg', 3],
        'tepung_terigu' => ['Tepung Terigu', 'kg', 3],
        'saus_sambal' => ['Saus Sambal', 'ml', 300],
        'air_mineral_gelas' => ['Air Mineral Gelas', 'pcs', 60],
        'sirup_strawberry' => ['Sirup Strawberry', 'liter', 1],
        'tahu' => ['Tahu', 'pcs', 20],
        'singkong' => ['Singkong', 'kg', 5],
        'roti_tawar' => ['Roti Tawar', 'pcs', 10],
        'teh_kemasan' => ['Teh Kemasan', 'pcs', 30],
    ];

    private const BATCH_CONFIG = [
        'biji_kopi_arabika' => [80000, 2, 5, 12],
        'biji_kopi_robusta' => [50000, 3, 5, 12],
        'gula_pasir' => [15000, 8, 10, 24],
        'susu_uht' => [20000, 15, 15, 6],
        'krimer_kental_manis' => [1500, 30, 48, 12],
        'bubuk_coklat' => [60000, 1, 3, 12],
        'bubuk_matcha' => [5000, 8, 15, 18],
        'sirup_vanilla' => [40000, 0.5, 2, 12],
        'teh_celup' => [500, 60, 100, 24],
        'jeruk_nipis' => [12000, 4, 5, 1],
        'keju_parut' => [80000, 0.5, 2, 3],
        'pisang' => [2000, 15, 25, 0.5],
        'tempe' => [5000, 10, 15, 0.5],
        'kentang' => [18000, 4, 8, 1],
        'indomie_goreng' => [3000, 25, 40, 12],
        'telur' => [2000, 50, 80, 1],
        'beras' => [12000, 15, 25, 24],
        'dada_ayam' => [35000, 5, 8, 3],
        'minyak_goreng' => [18000, 12, 18, 24],
        'kecap_manis' => [25, 400, 600, 24],
        'tepung_bumbu' => [20000, 2, 4, 12],
        'tepung_terigu' => [10000, 1, 3, 12],
        'saus_sambal' => [20, 200, 300, 12],
        'air_mineral_gelas' => [1500, 40, 72, 24],
        'sirup_strawberry' => [45000, 0.5, 2, 12],
        'tahu' => [1000, 20, 30, 0.5],
        'singkong' => [8000, 8, 12, 1],
        'roti_tawar' => [15000, 10, 20, 0.5],
        'teh_kemasan' => [4000, 30, 48, 6],
    ];

    public const SUPPLIERS = [
        'PT Sumber Berkah' => 'PT Sumber Berkah',
        'CV Tani Makmur' => 'CV Tani Makmur',
        'Toko Bahan Kue Sari' => 'Toko Bahan Kue Sari',
        'UD Segar Abadi' => 'UD Segar Abadi',
        'PT Kopi Nusantara' => 'PT Kopi Nusantara',
        'CV Susu Sejahtera' => 'CV Susu Sejahtera',
    ];

    private const FIFO_INGREDIENTS = [
        'gula_pasir', 'susu_uht', 'krimer_kental_manis', 'teh_celup',
        'indomie_goreng', 'beras', 'minyak_goreng', 'kecap_manis',
        'tepung_bumbu', 'tepung_terigu', 'saus_sambal', 'air_mineral_gelas',
        'sirup_strawberry', 'teh_kemasan',
    ];

    private array $categoryIds = [];

    private array $ingredientIds = [];

    /** @var array<string, Ingredient> */
    private array $ingredientModelsByKey = [];

    /** @var array<int, Ingredient> */
    private array $ingredientModelsById = [];

    /** @var array<int, string> */
    private array $ingredientKeysById = [];

    private array $ingredientUnits = [];

    /** @var array<string, float> */
    private array $dailyUsageByKey = [];

    /** @var array<string, float> */
    private array $totalDemandByKey = [];

    /** @var array<string, float> */
    private array $maxOrderNeedByKey = [];

    /** @var array<string, array<int, float>> */
    private array $dailyDemandByKey = [];

    private array $menuIds = [];

    /** @var array<int, string> */
    private array $menuNamesById = [];

    /** @var array<int, list<string>> */
    private array $menuIngredientKeysById = [];

    /** @var list<string> */
    private array $tableShortCodes = [];

    /** @var array<string, list<array{cashier_id: int, start: Carbon, end: Carbon}>> */
    private array $shiftIndex = [];

    /** @var list<int> */
    private array $cashierIds = [];

    private int $adminId = 1;

    private ?User $adminUser = null;

    private object $rng;

    private object $uuidRng;

    private object $supplierRng;

    private Carbon $start;

    private Carbon $end;

    private Carbon $runNow;

    private int $ordersPerDay;

    private float $discountRate;

    private CustomerOrderPlacement $customerPlacement;

    private CashierOrderPlacement $cashierPlacement;

    private OrderPaymentChoice $paymentChoice;

    private OrderStateMachine $stateMachine;

    private CreateReceivableAction $createReceivable;

    private RecordReceivablePaymentAction $recordReceivablePayment;

    private VoidReceivablePaymentAction $voidReceivablePayment;

    private BatchLifecycleService $batchLifecycle;

    private StockReconciliationService $stockReconciliation;

    private StockReservationService $stockReservations;

    private AggregateStockValidator $aggregateStock;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo seeding is only allowed in the local/testing environments.');
        }

        $this->runNow = now()->copy();
        $this->loadConfig();
        $this->resolveServices();
        // Faker's Generator destructor randomly reseeds PHP's global MT state,
        // so collect pending cycles before seeding to keep replay RNG deterministic.
        gc_collect_cycles();
        $this->rng = $this->makeRng(20220101);
        $this->uuidRng = $this->makeRng(0x5EED1234);
        $this->supplierRng = $this->makeRng(0xBEEF4321);
        $this->resolveUserIds();

        $previousTestNow = Carbon::hasTestNow() ? Carbon::getTestNow() : null;
        $previousOpportunisticRelease = config('stock.opportunistic_release.enabled');
        // Replayed historical events use a simulated clock; request-path
        // reapers would otherwise cancel submitted orders and release holds
        // mid-history. The explicit final cleanup below still expires holds at
        // runNow, matching the scheduled command.
        config(['stock.opportunistic_release.enabled' => false]);

        try {
            // Deterministic UUID v4 public_id values come from the seeder RNG
            // (PublicId::generate() uses Str::uuid()), keeping seeded rows
            // reproducible across runs.
            Str::createUuidsUsing(fn (): string => $this->nextUuid());

            $this->truncateTables();

            $masterAt = $this->start->copy()->subDays(2)->setTime(8, 0);
            if ($masterAt->greaterThan($this->runNow)) {
                $masterAt = $this->runNow->copy();
            }

            $this->withTime($masterAt, function (): void {
                $this->seedCategories();
                $this->seedIngredients();
                $this->seedMenus();
                $this->seedMenuIngredients();
                $this->seedCafeTables();
            });

            $this->seedCashierShifts();

            // Plans are built before batch seeding so every ingredient batch
            // can be sized from the same planned demand the app will deduct.
            $plans = $this->buildOrderPlans();
            $adjustmentPlans = $this->buildAdjustmentPlans();
            $this->analysePlanDemand($plans);
            $this->seedInitialBatches();

            $events = $this->buildEvents($plans, $adjustmentPlans);

            foreach ($events as $event) {
                $this->withTime($event['time'], function () use ($event, &$plans): void {
                    $this->executeEvent($event, $plans);
                });
            }

            // Release holds whose TTL elapsed after the final simulated event,
            // using the same service the scheduler/request path calls.
            $this->withTime($this->runNow->copy(), function (): void {
                do {
                    $released = $this->stockReservations->releaseExpired(200);
                } while ($released >= 200);
            });

            $this->command?->info('DemoCafeSeeder selesai: data '.$this->start->toDateString().' s/d '.$this->end->toDateString().'.');
        } finally {
            config(['stock.opportunistic_release.enabled' => $previousOpportunisticRelease]);
            Str::createUuidsNormally();
            Carbon::setTestNow($previousTestNow);
        }
    }

    private function loadConfig(): void
    {
        $startRaw = $this->seederEnvironment('SEED_START_DATE') ?? env('SEED_START_DATE');
        $endRaw = $this->seederEnvironment('SEED_END_DATE') ?? env('SEED_END_DATE');
        $ordersRaw = $this->seederEnvironment('SEED_ORDERS_PER_DAY') ?? env('SEED_ORDERS_PER_DAY');
        $discountRaw = $this->seederEnvironment('SEED_DISCOUNT_RATE') ?? env('SEED_DISCOUNT_RATE');

        $end = is_string($endRaw) && trim($endRaw) !== '' ? Carbon::parse($endRaw) : now();
        $this->end = $end->copy()->startOfDay();
        if ($this->end->greaterThan(now())) {
            $this->end = now()->startOfDay();
        }

        $this->start = is_string($startRaw) && trim($startRaw) !== ''
            ? Carbon::parse($startRaw)->startOfDay()
            : $this->end->copy()->subDays(self::DEFAULT_RANGE_DAYS - 1);

        $this->ordersPerDay = max(
            0,
            is_string($ordersRaw) && trim($ordersRaw) !== ''
                ? (int) $ordersRaw
                : self::ORDERS_PER_DAY,
        );
        $this->discountRate = (float) (
            is_string($discountRaw) && trim($discountRaw) !== ''
                ? $discountRaw
                : self::DISCOUNT_RATE
        );
    }

    private function resolveServices(): void
    {
        $this->customerPlacement = app(CustomerOrderPlacement::class);
        $this->cashierPlacement = app(CashierOrderPlacement::class);
        $this->paymentChoice = app(OrderPaymentChoice::class);
        $this->stateMachine = app(OrderStateMachine::class);
        $this->createReceivable = app(CreateReceivableAction::class);
        $this->recordReceivablePayment = app(RecordReceivablePaymentAction::class);
        $this->voidReceivablePayment = app(VoidReceivablePaymentAction::class);
        $this->batchLifecycle = app(BatchLifecycleService::class);
        $this->stockReconciliation = app(StockReconciliationService::class);
        $this->stockReservations = app(StockReservationService::class);
        $this->aggregateStock = app(AggregateStockValidator::class);
    }

    private function resolveUserIds(): void
    {
        $demoPassword = $this->seederEnvironment('DEMO_PASSWORD') ?? UserSeeder::DEFAULT_PASSWORD;
        $cashiers = User::where('role', 'cashier')->orderBy('id')->get();

        if ($cashiers->isEmpty()) {
            // DemoCafeSeeder can be run on its own. Use a deterministic
            // fallback account instead of a factory with a random email.
            $fallback = User::firstOrCreate(
                ['email' => 'kasir@minepos.com'],
                [
                    'name' => 'Ahmad Kasir',
                    'role' => 'cashier',
                    'status' => 'active',
                    'password' => $demoPassword,
                    'must_change_password' => false,
                ],
            );
            $cashiers = User::whereKey($fallback->id)->get();
        }

        $this->cashierIds = $cashiers->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $admin = User::where('role', 'admin')->orderBy('id')->first();

        if ($admin === null) {
            $admin = User::firstOrCreate(
                ['email' => 'admin@minepos.com'],
                [
                    'name' => 'Admin MinePOS',
                    'role' => 'admin',
                    'status' => 'active',
                    'password' => $demoPassword,
                    'must_change_password' => false,
                ],
            );
        }

        $this->adminUser = $admin;
        $this->adminId = (int) $admin->id;
    }

    private function truncateTables(): void
    {
        // Pertahanan berlapis: bahkan `db:seed --class=DemoCafeSeeder` langsung
        // tidak boleh mengosongkan database non-demo.
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Refusing to truncate tables outside local/testing.');
        }

        // Delete children before parents so foreign keys can stay enabled.
        foreach ([
            'stock_reservations', 'stock_movements', 'stock_adjustments',
            'order_payments', 'batch_payments', 'order_items', 'orders',
            'menu_ingredients', 'menus', 'ingredient_batches', 'ingredients',
            'menu_categories', 'cafe_tables', 'cashier_histories',
        ] as $table) {
            DB::table($table)->delete();
        }
    }

    private function seedCategories(): void
    {
        foreach (self::CATEGORIES as $key => $name) {
            $category = Category::create(['name' => $name]);
            $this->categoryIds[$key] = (int) $category->id;
        }
    }

    private function seedIngredients(): void
    {
        foreach (self::INGREDIENTS as $key => [$name, $unit, $threshold]) {
            $mode = in_array($key, self::FIFO_INGREDIENTS, true)
                ? BatchMode::Fifo->value
                : BatchMode::Fefo->value;

            $ingredient = Ingredient::create([
                'name' => $name,
                'unit' => $unit,
                'low_stock_threshold' => $threshold,
                'batch_mode' => $mode,
            ]);

            $id = (int) $ingredient->id;
            $this->ingredientIds[$key] = $id;
            $this->ingredientKeysById[$id] = $key;
            $this->ingredientModelsByKey[$key] = $ingredient;
            $this->ingredientModelsById[$id] = $ingredient;
            $this->ingredientUnits[$key] = $unit;
            $this->dailyUsageByKey[$key] = max(0.001, self::BATCH_CONFIG[$key][1] / 30);
        }
    }

    private function seedMenus(): void
    {
        foreach (self::MENUS as $name => $def) {
            $menu = Menu::create([
                'category_id' => $this->categoryIds[$def['category']],
                'name' => $name,
                'price' => $def['price'],
                'cost_price' => (int) round($def['price'] * 0.6),
                'status' => 'active',
                'discounted_price' => $def['price'] - $def['discount'],
            ]);

            $menuId = (int) $menu->id;
            $this->menuIds[$name] = $menuId;
            $this->menuNamesById[$menuId] = $name;
            $this->menuIngredientKeysById[$menuId] = array_keys($def['ingredients']);
        }
    }

    private function seedMenuIngredients(): void
    {
        $rows = [];

        foreach (self::MENUS as $menuName => $def) {
            foreach ($def['ingredients'] as $ingKey => $qty) {
                $rows[] = [
                    'menu_id' => $this->menuIds[$menuName],
                    'ingredient_id' => $this->ingredientIds[$ingKey],
                    'quantity_used' => $qty,
                    'unit' => $this->ingredientUnits[$ingKey] ?? null,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('menu_ingredients')->insert($rows);
        }
    }

    private function seedCafeTables(): void
    {
        $this->tableShortCodes = [];

        for ($n = 1; $n <= 10; $n++) {
            $table = CafeTable::create(['table_number' => $n]);
            $this->tableShortCodes[] = (string) $table->short_code;
        }
    }

    private function seedCashierShifts(): void
    {
        $this->shiftIndex = [];
        $count = count($this->cashierIds);
        $dayIndex = 0;

        for ($date = $this->start->copy(); $date->lte($this->end); $date->addDay()) {
            $key = $date->toDateString();

            $shifts = $count >= 2
                ? [
                    [$this->cashierIds[$dayIndex % $count], 7, 15],
                    [$this->cashierIds[($dayIndex + 1) % $count], 14, 22],
                ]
                : [
                    [$this->cashierIds[0], 7, 15],
                    [$this->cashierIds[0], 15, 23],
                ];

            foreach ($shifts as $n => [$cashierId, $startHour, $endHour]) {
                $startedAt = $date->copy()->setTime($startHour, 0, 0);
                $endedAt = $date->copy()->setTime($endHour, 0, 0);

                $this->shiftIndex[$key][] = [
                    'cashier_id' => (int) $cashierId,
                    'start' => $startedAt->copy(),
                    'end' => $endedAt->copy(),
                ];

                $sessionId = 'shift-'.$date->format('Ymd').'-'.($n + 1).'-'
                    .substr(hash('sha256', 'seed-session-'.$key.'-'.$n.'-'.$cashierId), 0, 20);

                $this->withTime($startedAt, function () use ($cashierId, $sessionId, $startedAt, $endedAt): void {
                    CashierHistory::create([
                        'user_id' => $cashierId,
                        'session_id' => $sessionId,
                        'started_at' => $startedAt,
                        'ended_at' => $endedAt,
                        'last_activity_at' => $endedAt,
                        'is_active' => false,
                    ]);
                });
            }

            $dayIndex++;
        }
    }

    private function analysePlanDemand(array $plans): void
    {
        $this->totalDemandByKey = [];
        $this->maxOrderNeedByKey = [];
        $this->dailyDemandByKey = [];

        foreach ($plans as $plan) {
            $offset = max(0, (int) $this->start->diffInDays($plan['time']->copy()->startOfDay()));
            $orderDemand = [];

            foreach ($plan['items'] as $item) {
                $menuName = $this->menuNamesById[$item['menu_id']] ?? null;
                if ($menuName === null) {
                    continue;
                }

                foreach (self::MENUS[$menuName]['ingredients'] as $key => $perPortion) {
                    $orderDemand[$key] = ($orderDemand[$key] ?? 0.0) + $perPortion * $item['quantity'];
                }
            }

            foreach ($orderDemand as $key => $need) {
                $this->totalDemandByKey[$key] = ($this->totalDemandByKey[$key] ?? 0.0) + $need;
                $this->dailyDemandByKey[$key][$offset] = ($this->dailyDemandByKey[$key][$offset] ?? 0.0) + $need;
                $this->maxOrderNeedByKey[$key] = max($this->maxOrderNeedByKey[$key] ?? 0.0, $need);
            }
        }
    }

    private function seedInitialBatches(): void
    {
        $rangeDays = max(1, (int) $this->start->diffInDays($this->end) + 1);

        foreach (self::INGREDIENTS as $key => [$name, $unit]) {
            $ingredient = $this->ingredientModelsByKey[$key];
            [$cost, $batchSize, , $expiryMonths] = self::BATCH_CONFIG[$key];

            $shelfDays = $expiryMonths < 1
                ? max(3, (int) round($expiryMonths * 30))
                : (int) round($expiryMonths * 30);
            $periodLength = max(3, $shelfDays);
            $totalWindow = $rangeDays + 7;
            $periodCount = max(1, (int) ceil($totalWindow / $periodLength));
            $maxOrderNeed = $this->maxOrderNeedByKey[$key] ?? 0.0;

            for ($period = 0; $period < $periodCount; $period++) {
                $fromDay = $period * $periodLength;
                $toDay = min($rangeDays, ($period + 1) * $periodLength);
                $periodDemand = 0.0;

                for ($day = $fromDay; $day < $toDay; $day++) {
                    $periodDemand += $this->dailyDemandByKey[$key][$day] ?? 0.0;
                }

                if ($period > 0 && $periodDemand <= 0.0) {
                    continue;
                }

                $expiry = $this->start->copy()->addDays(($period + 1) * $periodLength);
                $maxBackDays = max(1, min(20, $shelfDays));
                $receivedAt = $this->start->copy()
                    ->subDays($this->rng->int(1, $maxBackDays))
                    ->setTime($this->rng->int(7, 15), $this->rng->int(0, 59), $this->rng->int(0, 59));
                if ($receivedAt->greaterThan($this->runNow)) {
                    $receivedAt = $this->runNow->copy();
                }

                $qty = max(
                    (float) $batchSize,
                    round($periodDemand * 1.2 + $maxOrderNeed * 2 + $this->dailyUsageByKey[$key] * 2, 3),
                );
                if ($periodDemand <= 0.0) {
                    $qty = round(max((float) $batchSize, $this->dailyUsageByKey[$key] * 14) * $this->rng->float(1.0, 1.5), 3);
                }

                $unitCost = (int) round($cost * $this->rng->float(0.85, 1.15));
                $totalCost = max(1, (int) round($qty * $unitCost));
                $supplier = $this->rng->pick(array_keys(self::SUPPLIERS));

                $this->withTime($receivedAt, function () use (
                    $ingredient, $qty, $expiry, $receivedAt, $supplier, $totalCost,
                ): void {
                    $batch = $this->batchLifecycle->createBatch($ingredient, [
                        'quantity' => $qty,
                        'expiry_date' => $expiry->toDateString(),
                        'received_at' => $receivedAt,
                        'supplier_name' => $supplier,
                        'total_cost' => $totalCost,
                        'total_dibayar' => 0,
                        'allow_expired_usage' => false,
                    ]);

                    $this->maybeRecordBatchPayments($batch, $receivedAt);
                });
            }
        }
    }

    private function buildOrderPlans(): array
    {
        $plans = [];
        $seq = 0;
        $recentCutoff = $this->runNow->copy()->subDays(self::RECENT_WINDOW_DAYS)->startOfDay();

        for ($date = $this->start->copy(); $date->lte($this->end); $date->addDay()) {
            $dayKey = $date->toDateString();
            $target = $this->dayOrderTarget($date);

            if ($target <= 0 || empty($this->shiftIndex[$dayKey])) {
                continue;
            }

            $maxTime = $date->isSameDay($this->runNow)
                ? $this->runNow->copy()
                : $date->copy()->endOfDay();

            $availableShifts = array_values(array_filter(
                $this->shiftIndex[$dayKey],
                static fn (array $shift): bool => $shift['start']->lessThan($maxTime),
            ));

            if ($availableShifts === []) {
                continue;
            }

            $recent = $date->greaterThanOrEqualTo($recentCutoff);

            for ($i = 0; $i < $target; $i++) {
                $shift = $availableShifts[$this->rng->int(0, count($availableShifts) - 1)];
                $end = $shift['end']->lessThan($maxTime) ? $shift['end']->copy() : $maxTime->copy();
                $time = $this->randomTimeIn($shift['start'], $end);

                if ($time === null) {
                    $time = $end->copy();
                }
                if ($time->greaterThan($maxTime)) {
                    $time = $maxTime->copy();
                }
                if ($time->lessThan($shift['start'])) {
                    continue;
                }

                $menus = $this->pickMenus();
                $items = [];
                foreach ($menus as $menuName => $qty) {
                    $items[] = [
                        'menu_id' => $this->menuIds[$menuName],
                        'quantity' => $qty,
                    ];
                }

                $hasDiscount = $this->rng->int(1, 10000) <= (int) round($this->discountRate * 10000);
                $hasCustomerName = $this->rng->int(1, 100) <= 65;
                $tableCode = $this->rng->pick($this->tableShortCodes);
                $personName = fake('id_ID')->name();
                $receivableMethod = $this->rng->int(1, 2) === 1 ? 'cash' : 'qris';
                $receivableFraction = $this->rng->float(0.3, 0.7);

                $kind = $this->pickWeighted(self::ORDER_KIND_MIX, $this->rng);
                $paymentMethod = 'pay_later';
                $outcome = 'none';
                $cancelFromProcessing = false;

                if ($kind === 'pay_later') {
                    $outcome = $this->pickWeighted(self::PAY_LATER_OUTCOME_MIX, $this->rng);
                } else {
                    $mix = $kind === 'qr' ? self::QR_PAYMENT_MIX : self::CASHIER_PAYMENT_MIX;
                    $paymentMethod = $this->rng->int(1, 100) <= $mix['cash'] ? 'cash' : 'qris';

                    if (! $recent) {
                        $outcome = 'completed';
                    } else {
                        $outcome = $this->pickWeighted(self::RECENT_STATUS_MIX, $this->rng);

                        // Cashier-created orders start pending; they never pass
                        // through the customer submitted state.
                        if ($outcome === 'submitted' && $kind === 'cashier') {
                            $outcome = 'pending';
                        }

                        if ($outcome === 'cancelled' && $kind === 'qr') {
                            $cancelFromProcessing = $this->rng->int(1, 100) <= 25;
                        }
                    }
                }

                $plans[] = [
                    'seq' => $seq++,
                    'time' => $time,
                    'recent' => $recent,
                    'shift_cashier_id' => (int) $shift['cashier_id'],
                    'kind' => $kind,
                    'payment_method' => $paymentMethod,
                    'outcome' => $outcome,
                    'cancel_from_processing' => $cancelFromProcessing,
                    'receivable_method' => $receivableMethod,
                    'receivable_fraction' => $receivableFraction,
                    'has_discount_access' => $hasDiscount,
                    'has_customer_name' => $hasCustomerName,
                    'person_name' => $personName,
                    'table_code' => $tableCode,
                    'items' => $items,
                    'order' => null,
                    'payment' => null,
                ];
            }
        }

        $this->applyRecentCoverage($plans);

        return $plans;
    }

    /**
     * Guarantee the recent window demonstrates every reachable state even at
     * small experimental volumes, including both QR payment methods in the
     * submitted (awaiting cashier) and pending (accepted) states. Older days
     * intentionally stay completed for non-pay-later orders so historical
     * shift/order consistency tests remain deterministic.
     *
     * @param  array<int, array<string, mixed>>  $plans
     */
    private function applyRecentCoverage(array &$plans): void
    {
        $recent = array_keys(array_filter($plans, static fn (array $plan): bool => (bool) $plan['recent']));

        if ($recent === []) {
            return;
        }

        $requirements = [
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'qr' && $p['payment_method'] === 'cash' && $p['outcome'] === 'submitted',
                'set' => ['kind' => 'qr', 'payment_method' => 'cash', 'outcome' => 'submitted', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'qr' && $p['payment_method'] === 'qris' && $p['outcome'] === 'submitted',
                'set' => ['kind' => 'qr', 'payment_method' => 'qris', 'outcome' => 'submitted', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'qr' && $p['payment_method'] === 'cash' && $p['outcome'] === 'pending',
                'set' => ['kind' => 'qr', 'payment_method' => 'cash', 'outcome' => 'pending', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'qr' && $p['payment_method'] === 'qris' && $p['outcome'] === 'pending',
                'set' => ['kind' => 'qr', 'payment_method' => 'qris', 'outcome' => 'pending', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => in_array($p['kind'], ['qr', 'cashier'], true) && $p['outcome'] === 'processing',
                'set' => ['kind' => 'cashier', 'payment_method' => 'cash', 'outcome' => 'processing', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => in_array($p['kind'], ['qr', 'cashier'], true) && $p['outcome'] === 'completed',
                'set' => ['kind' => 'cashier', 'payment_method' => 'cash', 'outcome' => 'completed', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => in_array($p['kind'], ['qr', 'cashier'], true) && $p['outcome'] === 'cancelled',
                'set' => ['kind' => 'cashier', 'payment_method' => 'cash', 'outcome' => 'cancelled', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'pay_later' && $p['outcome'] === 'partial',
                'set' => ['kind' => 'pay_later', 'payment_method' => 'pay_later', 'outcome' => 'partial', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'pay_later' && in_array($p['outcome'], ['void_full', 'void_partial'], true),
                'set' => ['kind' => 'pay_later', 'payment_method' => 'pay_later', 'outcome' => 'void_full', 'cancel_from_processing' => false],
            ],
            [
                'match' => static fn (array $p): bool => $p['kind'] === 'pay_later' && $p['outcome'] === 'full',
                'set' => ['kind' => 'pay_later', 'payment_method' => 'pay_later', 'outcome' => 'full', 'cancel_from_processing' => false],
            ],
        ];

        $used = [];
        foreach ($requirements as $requirement) {
            $found = null;

            foreach ($recent as $index) {
                if (in_array($index, $used, true)) {
                    continue;
                }
                if (($requirement['match'])($plans[$index])) {
                    $found = $index;
                    break;
                }
            }

            if ($found === null) {
                foreach ($recent as $index) {
                    if (! in_array($index, $used, true)) {
                        $found = $index;
                        break;
                    }
                }

                if ($found === null) {
                    break;
                }

                $plans[$found] = array_merge($plans[$found], $requirement['set']);
            }

            $used[] = $found;
        }

        $this->pinFreshQrCoverage($plans, $recent);
    }

    /**
     * Pin the guaranteed QR submitted/pending coverage plans near runNow so
     * a real reaper pass at seed completion keeps at least one submitted QR
     * cash and one submitted QRIS order (and their active reservations).
     *
     * @param  array<int, array<string, mixed>>  $plans
     * @param  list<int>  $recent
     */
    private function pinFreshQrCoverage(array &$plans, array $recent): void
    {
        $targets = [
            ['payment_method' => 'cash', 'outcome' => 'submitted'],
            ['payment_method' => 'qris', 'outcome' => 'submitted'],
            ['payment_method' => 'cash', 'outcome' => 'pending'],
            ['payment_method' => 'qris', 'outcome' => 'pending'],
        ];

        $freshAt = $this->freshQrPlanTime();

        foreach ($targets as $target) {
            foreach ($recent as $index) {
                $plan = $plans[$index];

                if ($plan['kind'] !== 'qr'
                    || $plan['payment_method'] !== $target['payment_method']
                    || $plan['outcome'] !== $target['outcome']) {
                    continue;
                }

                $plans[$index]['time'] = $freshAt->copy();
                break;
            }
        }
    }

    private function freshQrPlanTime(): Carbon
    {
        $at = $this->runNow->copy()->subMinutes(self::FRESH_QR_LEAD_MINUTES);
        $floor = $this->start->copy()->startOfDay();

        if ($at->lessThan($floor)) {
            $at = $floor->copy();
        }

        if ($at->greaterThan($this->runNow)) {
            $at = $this->runNow->copy();
        }

        return $at;
    }

    private function buildAdjustmentPlans(): array
    {
        $totalDays = (int) $this->start->diffInDays($this->end) + 1;
        if ($totalDays <= 0) {
            return [];
        }

        $dayIndices = [];
        for ($i = 0; $i < $totalDays; $i++) {
            if ($i === 0 || $i % 10 === 0) {
                $dayIndices[] = $i;
            }
        }
        if ($totalDays > 1 && $totalDays < 10) {
            $second = min(2, $totalDays - 1);
            if (! in_array($second, $dayIndices, true)) {
                $dayIndices[] = $second;
                sort($dayIndices);
            }
        }

        $plans = [];
        foreach ($dayIndices as $k => $dayIndex) {
            $date = $this->start->copy()->addDays($dayIndex);
            $maxTime = $date->isSameDay($this->runNow) ? $this->runNow->copy() : $date->copy()->endOfDay();
            // Before opening (and before the 06:00 top-up) so a decrease never
            // steals stock already reserved for in-flight QR orders.
            $time = $date->copy()->setTime(
                5,
                $this->rng->int(0, 45),
                $this->rng->int(0, 59),
            );
            if ($time->greaterThan($maxTime)) {
                $time = $maxTime->copy();
            }
            if ($time->lessThan($date->copy()->startOfDay())) {
                continue;
            }

            $plans[] = [
                'time' => $time,
                'type' => $k % 2 === 0 ? AdjustmentType::Increase->value : AdjustmentType::Decrease->value,
                'ingredient_key' => $this->rng->pick(array_keys(self::INGREDIENTS)),
                'fraction' => $this->rng->float(0.05, 0.15),
                'factor' => $this->rng->int(1, 5),
            ];
        }

        return $plans;
    }

    private function buildEvents(array &$plans, array $adjustmentPlans): array
    {
        $events = [];
        $seq = 0;

        for ($date = $this->start->copy(); $date->lte($this->end); $date->addDay()) {
            $topUpAt = $date->copy()->setTime(6, 0, 0);
            if ($topUpAt->greaterThan($this->runNow)) {
                continue;
            }
            $events[] = ['time' => $topUpAt, 'seq' => $seq++, 'type' => 'top_up'];
        }

        foreach (array_keys($plans) as $index) {
            $plan = $plans[$index];
            $t0 = $plan['time'];

            if ($plan['kind'] === 'qr') {
                $events[] = ['time' => $t0->copy(), 'seq' => $seq++, 'type' => 'qr_place', 'plan' => $index];
                $tChoose = $this->eventTime($t0, 1, 3);
                $events[] = ['time' => $tChoose, 'seq' => $seq++, 'type' => 'qr_choose', 'plan' => $index];

                $needsAccept = in_array($plan['outcome'], ['pending', 'processing', 'completed'], true)
                    || ($plan['outcome'] === 'cancelled' && $plan['cancel_from_processing']);

                if ($needsAccept) {
                    $tAccept = $this->eventTime($tChoose, 1, 6);
                    $events[] = ['time' => $tAccept, 'seq' => $seq++, 'type' => 'qr_accept', 'plan' => $index];
                }

                if ($plan['outcome'] === 'processing') {
                    $tProc = $this->eventTime($tAccept, 2, 8);
                    $events[] = ['time' => $tProc, 'seq' => $seq++, 'type' => 'qr_process', 'plan' => $index];
                } elseif ($plan['outcome'] === 'completed') {
                    $tProc = $this->eventTime($tAccept, 2, 8);
                    $events[] = ['time' => $tProc, 'seq' => $seq++, 'type' => 'qr_process', 'plan' => $index];
                    $tComp = $this->eventTime($tProc, 10, 45);
                    $events[] = ['time' => $tComp, 'seq' => $seq++, 'type' => 'order_complete', 'plan' => $index];
                } elseif ($plan['outcome'] === 'cancelled') {
                    $last = $tChoose;
                    if ($plan['cancel_from_processing']) {
                        $tProc = $this->eventTime($tAccept, 2, 8);
                        $events[] = ['time' => $tProc, 'seq' => $seq++, 'type' => 'qr_process', 'plan' => $index];
                        $last = $tProc;
                    }
                    $tCancel = $this->eventTime($last, 5, 30);
                    $events[] = ['time' => $tCancel, 'seq' => $seq++, 'type' => 'order_cancel', 'plan' => $index];
                }
            } elseif ($plan['kind'] === 'cashier') {
                $events[] = ['time' => $t0->copy(), 'seq' => $seq++, 'type' => 'cashier_place', 'plan' => $index];

                if ($plan['outcome'] === 'processing') {
                    $tProc = $this->eventTime($t0, 2, 10);
                    $events[] = ['time' => $tProc, 'seq' => $seq++, 'type' => 'order_process', 'plan' => $index];
                } elseif ($plan['outcome'] === 'completed') {
                    $tProc = $this->eventTime($t0, 2, 10);
                    $events[] = ['time' => $tProc, 'seq' => $seq++, 'type' => 'order_process', 'plan' => $index];
                    $tComp = $this->eventTime($tProc, 10, 45);
                    $events[] = ['time' => $tComp, 'seq' => $seq++, 'type' => 'order_complete', 'plan' => $index];
                } elseif ($plan['outcome'] === 'cancelled') {
                    $tCancel = $this->eventTime($t0, 5, 30);
                    $events[] = ['time' => $tCancel, 'seq' => $seq++, 'type' => 'order_cancel', 'plan' => $index];
                }
            } else {
                $events[] = ['time' => $t0->copy(), 'seq' => $seq++, 'type' => 'paylater_place', 'plan' => $index];

                if (in_array($plan['outcome'], ['full', 'partial', 'void_full', 'void_partial'], true)) {
                    $tPay = $this->eventTimeHours($t0, 1, 48);
                    $events[] = ['time' => $tPay, 'seq' => $seq++, 'type' => 'receivable_pay', 'plan' => $index];

                    if (str_starts_with($plan['outcome'], 'void_')) {
                        $tVoid = $this->eventTimeHours($tPay, 1, 12, $tPay);
                        $events[] = ['time' => $tVoid, 'seq' => $seq++, 'type' => 'receivable_void', 'plan' => $index];
                    }
                }
            }
        }

        foreach ($adjustmentPlans as $adjustment) {
            $events[] = ['time' => $adjustment['time']->copy(), 'seq' => $seq++, 'type' => 'stock_adjust', 'data' => $adjustment];
        }

        usort($events, static function (array $a, array $b): int {
            return ($a['time']->getTimestamp() <=> $b['time']->getTimestamp()) ?: ($a['seq'] <=> $b['seq']);
        });

        return $events;
    }

    private function executeEvent(array $event, array &$plans): void
    {
        $index = $event['plan'] ?? null;

        match ($event['type']) {
            'top_up' => $this->topUpAllIngredients(),
            'qr_place' => $this->executeQrPlace($index, $plans),
            'qr_choose' => $this->executeQrChoose($index, $plans),
            'qr_accept' => $this->executeQrAccept($index, $plans),
            'qr_process' => $this->executeQrProcess($index, $plans),
            'cashier_place' => $this->executeCashierPlace($index, $plans),
            'order_process' => $this->executeCashierProcess($index, $plans),
            'order_complete' => $this->executeComplete($index, $plans),
            'order_cancel' => $this->executeCancel($index, $plans),
            'paylater_place' => $this->executePayLaterPlace($index, $plans),
            'receivable_pay' => $this->executeReceivablePay($index, $plans),
            'receivable_void' => $this->executeReceivableVoid($index, $plans),
            'stock_adjust' => $this->executeStockAdjustment($event['data']),
        };
    }

    private function executeQrPlace(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $data = [
            'customer_name' => $plan['person_name'],
            'phone' => null,
            'table_code' => $plan['table_code'],
            'has_discount_access' => $plan['has_discount_access'],
            'items' => $plan['items'],
        ];

        $plan['order'] = $this->placeWithStockRetry(
            $plan,
            fn (): Order => $this->customerPlacement->place($data, false),
        );
    }

    private function executeQrChoose(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('QR draft belum dibuat sebelum pemilihan pembayaran.');
        }

        if ($plan['payment_method'] === 'qris') {
            $confirmed = $this->paymentChoice->chooseQris($order);
            if (! $confirmed instanceof Order) {
                throw new RuntimeException('Draft QR gagal dikonfirmasi QRIS.');
            }
            $plan['order'] = $confirmed;
        } else {
            $code = $this->paymentChoice->chooseCash($order);
            if ($code === null) {
                throw new RuntimeException('Draft QR gagal dikonfirmasi tunai.');
            }
            $order->refresh();
            $plan['order'] = $order;
        }
    }

    private function executeQrAccept(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan QR tidak ditemukan saat diterima kasir.');
        }

        if ($plan['payment_method'] === 'qris') {
            $this->stateMachine->acceptQris($order, $plan['shift_cashier_id']);
        } else {
            $this->stateMachine->acceptSubmitted($order, $plan['shift_cashier_id']);
        }

        $order->refresh();
        $plan['order'] = $order;
    }

    private function executeQrProcess(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan QR tidak ditemukan saat diproses.');
        }

        $this->stateMachine->startProcessing(
            $order,
            PaymentMethod::from($plan['payment_method']),
            $plan['shift_cashier_id'],
        );

        $order->refresh();
        $plan['order'] = $order;
    }

    private function executeCashierPlace(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $data = [
            'payment_method' => $plan['payment_method'],
            'customer_name' => $plan['has_customer_name'] ? $plan['person_name'] : null,
            'phone' => null,
            'has_discount_access' => $plan['has_discount_access'],
            'items' => $plan['items'],
        ];

        $plan['order'] = $this->placeWithStockRetry(
            $plan,
            fn (): Order => $this->cashierPlacement->place($data, $plan['shift_cashier_id']),
        );
    }

    private function executeCashierProcess(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan kasir tidak ditemukan saat diproses.');
        }

        // Cashier-created QRIS orders still need the QRIS acceptance use case
        // (qris_status accepted) before startProcessing() allows processing.
        if ($plan['payment_method'] === 'qris') {
            $this->stateMachine->acceptQris($order, $plan['shift_cashier_id']);
            $order->refresh();
        }

        $this->stateMachine->startProcessing(
            $order,
            PaymentMethod::from($plan['payment_method']),
            $plan['shift_cashier_id'],
        );

        $order->refresh();
        $plan['order'] = $order;
    }

    private function executeComplete(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan tidak ditemukan saat diselesaikan.');
        }

        $this->stateMachine->complete($order, $plan['shift_cashier_id']);
        $order->refresh();
        $plan['order'] = $order;
    }

    private function executeCancel(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan tidak ditemukan saat dibatalkan.');
        }

        $this->stateMachine->cancel($order, 'Dibatalkan oleh kasir (demo)', $plan['shift_cashier_id']);
        $order->refresh();
        $plan['order'] = $order;
    }

    private function executePayLaterPlace(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $items = [];

        foreach ($plan['items'] as $item) {
            $items[] = [
                'menu_id' => $item['menu_id'],
                'quantity' => $item['quantity'],
                'price_type' => $plan['has_discount_access'] ? 'discount' : 'normal',
            ];
        }

        $data = [
            'customer_name' => $plan['person_name'],
            'phone' => null,
            'cashier_id' => $plan['shift_cashier_id'],
            'items' => $items,
            'paid_amount' => 0,
        ];

        $order = $this->placeWithStockRetry(
            $plan,
            fn (): Order => $this->createReceivable->handle($data, $this->adminUser),
        );

        $plan['order'] = $order->refresh();
    }

    private function executeReceivablePay(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $order = $plan['order'];

        if (! $order instanceof Order) {
            throw new RuntimeException('Pesanan piutang tidak ditemukan saat pembayaran.');
        }

        $order = $order->refresh();
        $total = (int) $order->total_amount;
        if ($total <= 0) {
            return;
        }

        $isPartial = in_array($plan['outcome'], ['partial', 'void_partial'], true);
        $amount = $isPartial
            ? max(1, min($total - 1, (int) round($total * $plan['receivable_fraction'])))
            : $total;

        if ($amount <= 0) {
            return;
        }

        $note = match ($plan['outcome']) {
            'partial', 'void_partial' => 'Pembayaran sebagian',
            default => 'Pelunasan dari Pesanan Aktif',
        };

        $plan['payment'] = $this->recordReceivablePayment->handle($order, [
            'amount' => $amount,
            'payment_method' => $plan['receivable_method'],
            'note' => $note,
        ], $this->adminUser);

        $plan['order'] = $order->refresh();
    }

    private function executeReceivableVoid(int $index, array &$plans): void
    {
        $plan = &$plans[$index];
        $payment = $plan['payment'];

        if ($payment === null) {
            return;
        }

        $this->voidReceivablePayment->handle($payment, $this->adminUser, 'Koreksi pembayaran demo');

        if ($plan['order'] instanceof Order) {
            $plan['order'] = $plan['order']->refresh();
        }
    }

    private function executeStockAdjustment(array $adjustment): void
    {
        $ingredient = $this->ingredientModelsByKey[$adjustment['ingredient_key']] ?? null;
        if (! $ingredient instanceof Ingredient) {
            return;
        }

        if ($adjustment['type'] === AdjustmentType::Decrease->value) {
            $available = (float) IngredientBatch::query()
                ->where('ingredient_id', $ingredient->id)
                ->available()
                ->sum('quantity');

            if ($available <= 0.01) {
                foreach ($this->ingredientModelsById as $candidateId => $candidate) {
                    $candidateAvailable = (float) IngredientBatch::query()
                        ->where('ingredient_id', $candidateId)
                        ->available()
                        ->sum('quantity');

                    if ($candidateAvailable > 0.5) {
                        $ingredient = $candidate;
                        $available = $candidateAvailable;
                        break;
                    }
                }
            }

            if ($available <= 0.001) {
                return;
            }

            $key = $this->ingredientKeysById[$ingredient->id] ?? $adjustment['ingredient_key'];
            $ema = $this->dailyUsageByKey[$key] ?? 1;
            $qty = max(0.5, round($ema * $adjustment['factor'], 3));
            $max = round(max(0.0, $available * min(0.1, $adjustment['fraction'])), 3);
            if ($qty > $max) {
                $qty = $max;
            }
            if ($qty <= 0.001 || $qty >= $available) {
                return;
            }

            $this->stockReconciliation->createManualAdjustment(
                $ingredient->id,
                $qty,
                AdjustmentType::Decrease->value,
                'Bahan rusak / kedaluwarsa: penyesuaian stok',
                $this->adminId,
                now()->toDateTimeString(),
            );

            return;
        }

        // The adjustment service increments the newest batch with an exact
        // `WHERE quantity = <3-decimal cast>` optimistic check; SQLite stores
        // consumed decimal quantities as binary floats that may sit a hair
        // below the cast. Pick a candidate whose newest batch still matches.
        $candidate = null;
        foreach ([$ingredient] + array_values($this->ingredientModelsById) as $option) {
            $latest = $option->batches()->orderByDesc('received_at')->first();
            if ($latest === null) {
                continue;
            }
            $raw = (float) $latest->getRawOriginal('quantity');
            $cast = (float) $latest->quantity;
            if ($raw === $cast) {
                $candidate = $option;
                break;
            }
        }
        if (! $candidate instanceof Ingredient) {
            return;
        }

        $key = $this->ingredientKeysById[$candidate->id] ?? $adjustment['ingredient_key'];
        $ema = $this->dailyUsageByKey[$key] ?? 1;
        $qty = max(0.5, round($ema * $adjustment['factor'], 3));

        $this->stockReconciliation->createManualAdjustment(
            $candidate->id,
            $qty,
            AdjustmentType::Increase->value,
            'Koreksi stok setelah stock opname',
            $this->adminId,
            now()->toDateTimeString(),
        );
    }

    private function topUpAllIngredients(): void
    {
        foreach ($this->ingredientModelsByKey as $key => $ingredient) {
            $available = (float) IngredientBatch::query()
                ->where('ingredient_id', $ingredient->id)
                ->available()
                ->sum('quantity');

            $threshold = max(0.001, ($this->dailyUsageByKey[$key] ?? 0.001) * 5);
            if ($available < $threshold) {
                $this->restockIngredient($ingredient);
            }
        }
    }

    private function placeWithStockRetry(array &$plan, callable $placement): Order
    {
        $lastException = null;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                return $placement();
            } catch (ValidationException $exception) {
                if (! $this->isStockShortageValidation($exception)) {
                    throw $exception;
                }
                $lastException = $exception;
                $this->topUpForShortages($plan['items']);
            } catch (InsufficientStockException $exception) {
                $lastException = $exception;
                $this->topUpForShortages($plan['items']);
            }
        }

        throw $lastException ?? new RuntimeException('Pesanan gagal dibuat karena stok.');
    }

    private function isStockShortageValidation(ValidationException $exception): bool
    {
        foreach ($exception->errors() as $messages) {
            foreach ($messages as $message) {
                if (is_string($message) && stripos($message, 'stok') !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function topUpForShortages(array $items): void
    {
        $quantities = [];
        foreach ($items as $item) {
            $menuId = (int) $item['menu_id'];
            $quantities[$menuId] = ($quantities[$menuId] ?? 0) + (int) $item['quantity'];
        }

        $shortages = $this->aggregateStock->shortages($quantities);
        $topped = false;

        foreach ($shortages as $shortage) {
            $ingredient = $this->ingredientModelsById[$shortage['ingredient_id']] ?? null;
            if ($ingredient instanceof Ingredient) {
                $this->restockIngredient($ingredient, (float) $shortage['needed']);
                $topped = true;
            }
        }

        if ($topped) {
            return;
        }

        $ingredientIds = [];
        foreach ($items as $item) {
            $menuId = (int) $item['menu_id'];
            foreach ($this->menuIngredientKeysById[$menuId] ?? [] as $ingKey) {
                $ingredientIds[$this->ingredientIds[$ingKey] ?? 0] = true;
            }
        }

        foreach (array_keys($ingredientIds) as $ingredientId) {
            $ingredient = $this->ingredientModelsById[$ingredientId] ?? null;
            if ($ingredient instanceof Ingredient) {
                $this->restockIngredient($ingredient);
            }
        }
    }

    private function restockIngredient(Ingredient $ingredient, float $extraNeeded = 0.0): IngredientBatch
    {
        $key = $this->ingredientKeysById[$ingredient->id] ?? null;
        if ($key === null) {
            throw new RuntimeException('Bahan tidak dikenal untuk restock demo.');
        }

        [$cost, $batchSize, , $expiryMonths] = self::BATCH_CONFIG[$key];
        $ema = $this->dailyUsageByKey[$key] ?? 0.001;

        // Safely oversized fallback batch: a shortage retry must never leave a
        // batch that can be exhausted mid-seed (the app's conditional decrement
        // compares 3-decimal cast values against raw SQLite floats).
        $qty = max(
            (float) $batchSize,
            round(($this->totalDemandByKey[$key] ?? 0.0) * 0.5 + $extraNeeded * 2 + $ema * 14, 3),
        );
        if ($extraNeeded > 0) {
            $qty = max($qty, round($extraNeeded * 1.2, 3));
        }
        if ($qty <= 0) {
            $qty = 0.001;
        }

        $receivedAt = now()->copy();
        $expiry = $expiryMonths < 1
            ? $receivedAt->copy()->addDays(max(3, (int) round($expiryMonths * 30)))
            : $receivedAt->copy()->addMonths((int) $expiryMonths);

        $unitCost = (int) round($cost * $this->supplierRng->float(0.85, 1.15));
        $totalCost = max(1, (int) round($qty * $unitCost));
        $supplier = $this->supplierRng->pick(array_keys(self::SUPPLIERS));

        $batch = $this->batchLifecycle->createBatch($ingredient, [
            'quantity' => $qty,
            'expiry_date' => $expiry->toDateString(),
            'received_at' => $receivedAt,
            'supplier_name' => $supplier,
            'total_cost' => $totalCost,
            'total_dibayar' => 0,
            'allow_expired_usage' => false,
        ]);

        $this->maybeRecordBatchPayments($batch, $receivedAt);

        return $batch;
    }

    private function maybeRecordBatchPayments(IngredientBatch $batch, Carbon $receivedAt): void
    {
        $totalCost = (int) $batch->total_cost;
        if ($totalCost <= 0) {
            return;
        }

        $unpaid = $this->supplierRng->int(1, 10000) <= (int) round(self::PAYABLE_UNPAID_RATIO * 10000);

        if ($unpaid) {
            $partial = $this->supplierRng->int(1, 100) <= 50;
            if (! $partial) {
                return;
            }

            $amount = (int) round($totalCost * $this->supplierRng->float(0.3, 0.7));
            $amount = max(1, min($totalCost - 1, $amount));
            if ($amount <= 0) {
                return;
            }

            $payAt = $this->simulatedBatchPaymentDate($receivedAt);
            $method = $this->supplierRng->pick(['cash', 'transfer', 'qris']);

            $this->withTime($payAt, function () use ($batch, $amount, $payAt, $method): void {
                $this->batchLifecycle->recordSupplierPayment($batch, [
                    'amount' => $amount,
                    'payment_date' => $payAt,
                    'payment_method' => $method,
                ]);
            });

            return;
        }

        $payAt = $this->simulatedBatchPaymentDate($receivedAt);
        $method = $this->supplierRng->pick(['cash', 'transfer', 'qris']);

        $this->withTime($payAt, function () use ($batch, $totalCost, $payAt, $method): void {
            $this->batchLifecycle->recordSupplierPayment($batch, [
                'amount' => $totalCost,
                'payment_date' => $payAt,
                'payment_method' => $method,
            ]);
        });
    }

    private function simulatedBatchPaymentDate(Carbon $receivedAt): Carbon
    {
        $at = $receivedAt->copy()
            ->addDays($this->supplierRng->int(0, 14))
            ->setTime($this->supplierRng->int(8, 16), $this->supplierRng->int(0, 59), 0);

        if ($at->lessThan($receivedAt)) {
            $at = $receivedAt->copy();
        }
        if ($at->greaterThan($this->runNow)) {
            $at = $this->runNow->copy();
        }

        return $at;
    }

    private function dayOrderTarget(Carbon $date): int
    {
        $multiplier = in_array($date->dayOfWeek, [Carbon::SATURDAY, Carbon::SUNDAY], true)
            ? self::WEEKEND_MULTIPLIER
            : 1.0;
        $season = self::MONTHLY_SEASONALITY[$date->month] ?? 1.0;
        $jitter = 1 + $this->rng->float(-self::DAILY_JITTER, self::DAILY_JITTER);

        return max(0, (int) round($this->ordersPerDay * $multiplier * $season * $jitter));
    }

    private function randomTimeIn(Carbon $start, Carbon $end): ?Carbon
    {
        $startMinutes = $start->hour * 60 + $start->minute;
        $endMinutes = $end->hour * 60 + $end->minute;

        if ($endMinutes - $startMinutes < 1) {
            return null;
        }

        $minute = $this->rng->int($startMinutes, $endMinutes - 1);

        return $start->copy()->setTime(
            intdiv($minute, 60),
            $minute % 60,
            $this->rng->int(0, 59),
        );
    }

    private function eventTime(Carbon $base, int $minMinutes, int $maxMinutes, ?Carbon $floor = null): Carbon
    {
        $minutes = $this->rng->int($minMinutes, max($minMinutes, $maxMinutes));
        $seconds = $this->rng->int(0, 59);
        $at = $base->copy()->addMinutes($minutes)->addSeconds($seconds);

        if ($floor !== null && $at->lessThan($floor)) {
            $at = $floor->copy();
        }
        if ($at->greaterThan($this->runNow)) {
            $at = $this->runNow->copy();
        }
        if ($floor !== null && $at->lessThan($floor)) {
            $at = $floor->copy();
        }

        return $at;
    }

    private function eventTimeHours(Carbon $base, int $minHours, int $maxHours, ?Carbon $floor = null): Carbon
    {
        $hours = $this->rng->int($minHours, max($minHours, $maxHours));
        $minutes = $this->rng->int(0, 59);
        $seconds = $this->rng->int(0, 59);
        $at = $base->copy()->addHours($hours)->addMinutes($minutes)->addSeconds($seconds);

        if ($floor !== null && $at->lessThan($floor)) {
            $at = $floor->copy();
        }
        if ($at->greaterThan($this->runNow)) {
            $at = $this->runNow->copy();
        }
        if ($floor !== null && $at->lessThan($floor)) {
            $at = $floor->copy();
        }

        return $at;
    }

    private function pickMenus(): array
    {
        $count = $this->rng->int(self::ITEMS_MIN, self::ITEMS_MAX);
        $names = array_keys(self::MENUS);
        $count = min($count, count($names));
        $picked = [];

        while (count($picked) < $count) {
            $weights = [];
            foreach ($names as $name) {
                if (isset($picked[$name])) {
                    continue;
                }
                $weights[$name] = $this->menuWeight($name, $picked);
            }
            $chosen = $this->weightedPick($weights);
            $picked[$chosen] = $this->rng->int(self::QTY_MIN, self::QTY_MAX);
        }

        return $picked;
    }

    private function menuWeight(string $name, array $picked): float
    {
        $category = self::MENUS[$name]['category'];
        $weight = match ($category) {
            'makanan_berat' => 1.5,
            'makanan_ringan' => 2.0,
            'minuman_kemasan' => 2.0,
            default => 3.0,
        };

        if (! empty($picked)) {
            $pickedDrink = false;
            $pickedFood = false;
            foreach (array_keys($picked) as $pickedName) {
                $pickedCategory = self::MENUS[$pickedName]['category'];
                if (str_starts_with($pickedCategory, 'makanan')) {
                    $pickedFood = true;
                } else {
                    $pickedDrink = true;
                }
            }
            $isFood = str_starts_with($category, 'makanan');
            if ($pickedDrink && $isFood) {
                $weight *= 2.2;
            }
            if ($pickedFood && ! $isFood) {
                $weight *= 2.2;
            }
        }

        return $weight;
    }

    private function weightedPick(array $weights): string
    {
        $total = array_sum($weights);
        $roll = $this->rng->float(0, $total);

        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }

    private function pickWeighted(array $weights, object $rng): string
    {
        $total = array_sum($weights);
        $roll = $rng->int(1, max(1, (int) $total));
        $cumulative = 0;

        foreach ($weights as $key => $weight) {
            $cumulative += $weight;
            if ($roll <= $cumulative) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }

    /**
     * UUID v4 deterministik dari RNG seed tetap agar public_id reproducible.
     * `Str::uuid()` normal tetap dipakai oleh production; seeder hanya
     * memasang factory sementara selama seeding.
     */
    private function nextUuid(): string
    {
        $bytes = '';
        for ($i = 0; $i < 16; $i++) {
            $bytes .= chr($this->uuidRng->int(0, 255));
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'
            .substr($hex, 8, 4).'-'
            .substr($hex, 12, 4).'-'
            .substr($hex, 16, 4).'-'
            .substr($hex, 20, 12);
    }

    private function withTime(Carbon $time, callable $callback): mixed
    {
        $previous = Carbon::hasTestNow() ? Carbon::getTestNow() : null;
        Carbon::setTestNow($time->copy());

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    private function makeRng(int $seed): object
    {
        return new class($seed)
        {
            public function __construct(int $seed)
            {
                mt_srand($seed);
            }

            public function int(int $min, int $max): int
            {
                return mt_rand($min, $max);
            }

            public function float(float $min, float $max): float
            {
                return $min + mt_rand() / mt_getrandmax() * ($max - $min);
            }

            public function pick(array $items): mixed
            {
                return $items[mt_rand(0, count($items) - 1)];
            }
        };
    }
}
