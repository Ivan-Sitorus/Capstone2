/**
 * Tipe entity dan view-model yang muncul di props Inertia.
 *
 * Enum diserialisasi Laravel sebagai string value (bukan objek enum), uang
 * selalu integer rupiah, dan tanggal selalu string ISO-8601. Field bertanda
 * opsional menandakan payload halaman memang memilih kolom tersebut secara
 * parsial; bukan berarti nilai database dapat dihilangkan.
 */

/** Tanggal/waktu ISO-8601 dari `toISOString()` atau serialisasi Carbon. */
export type ISODateString = string;

/** `App\Enums\OrderStatus`. */
export type OrderStatus = 'submitted' | 'pending' | 'processing' | 'completed' | 'cancelled' | 'unpaid';

/** `App\Enums\PaymentMethod`. */
export type PaymentMethod = 'cash' | 'qris' | 'transfer' | 'pay_later';

/** Metode yang diterima ledger pembayaran piutang (tanpa `pay_later`). */
export type ReceivablePaymentMethod = 'cash' | 'qris' | 'transfer';

/** `App\Enums\QrisStatus`. */
export type QrisStatus = 'accepted' | 'rejected' | 'proof_submitted';

/** `App\Enums\MenuStatus`. */
export type MenuStatus = 'active' | 'inactive';

/** `App\Enums\OrderType`. */
export type OrderType = 'qr' | 'cashier';

/** Status ketersediaan dari dekorator `MenuStockService`. */
export type MenuAvailabilityStatus = 'sold_out' | 'remaining' | 'unlimited';

/** `App\Enums\Unit` untuk unit bahan. */
export type IngredientUnit = 'gram' | 'kg' | 'ml' | 'liter' | 'pcs' | 'buah' | 'sachet';

/** `App\Enums\BatchMode` untuk urutan pemakaian batch bahan. */
export type IngredientBatchMode = 'fefo' | 'fifo';

/** Relasi user ringkas yang ikut dikirim pada beberapa payload. */
export interface UserSummary {
    id: number;
    name: string;
}

/** Relasi meja ringkas (`tablePayload`). */
export interface CafeTableSummary {
    table_number: string;
    short_code: string;
}

/** Baris `cafe_tables` lengkap. */
export interface CafeTable extends CafeTableSummary {
    id: number;
}

/** Relasi menu ringkas pada item pesanan. */
export interface MenuSummary {
    id: number;
    name: string;
}

/**
 * Ketersediaan menu hasil dekorasi server.
 *
 * `available_servings === null` berarti menu tidak punya resep yang dilacak
 * (unlimited), sedangkan `0` berarti habis.
 */
export interface StockAvailability {
    available_servings: number | null;
    is_available: boolean;
    availability_status: MenuAvailabilityStatus;
}

/**
 * Menu pada katalog kasir/pelanggan.
 *
 * `category_id`, `name`, `price`, `discounted_price`, dan `status` selalu
 * dipilih kedua katalog. `image` hanya dikirim katalog pelanggan; `cost_price`
 * dan `image_url` hanya ada pada model penuh (mis. admin), jadi opsional di
 * kontrak halaman.
 */
export interface Menu extends Partial<StockAvailability> {
    id: number;
    category_id: number;
    name: string;
    price: number;
    discounted_price: number | null;
    status: MenuStatus;
    cost_price?: number;
    image?: string | null;
    image_url?: string | null;
    created_at?: ISODateString;
    updated_at?: ISODateString;
    deleted_at?: ISODateString | null;
}

/** Kategori menu beserta menu aktif yang sudah didekorasi ketersediaannya. */
export interface Category {
    id: number;
    name: string;
    menus: Menu[];
    created_at?: ISODateString;
    updated_at?: ISODateString;
    deleted_at?: ISODateString | null;
}

/** Metadata chip kategori pelanggan: tanpa nested menu, hanya hitungan aktif. */
export interface MenuCategorySummary {
    id: number;
    name: string;
    menu_count: number;
}

/**
 * Item pesanan pada berbagai payload.
 *
 * `name` adalah hasil join `menus.name` (fallback "Menu dihapus"); field
 * relasi/kolom lain opsional karena tiap controller memilih kolom berbeda.
 */
