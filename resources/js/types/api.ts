/**
 * Kontrak response JSON controller dan paginator Laravel.
 *
 * Semua payload eksternal (axios `response.data`, error response) harus
 * diperlakukan sebagai `unknown` di boundary lalu divalidasi/dipersempit ke
 * tipe di file ini. Tipe di sini sengaja tidak memakai `any`.
 */

import type { ISODateString, Menu, OrderStatus, PaymentMethod } from './models';

/** Nilai error validasi Laravel: string tunggal atau daftar pesan. */
export type ValidationErrorValue = string | string[];

/** Peta `errors` pada response 422 Laravel. */
export type ValidationErrors = Record<string, ValidationErrorValue>;

/** Bentuk minimum error API biasa (`{ message: "..." }`). */
export interface ApiError {
    message: string;
    errors?: ValidationErrors;
}

/**
 * Error response Laravel saat APP_DEBUG aktif. `trace` sengaja `unknown[]`
 * karena isinya detail internal yang tidak boleh diasumsikan klien.
 */
export interface ApiErrorResponse extends ApiError {
    exception?: string;
    file?: string;
    line?: number;
    trace?: unknown[];
}

/** Response sukses generik untuk aksi yang hanya mengembalikan pesan. */
export interface ActionMessageResponse {
    message: string;
}

/** `PlaceCustomerOrderAction::handle()` — HTTP 201. */
export interface OrderStoreResponse {
    /**
     * Primary key internal untuk key/join React. Jangan dipakai membangun URL;
     * route pesanan memakai `public_id` sebagai route key.
     */
    id?: number;
    /** Route key publik (`ULID`) untuk halaman pembayaran/status. */
    public_id?: string;
    /**
     * Alias lama yang dipertahankan backend untuk klien checkout. Nilainya
     * `public_id` (route-safe), bukan primary key numerik.
     */
    order_id: string;
    order_code: string;
    total_amount: number;
}

/** `ChooseCashAction::handle()`. */
export interface ChooseCashResponse {
    message: string;
    order_code: string;
}

/** `ChooseQrisAction::handle()`. */
export interface ChooseQrisResponse {
    qris_image: string;
    qris_name: string;
    total_amount: number;
}

/** `UploadQrisProofAction::handle()` untuk unggahan sukses/konflik. */
export interface QrisProofResponse {
    message: string;
    order_code: string;
}

/** `CashierReceivableController::recordPayment()` response JSON sukses. */
export interface PaymentResponse {
    message: string;
    payment_id: number;
    paid_amount: number;
    remaining_amount: number;
    is_paid: boolean;
}

/** `CashierOrderController::whatsappLink()`. */
export interface WhatsAppLinkResponse {
    wa_link: string;
}

/** `CashierPendingCountController`. */
export interface PendingOrderCountResponse {
    count: number;
}

/** Semua varian response pembayaran/aksi pesanan yang dipakai frontend. */
export type PaymentActionResponse =
    ChooseCashResponse | ChooseQrisResponse | QrisProofResponse | PaymentResponse | ActionMessageResponse;

/** Satu link paginator offset Laravel. */
export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

/** Payload `LengthAwarePaginator` (paginate) yang dikirim Inertia. */
export interface PaginatedResponse<T> {
    current_page: number;
    data: T[];
    first_page_url: string | null;
    from: number | null;
    last_page: number;
    last_page_url: string | null;
    links: PaginationLink[];
    next_page_url: string | null;
    path: string;
    per_page: number;
    prev_page_url: string | null;
    to: number | null;
    total: number;
}

/** Payload `CursorPaginator` (cursorPaginate) yang dikirim Inertia. */
export interface CursorPaginatedResponse<T> {
    data: T[];
    path: string;
    per_page: number;
    next_cursor: string | null;
    next_page_url: string | null;
    prev_cursor: string | null;
    prev_page_url: string | null;
}

/** Metode yang diterima filter pesanan aktif (`in:cash,qris,pay_later`). */
export type ActiveOrderMethod = 'cash' | 'qris' | 'pay_later';

/** Tab status yang diterima filter pesanan aktif. */
export type ActiveOrderStatus = 'pending' | 'processing' | 'unpaid';

/** Filter daftar aktif kasir setelah normalisasi server. */
export interface ActiveOrderFilters {
    search: string | null;
    date: string | null;
    method: ActiveOrderMethod | null;
    status: ActiveOrderStatus | null;
}

/**
 * Response status pesanan pelanggan yang tidak memakai envelope.
 *
 * `CustomerOrderController::status()` mengembalikan objek order langsung di
 * props, bukan response API; alias ini dipakai untuk dokumentasi bentuk yang
 * sama pada endpoint terkait.
 */
export interface OrderStatusPayload {
    id: number;
    public_id: string;
    order_code: string;
    status: OrderStatus;
    total_amount: number;
    payment_method: PaymentMethod | null;
    created_at: ISODateString;
}

/** Filter aktif endpoint data menu pelanggan. */
export interface CustomerMenuFilters {
    category: number | null;
    search: string;
}

/** Batas halaman hasil `CustomerMenuCatalog::paginateMenus()`. */
export interface CustomerMenuPagination {
    page: number;
    per_page: number;
    total: number;
    has_more: boolean;
}

/** Response `GET /pelanggan/menu/data` (`customer.menu.data`). */
export interface CustomerMenuDataResponse {
    menus: Menu[];
    filters: CustomerMenuFilters;
    pagination: CustomerMenuPagination;
}

/** Response `GET /pelanggan/menu/snapshot` (`customer.menu.snapshot`). */
export interface CustomerMenuSnapshotResponse {
    menus: Menu[];
}
