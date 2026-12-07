import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

// Vitest does not expose globals, so React Testing Library cannot register its
// automatic cleanup hook by itself. Clean the DOM after every test explicitly.
afterEach(() => {
    cleanup();
});
