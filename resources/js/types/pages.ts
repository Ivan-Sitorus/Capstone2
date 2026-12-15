/**
 * Props per halaman Inertia, dicocokkan dengan `Inertia::render()` di
 * controller. Semua halaman juga menerima shared props dari
 * `HandleInertiaRequests`; interface di sini meng-extend `SharedProps` agar
 * pemakaian di komponen tidak perlu menggabungkan dua tipe.
 *
 * Tipe ini belum dipasang ke file JSX (P8-02 tidak mengonversi halaman);
 * file ini adalah kontrak untuk konversi TSX pada lane P8-04/P8-05/P8-06.
 */

import type {
    ActiveOrderFilters,
    CursorPaginatedResponse,
    CustomerMenuFilters,
    CustomerMenuPagination,
    PaginatedResponse,
} from './api';
import type {
    CafeTableSummary,
    Category,
    ISODateString,
    Menu,
    MenuCategorySummary,
    OrderStatus,
    PaymentMethod,
    QrisStatus,
    Receivable,
} from './models';
import type { AuthUser, ReceiptCafeProfile, SharedProps } from './shared';

/* ───────────────────────────── Cashier ───────────────────────────── */

/** `CashierDashboardController::index()` — `DashboardService` payload. */
export interface RecentTransaction {
    id: number;
    order_code: string;
    customer_name: string | null;
    itemsSummary: string;
    total_amount: number;
    payment_method: PaymentMethod | null;
    status: OrderStatus;
}

export interface CashierDashboardPageProps extends SharedProps {
    totalSales: number;
    transactionCount: number;
    activeOrders: number;
    cashPending: number;
    qrisPending: number;
    recentTransactions: RecentTransaction[];
}

/** `CashierDashboardController::profile()` — sengaja bukan shared `auth.user`. */
export interface CashierProfilePageProps extends SharedProps {
    user: AuthUser;
}

/** `CashierOrderCreateController::index()`. */
export interface CashierCreateOrderPageProps extends SharedProps {
    categories: Category[];
    per_page: number;
}

export interface ActiveOrderItem {
    name: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
}

