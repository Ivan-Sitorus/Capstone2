/**
 * Kontrak props yang dibagikan `HandleInertiaRequests::share()`.
 *
 * Sumber kebenaran: `app/Http/Middleware/HandleInertiaRequests.php`. Nilai
 * tanggal selalu string ISO dari serialisasi Carbon; uang selalu integer
 * rupiah, bukan float.
 */

/** Role pengguna, sama dengan `App\Enums\UserRole`. */
export type UserRole = 'admin' | 'cashier' | 'customer';

/** User yang dikirim pada `auth.user`; null berarti tamu. */
export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    /** ISO-8601 dari `$user->created_at`. */
    created_at: string;
}

/**
 * Flash session yang memang dibagikan middleware.
 *
 * Hanya empat key ini yang ada di `share()`. Key flash lain yang ditulis
 * controller (mis. `order_code`) tidak ikut dibagikan sampai middleware
 * diperluas; jangan menambahkannya di sini sebelum backend berubah.
 */
export interface Flash {
    success: string | null;
    error: string | null;
    /**
     * Route-safe order identifier dari flash kasir. Berisi `public_id`
     * (`getRouteKey()`), bukan primary key numerik; jangan diubah ke number.
     */
    order_id: string | null;
    order_total: number | null;
}

/** Profil kafe dari `CafeProfileService::profile()`. */
export interface CafeProfile {
    name: string;
    logo_path: string | null;
    logo_url: string | null;
    hero_path: string | null;
    hero_url: string | null;
    address: string;
    phone: string;
    instagram: string;
    whatsapp: string;
    /** Nomor siap pakai untuk URL `wa.me` (digit internasional). */
    whatsapp_number: string;
    email: string;
}

/** Profil kafe yang diperkaya field khusus struk. */
export interface ReceiptCafeProfile extends CafeProfile {
    receipt_title: string;
    receipt_header: string;
}

/** Satu baris kontak pada halaman Tentang. */
export interface AboutContact {
    label: string;
    value: string;
    href: string | null;
}

/** Konten halaman Tentang dari `AboutService::content()`. */
export interface AboutContent {
    description: string;
    app_name: string;
    version: string;
    developer: string;
    contacts: AboutContact[];
}

/** Batas input dari `config/limits.php` yang dibagikan ke UI. */
export interface Limits {
    customer_max_item_quantity: number;
}

/**
 * Identitas pelanggan dari sesi Laravel, dibagikan hanya pada halaman
 * `customer.*` (tidak pernah pada struk publik).
 */
export interface CustomerIdentity {
    name: string | null;
    phone: string | null;
    has_discount_access: boolean;
    has_identity: boolean;
    table_code: string | null;
    table_number: string | number | null;
}

/** Semua props Inertia yang dibagikan pada setiap halaman. */
export type SharedProps = {
    auth: {
        user: AuthUser | null;
    };
    flash: Flash;
    cafe: CafeProfile;
    about: AboutContent;
    limits: Limits;
    pendingOrderCount: number;
    /** Hanya ada pada halaman pelanggan; key dapat absen di halaman lain. */
    customer?: CustomerIdentity | null;
};

/**
 * 13 capability registry P0-03 / `App\Enums\Capability`.
 *
 * Urutan dan nilai harus sama dengan enum backend. Config profil tetap
 * string-keyed, tetapi frontend dapat memakai union ini untuk lookup aman.
 */
export const CAPABILITIES = [
    'customer_web',
    'customer_api',
    'receipt',
    'qris_proof',
    'image_upload',
    'exports',
    'datamining_run',
    'datamining_snapshot',
    'filament',
    'queue',
    'scheduler',
    'auth',
    'admin_lite',
] as const;

export type Capability = (typeof CAPABILITIES)[number];

/** Profil deployment yang dikenal `config/profiles.php`. */
export type DeploymentProfile = 'vps' | 'vercel' | 'android';

/** Matriks lengkap 13 capability untuk satu profil. */
export type ProfileCapabilities = Record<Capability, boolean>;

export interface DeploymentProfileConfig {
    capabilities: ProfileCapabilities;
}

/**
 * Bentuk `config/profiles.php`. `active` dapat null saat env belum di-resolve
 * (di production boot akan gagal lebih awal, jadi UI tidak boleh menganggap
 * null sebagai profil yang valid).
 */
export interface DeploymentProfilesConfig {
    active: DeploymentProfile | null;
    profiles: Record<DeploymentProfile, DeploymentProfileConfig>;
}

/**
 * Enam kill switch allowlist P0-03 / `App\Support\Feature`.
 * Flag di luar daftar ini selalu false di backend.
 */
export const FEATURE_FLAGS = [
    'customer_web',
    'customer_api',
    'qris_proof',
    'receipt_whatsapp',
    'datamining',
    'exports',
] as const;

export type FeatureFlag = (typeof FEATURE_FLAGS)[number];

/** Nilai efektif (capability DAN kill switch) untuk seluruh flag allowlist. */
export type FeatureFlagMap = Record<FeatureFlag, boolean>;
