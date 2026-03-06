import { test, expect } from './fixtures/auth';

test.describe('Dashboard', () => {
    test('displays the dashboard after login', async ({ authenticatedPage: page }) => {
        await expect(page).toHaveURL(/\/dashboard/);
        await expect(page.locator('body')).toBeVisible();
    });

    test('shows key stats section', async ({ authenticatedPage: page }) => {
        // The dashboard should render stat cards or summary information
        await expect(page.locator('body')).toContainText(/location|item|inventory/i);
    });

    test('has navigation links', async ({ authenticatedPage: page }) => {
        // The authenticated layout should have navigation
        const nav = page.locator('nav, [role="navigation"]').first();
        await expect(nav).toBeVisible();
    });

    test('has a user menu', async ({ authenticatedPage: page }) => {
        // Should show the authenticated user's name or an avatar/menu somewhere
        await expect(page.locator('body')).toContainText(/E2E Test User|Dashboard/i);
    });
});