/** Satu baris `CursorPaginator` pada halaman pesanan aktif. */
export interface ActiveOrderRow {
    /** Primary key internal untuk key/state React; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk link detail dan aksi kasir. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    payment_method: PaymentMethod | null;
    customer_name: string | null;
    table_number: string | null;
    created_at: ISODateString;
    itemsSummary: string;
    total_amount: number;
    paid_amount: number;
    remaining_amount: number;
    is_paid: boolean;
    phone: string | null;
    last_payment_date: ISODateString | null;
    payment_proof_url: string | null;
    rejection_note: string | null;
    qris_note: string | null;
    qris_status: QrisStatus | null;
    items: ActiveOrderItem[];
}

/**
 * Hitungan tab `ActiveOrderQuery::aggregateCounts()`.
 * `belum_bayar` adalah alias lama dari `unpaid` yang masih dipakai UI.
 */
export interface ActiveOrderCounts {
    all: number;
    pending: number;
    processing: number;
    unpaid: number;
    belum_bayar: number;
}

export interface CashierActiveOrdersPageProps extends SharedProps {
    orders: CursorPaginatedResponse<ActiveOrderRow>;
    counts: ActiveOrderCounts;
    filters: ActiveOrderFilters;
}

/** Satu baris `CashierOrderHistoryController::index()`. */
export interface OrderHistoryRow {
    /** Primary key internal untuk key tabel; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk link detail. */
    public_id: string;
    order_code: string;
    created_at: ISODateString;
    total_amount: number;
    payment_method: PaymentMethod | null;
    cashier_name: string | null;
    customer_name: string | null;
    status: OrderStatus;
}

/** `$request->only([...])` hanya mengirim key yang ada di query string. */
export interface OrderHistoryFilters {
    search?: string | null;
    date?: string | null;
    method?: string | null;
}

export interface CashierOrderHistoryPageProps extends SharedProps {
    orders: PaginatedResponse<OrderHistoryRow>;
    filters: OrderHistoryFilters;
}

export interface CashierOrderItem {
    id: number;
    name: string | null;
    unit_price: number;
    quantity: number;
    subtotal: number;
}

/**
 * `CashierOrderController::show()`.
 *
 * Kontrak mengikuti payload server: nomor telepon ada di `phone`. Halaman JSX
 * lama masih membaca `customer_phone`; perbedaan itu harus diselesaikan saat
 * konversi halaman, bukan ditambal di tipe kontrak.
 */
export interface CashierOrderDetail {
    /** Primary key internal untuk key/join React; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk aksi status/QRIS/WhatsApp. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    total_amount: number;
    customer_name: string | null;
    phone: string | null;
    payment_method: PaymentMethod | null;
    payment_proof_url: string | null;
    rejection_note: string | null;
    qris_note: string | null;
    qris_status: QrisStatus | null;
    created_at: ISODateString;
    cashier_name: string | null;
    table_number: string | null;
    items: CashierOrderItem[];
}

export interface CashierOrderShowPageProps extends SharedProps {
    order: CashierOrderDetail;
}

/** Filter piutang setelah validasi `CashierReceivableController`. */
export interface ReceivableFilters {
    search?: string | null;
    status?: 'unpaid' | 'paid' | null;
    order_from?: string | null;
    order_to?: string | null;
}

export interface CashierReceivablesPageProps extends SharedProps {
    orders: PaginatedResponse<Receivable>;
    filters: ReceivableFilters;
}

/** Halaman Tentang kasir hanya memakai shared `about`/`cafe`. */
export type CashierAboutPageProps = SharedProps;

/* ───────────────────────────── Customer ──────────────────────────── */

/** `CustomerMenuController::tablePayload()`; null bila belum scan QR. */
export interface CustomerIdentityPageProps extends SharedProps {
    table: CafeTableSummary | null;
}

export interface CustomerMenuPageProps extends SharedProps {
    categories: MenuCategorySummary[];
    menus: Menu[];
    filters: CustomerMenuFilters;
    pagination: CustomerMenuPagination;
    table: CafeTableSummary | null;
}

/** `customer.cart` tidak mengirim props halaman selain shared. */
export type CustomerCartPageProps = SharedProps;

export interface CustomerHistoryItem {
    name: string;
    quantity: number;
    subtotal: number;
}

/** Satu baris `CustomerOrderController::history()`. */
export interface CustomerHistoryRow {
    /** Primary key internal untuk key daftar; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) bila baris dipakai untuk navigasi status. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    total_amount: number;
    created_at: ISODateString;
    payment_method: PaymentMethod | null;
    customer_name: string | null;
    itemsSummary: string;
    items: CustomerHistoryItem[];
}

export interface CustomerHistoryPageProps extends SharedProps {
    orders: PaginatedResponse<CustomerHistoryRow>;
}

/**
 * `CustomerOrderController::status()` — hanya field ini yang dikirim.
 *
 * Halaman JSX lama juga membaca `order.itemsSummary`; field itu tidak ada di
 * payload server dan harus diselesaikan saat konversi halaman, bukan dengan
 * menambahkannya ke kontrak ini.
 */
export interface CustomerOrderStatusOrder {
    /** Primary key internal; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk navigasi pembayaran ulang. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    total_amount: number;
    payment_method: PaymentMethod | null;
    created_at: ISODateString;
}

export interface CustomerOrderStatusPageProps extends SharedProps {
    order: CustomerOrderStatusOrder;
}

export interface PaymentChooseOrder {
    /** Primary key internal; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk aksi pembayaran. */
    public_id: string;
    order_code: string;
    total_amount: number;
    customer_name: string | null;
}

export interface PaymentChooseItem {
    name: string;
    qty: number;
    subtotal: number;
}

/** `CustomerPaymentController::showChoose()`. */
export interface CustomerPaymentChoosePageProps extends SharedProps {
    order: PaymentChooseOrder;
    items: PaymentChooseItem[];
    table_number: string | null;
}

export interface QrisUploadOrder {
    /** Primary key internal; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk tautan pembayaran/status. */
    public_id: string;
    order_code: string;
    total_amount: number;
}

/** `CustomerPaymentController::showQrisUpload()`. */
export interface CustomerQrisUploadPageProps extends SharedProps {
    order: QrisUploadOrder;
    qrisImage: string;
    qrisName: string;
    totalAmount: number;
    rejectedMessage: string | null;
}

/** `CustomerPaymentController::orderData()`. */
export interface QrisStatusOrder {
    /** Primary key internal; bukan route param. */
    id: number;
    /** Route key publik (`ULID`) untuk upload ulang bukti. */
    public_id: string;
    order_code: string;
    status: OrderStatus;
    total_amount: number;
    payment_method: PaymentMethod | null;
    rejection_note: string | null;
}

export interface CustomerQrisStatusPageProps extends SharedProps {
    order: QrisStatusOrder;
}

/** Halaman Tentang pelanggan hanya memakai shared `about`/`cafe`. */
export type CustomerAboutPageProps = SharedProps;

/* ─────────────────────────── Auth & receipt ──────────────────────── */

/** `AuthController::showLogin()` tidak mengirim props halaman. */
export type AuthLoginPageProps = SharedProps;

export interface ReceiptPayment {
    amount: number;
    payment_date: ISODateString | null;
    payment_label: string | null;
}

export interface ReceiptOrderItem {
    name: string;
    unit_price: number;
    quantity: number;
    subtotal: number;
}

/** `ReceiptController::showByReceiptToken()`. */
export interface ReceiptOrder {
    /** Primary key internal; bukan route param (URL struk memakai token). */
    id: number;
    /** Route key publik (`ULID`) yang disertakan payload struk. */
    public_id: string;
    receipt_token: string;
    order_code: string;
    status: OrderStatus | null;
    status_label: string | null;
    payment_method: PaymentMethod | null;
    payment_label: string | null;
    total_amount: number;
    paid_amount: number;
    remaining_amount: number;
    subtotal: number;
    discount: number;
    customer_name: string | null;
    phone: string | null;
    created_at: ISODateString | null;
    cashier_name: string | null;
    table_number: string | null;
    items: ReceiptOrderItem[];
    payments: ReceiptPayment[];
}

export interface ReceiptPageProps extends SharedProps {
    order: ReceiptOrder;
    cafe: ReceiptCafeProfile;
    receiptUrl: string;
}
