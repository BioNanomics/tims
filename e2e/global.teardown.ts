import { type FullConfig } from '@playwright/test';

/**
 * Global teardown — runs once after all tests.
 *
 * Placeholder for any cleanup you may need (e.g. wiping the test DB,
 * removing uploaded files, etc.). Currently a no-op because the test DB
 * is disposable.
 */
export default async function globalTeardown(_config: FullConfig) {
    console.log('[e2e] Teardown complete.');
}