export interface OrderItem {
    id: number;
    quantity: number;
    unit_price: number;
    subtotal: number;
    /** Foreign key numerik internal (`orders.id`), bukan route param. */
    order_id?: number;
    menu_id?: number;
    item_position?: number;
    cost_price?: number;
    name?: string | null;
    menu?: MenuSummary | null;
}

/** Item pesanan ringkas yang dipakai daftar aktif/riwayat/struk. */
export interface OrderItemSummary {
    id?: number;
    name: string | null;
    quantity: number;
    unit_price: number;
    subtotal: number;
}

/** Baris ledger pembayaran (`order_payments`). */
export interface Payment {
    id: number;
    amount: number;
    payment_method: ReceivablePaymentMethod;
    payment_date: ISODateString;
    /** Foreign key numerik internal (`orders.id`), bukan route param. */
    order_id?: number;
    cashier_id?: number | null;
    cashier_name?: string | null;
    note?: string | null;
    voided_at?: ISODateString | null;
    /** Label hasil `PaymentMethod::label()` pada payload struk. */
    payment_label?: string | null;
}

/** Item piutang yang sudah dinormalisasi controller. */
export interface ReceivableItem {
    id: number;
    name: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
}

/**
 * Baris daftar piutang (`CashierReceivableController::index`).
 *
 * `paid_amount`, `remaining_amount`, dan `is_paid` adalah accessor model yang
 * dihitung dari pembayaran yang belum di-void.
 */
export interface Receivable {
    /** Primary key internal untuk key/state React; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk aksi pembayaran piutang. */
    public_id: string;
    order_code: string;
    customer_name: string | null;
    phone: string | null;
    total_amount: number;
    paid_amount: number;
    remaining_amount: number;
    is_paid: boolean;
    status: OrderStatus;
    created_at: ISODateString;
    cashier_name: string | null;
    last_payment_date: ISODateString | null;
    items: ReceivableItem[];
    payments: Payment[];
}

/** Ringkasan pesanan yang dipakai beberapa daftar pelanggan/kasir. */
export interface OrderSummary {
    id: number;
    order_code: string;
    status: OrderStatus;
    payment_method: PaymentMethod | null;
    customer_name: string | null;
    total_amount: number;
    created_at: ISODateString;
}

/**
 * Bentuk model `orders` lengkap.
 *
 * Halaman memakai proyeksi yang lebih sempit; interface ini menjadi acuan
 * kolom database dan accessor, bukan janji bahwa semua field ada di setiap
 * props. Relasi hanya terisi bila controller memuatnya.
 */
export interface Order {
    /** Primary key internal untuk key/join React; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk semua URL pesanan. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    order_type: OrderType;
    payment_method: PaymentMethod | null;
    customer_name: string | null;
    phone: string | null;
    table_id: number | null;
    cashier_id: number | null;
    processed_by: number | null;
    total_amount: number;
    receipt_token: string;
    payment_proof: string | null;
    rejection_note: string | null;
    qris_note: string | null;
    qris_status: QrisStatus | null;
    qris_resubmit_attempts: number;
    created_at: ISODateString;
    updated_at: ISODateString;
    processed_at: ISODateString | null;
    completed_at: ISODateString | null;
    cancelled_at: ISODateString | null;
    items?: OrderItem[];
    cafe_table?: CafeTable | null;
    cashier?: UserSummary | null;
    order_payments?: Payment[];
    paid_amount?: number;
    remaining_amount?: number;
    is_paid?: boolean;
}

/**
 * Bahan baku (`ingredients`).
 *
 * `low_stock_threshold` memakai cast `decimal:3` Laravel sehingga JSON-nya
 * string (mis. "2.500"), bukan number.
 */
export interface Ingredient {
    id: number;
    name: string;
    unit: IngredientUnit;
    low_stock_threshold: string | null;
    batch_mode: IngredientBatchMode;
    total_stock?: number;
    created_at?: ISODateString;
    updated_at?: ISODateString;
    deleted_at?: ISODateString | null;
}
