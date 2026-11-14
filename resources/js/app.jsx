import './bootstrap';
import { createInertiaApp } from '@inertiajs/react';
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

// Membuat route() tersedia global (dipakai di komponen)
window.route = (name, params, absolute) => route(name, params, absolute);

const pages = import.meta.glob('./Pages/**/*.jsx');

// Layout persisten per area; layout milik halaman sendiri tidak ditimpa.
// Area Customer sengaja dilewatkan karena halamannya masih inline CustomerLayout.
const areaLayouts = {
    Cashier: (page) => <CashierLayout fullscreen>{page}</CashierLayout>,
};

createInertiaApp({
    async resolve(name) {
        const module = await pages[`./Pages/${name}.jsx`]();
        const page = module.default;

        if (page.layout === undefined) {
            const layout = areaLayouts[name.split('/')[0]];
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
