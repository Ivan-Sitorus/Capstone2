import fs from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { test, expect } from '@playwright/test';

/**
 * P8-12 CSS budget gate (plan §11.6).
 *
 * Measured from the Vite build manifest, not from source files: this is the
 * CSS the browser actually downloads. The plan budgets non-Filament CSS only,
 * so `resources/css/filament/admin/theme.css` is reported for information but
 * excluded from both the total and per-route assertions.
 */
const BUILD_DIR = path.resolve(process.cwd(), 'public', 'build');
const MANIFEST_PATH = path.join(BUILD_DIR, 'manifest.json');
const FILAMENT_THEME_ENTRY = 'resources/css/filament/admin/theme.css';
const GZIP_LEVEL = 6;

const TOTAL_BUDGET_BYTES = 120 * 1024;
const ROUTE_BUDGET_BYTES = 60 * 1024;

interface ManifestChunk {
    file: string;
    css?: string[];
    imports?: string[];
    dynamicImports?: string[];
    isEntry?: boolean;
    src?: string;
}

type Manifest = Record<string, ManifestChunk>;

const ROUTES: ReadonlyArray<{ route: string; entry: string | null }> = [
    { route: '/kasir/login', entry: 'resources/js/Pages/Auth/Login.tsx' },
    { route: '/kasir/dashboard', entry: 'resources/js/Pages/Cashier/Dashboard.tsx' },
    { route: '/kasir/pesanan-baru', entry: 'resources/js/Pages/Cashier/CreateOrder.tsx' },
    { route: '/pelanggan?meja=MEJA0001', entry: 'resources/js/Pages/Customer/Identity.tsx' },
    { route: '/pelanggan/menu', entry: 'resources/js/Pages/Customer/Menu/Index.tsx' },
    { route: '/pelanggan/keranjang', entry: 'resources/js/Pages/Customer/Cart/Index.tsx' },
    { route: '/struk-pesanan/<token>', entry: 'resources/js/Pages/Receipt/Show.tsx' },
    // Filament admin login is intentionally outside the non-Filament budget.
    { route: '/admin/login', entry: null },
];

function readManifest(): Manifest {
    expect(
        fs.existsSync(MANIFEST_PATH),
        `Vite manifest not found at ${MANIFEST_PATH}. Run \`npm run build\` first.`,
    ).toBe(true);

    return JSON.parse(fs.readFileSync(MANIFEST_PATH, 'utf8')) as Manifest;
}

function gzipBytes(cssFile: string): number {
    const absolute = path.join(BUILD_DIR, cssFile);

    expect(fs.existsSync(absolute), `built CSS file missing: ${absolute}`).toBe(true);

    return gzipSync(fs.readFileSync(absolute), { level: GZIP_LEVEL }).byteLength;
}

/**
 * A Vite CSS entry (`isEntry`) points at the stylesheet through `file`
 * instead of a `css` array; JS chunks use `css`.
 */
function chunkCssFiles(chunk: ManifestChunk): string[] {
    const files = [...(chunk.css ?? [])];

    if (chunk.file.endsWith('.css')) files.push(chunk.file);

    return files;
}

function filamentCssFiles(manifest: Manifest): Set<string> {
    const files = new Set<string>(chunkCssFiles(manifest[FILAMENT_THEME_ENTRY] ?? { file: '' }));

    for (const [key, chunk] of Object.entries(manifest)) {
        if (key.startsWith('resources/css/filament/')) {
            for (const file of chunkCssFiles(chunk)) files.add(file);
        }
    }

    files.delete('');

    return files;
}

function collectRouteCss(manifest: Manifest, entry: string, excluded: Set<string>): string[] {
    const collected = new Set<string>();
    const visited = new Set<string>();

    const visit = (key: string): void => {
        if (visited.has(key)) return;

        visited.add(key);

        const chunk = manifest[key];

        if (!chunk) return;

        for (const css of chunkCssFiles(chunk)) {
            if (!excluded.has(css)) collected.add(css);
        }

        // Only static imports load with the route. Dynamic imports are other
        // routes and must not inflate this route's budget.
        for (const imported of chunk.imports ?? []) visit(imported);
    };

    visit(entry);

    return [...collected].sort();
}

