/**
 * Augmentasi tipe Inertia 3.
 *
 * Inertia 3 membaca shared props dari `InertiaConfig.sharedPageProps`
 * (`@inertiajs/core/types/types.d.ts`), bukan dari namespace global. Deklarasi
 * modul di bawah membuat `usePage().props` mengenali seluruh shared props.
 *
 * `PageProps` global disediakan sebagai alias eksplisit untuk kode halaman
 * yang belum meng-import `SharedProps`; `errors` adalah tambahan standar
 * Inertia di luar payload `HandleInertiaRequests`.
 */

import type { SharedProps } from './shared';

declare module '@inertiajs/core' {
    interface InertiaConfig {
        sharedPageProps: SharedProps;
    }
}

declare global {
    type PageProps = SharedProps & {
        errors: Record<string, string>;
    };
}

export {};
