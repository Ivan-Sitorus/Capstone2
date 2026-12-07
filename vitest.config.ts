import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

/**
 * Unit-test harness for the frontend (P8-08).
 *
 * The alias mirrors `tsconfig.json` and `vite.config.js` so tests import the
 * same modules as the application. jsdom is required by the React Testing
 * Library component tests; pure helpers run in the same environment for
 * simplicity. Legacy tests under `tests/Unit/Frontend` are ported to Vitest
 * but stay in place so the historical suite keeps running.
 */
export default defineConfig({
    plugins: [react()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'jsdom',
        setupFiles: ['./tests/js/setup.ts'],
        include: ['tests/js/**/*.test.{ts,tsx}', 'tests/Unit/Frontend/**/*.test.{ts,tsx}'],
        clearMocks: true,
        restoreMocks: true,
        coverage: {
            provider: 'v8',
            reporter: ['text', 'json-summary'],
            reportsDirectory: './.omo/evidence/A5a/coverage',
            include: ['resources/js/**/*.{ts,tsx}'],
            exclude: ['resources/js/types/**', 'resources/js/app.tsx', 'resources/js/types/ziggy*.d.ts'],
            // A5a/P11-05 frontend coverage gate. Percentages are lines; the
            // per-path thresholds match the plan targets for the design system
            // and the pure lib/store layers. Keep these below the measured
            // values so the suite fails only on real regressions.
            thresholds: {
                lines: 60,
                'resources/js/Components/ui/ds/**': { lines: 80 },
                'resources/js/lib/**': { lines: 90 },
                'resources/js/features/customer/store/**': { lines: 90 },
            },
        },
    },
});
