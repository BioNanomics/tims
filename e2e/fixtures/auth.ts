import { test as base, type Page } from '@playwright/test';

export type { Page };

/**
 * Credentials used by the global setup to seed a test user.
 * Keep in sync with e2e/global.setup.ts.
 */
export const TEST_USER = {
    name: 'E2E Test User',
    email: 'e2e@example.com',
    password: 'Password123!',
};

/** Extended fixtures that add an `authenticatedPage` already logged in. */
export const test = base.extend<{ authenticatedPage: Page }>({
    authenticatedPage: async ({ page }, use) => {
        await page.goto('/login');
        await page.getByLabel('Email').fill(TEST_USER.email);
        await page.getByLabel('Password').fill(TEST_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();
        // After login, the app may redirect to /dashboard or /verify-email
        await page.waitForURL(/\/(dashboard|verify-email)/);
        // If we landed on verify-email, navigate to dashboard directly
        if (page.url().includes('/verify-email')) {
            await page.goto('/dashboard');
        }
        await page.waitForURL('**/dashboard');
        await use(page);
    },
});

export { expect } from '@playwright/test';
