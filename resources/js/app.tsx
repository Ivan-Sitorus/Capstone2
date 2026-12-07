import './bootstrap';
import { createInertiaApp } from '@inertiajs/react';
import type { ResolvedComponent } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { route } from 'ziggy-js';
import { ORANGE } from '@/theme';
import AgentationToolbar from '@/Components/dev/AgentationToolbar';
import CashierLayout from '@/Layouts/CashierLayout';
import '../css/app.css';
import '../css/system/tokens.css';
import '../css/system/primitives.css';
import '../css/system/typography.css';
import '../css/system/customer.css';

interface PageModule {
    default: ResolvedComponent;
}

/** Layout persisten per area; layout milik halaman sendiri tidak ditimpa. */
type PageLayout = (page: ReactNode) => ReactNode;

// Membuat route() tersedia global (dipakai di komponen)
window.route = route;

const pages = import.meta.glob<PageModule>('./Pages/**/*.tsx');

// Area Customer sengaja dilewatkan karena halamannya masih inline CustomerLayout.
const areaLayouts: Record<string, PageLayout> = {
    Cashier: (page) => <CashierLayout fullscreen>{page}</CashierLayout>,
};

createInertiaApp({
    async resolve(name) {
        const importer = pages[`./Pages/${name}.tsx`];

        if (!importer) {
            throw new Error(`Halaman Inertia tidak ditemukan: ${name}`);
        }

        const module = await importer();
        const page = module.default;

        if (page.layout === undefined) {
            const area = name.split('/')[0];
            const layout = area === undefined ? undefined : areaLayouts[area];
            if (layout) page.layout = layout;
        }

        return page;
    },
    setup({ el, App, props }) {
        createRoot(el).render(
            <>
                <App {...props} />
                <AgentationToolbar />
            </>,
        );
    },
    progress: { color: ORANGE },
});