function allNonFilamentCss(manifest: Manifest, excluded: Set<string>): string[] {
    const collected = new Set<string>();

    for (const [key, chunk] of Object.entries(manifest)) {
        if (key.startsWith('resources/css/filament/')) continue;

        for (const css of chunkCssFiles(chunk)) {
            if (!excluded.has(css)) collected.add(css);
        }
    }

    return [...collected].sort();
}

test.describe('P8-12 CSS budget', () => {
    test.beforeEach(async ({ browserName }) => {
        test.skip(browserName !== 'chromium', 'Static CSS budget runs once in the Chromium lane.');
    });

    test('non-Filament CSS stays within 120 KB gzip total and 60 KB gzip per route', async ({}, testInfo) => {
        const manifest = readManifest();
        const excluded = filamentCssFiles(manifest);

        const totalFiles = allNonFilamentCss(manifest, excluded);
        const totalBytes = totalFiles.reduce((sum, file) => sum + gzipBytes(file), 0);

        const routeResults = ROUTES.map(({ route, entry }) => {
            if (entry === null) {
                return { route, files: [] as string[], bytes: 0, excluded: true };
            }

            expect(manifest[entry], `manifest entry missing for ${route}: ${entry}`).toBeTruthy();

            const files = collectRouteCss(manifest, entry, excluded);
            const bytes = files.reduce((sum, file) => sum + gzipBytes(file), 0);

            return { route, files, bytes, excluded: false };
        });

        const filamentFiles = [...excluded].sort();
        const filamentBytes = filamentFiles.reduce((sum, file) => sum + gzipBytes(file), 0);

        console.log(
            `[css-budget] total non-Filament: ${totalBytes} B gzip ` +
                `(${(totalBytes / 1024).toFixed(2)} KB / ${TOTAL_BUDGET_BYTES} B budget) ` +
                `from ${totalFiles.join(', ') || 'shared CSS'}`,
        );

        for (const result of routeResults) {
            console.log(
                `[css-budget] ${result.route}: ${result.bytes} B gzip ` +
                    `(${(result.bytes / 1024).toFixed(2)} KB / ${ROUTE_BUDGET_BYTES} B budget)` +
                    (result.excluded ? ' [Filament theme excluded from non-Filament budget]' : '') +
                    ` [${result.files.join(', ') || 'shared CSS only'}]`,
            );
        }

        console.log(
            `[css-budget] Filament theme (excluded by plan §11.6): ${filamentBytes} B gzip ` +
                `(${(filamentBytes / 1024).toFixed(2)} KB) [${filamentFiles.join(', ') || 'none'}]`,
        );

        testInfo.annotations.push({
            type: 'css-budget',
            description:
                `total=${totalBytes} B gzip; max-route=` +
                `${Math.max(...routeResults.map((result) => result.bytes))} B gzip; ` +
                `budgets=${TOTAL_BUDGET_BYTES}/${ROUTE_BUDGET_BYTES} B gzip; ` +
                `filament-excluded=${filamentBytes} B gzip`,
        });

        expect(
            totalBytes,
            `total non-Filament CSS ${totalBytes} B gzip exceeds ${TOTAL_BUDGET_BYTES} B (120 KB)`,
        ).toBeLessThanOrEqual(TOTAL_BUDGET_BYTES);

        for (const result of routeResults) {
            if (result.excluded) continue;

            expect(
                result.bytes,
                `${result.route} CSS ${result.bytes} B gzip exceeds ${ROUTE_BUDGET_BYTES} B (60 KB)`,
            ).toBeLessThanOrEqual(ROUTE_BUDGET_BYTES);
        }
    });
});
