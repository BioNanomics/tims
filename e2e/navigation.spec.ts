import { test, expect } from './fixtures/auth';

test.describe('Navigation', () => {
    test('unauthenticated user is redirected to login', async ({ page }) => {
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login/);
    });

    test('unauthenticated user cannot access locations', async ({ page }) => {
        await page.goto('/locations');
        await expect(page).toHaveURL(/\/login/);
    });

    test('unauthenticated user cannot access profile', async ({ page }) => {
        await page.goto('/profile');
        await expect(page).toHaveURL(/\/login/);
    });

    test('authenticated user can navigate to locations page', async ({ authenticatedPage: page }) => {
        // Navigate to locations — may be in sidebar, nav, or dashboard
        const locationsLink = page.getByRole('link', { name: /location/i }).first();
        if (await locationsLink.isVisible()) {
            await locationsLink.click();
        } else {
            await page.goto('/locations');
        }
        await expect(page).toHaveURL(/\/locations/);
    });

    test('authenticated user can navigate to profile page', async ({ authenticatedPage: page }) => {
        // Profile is in the user dropdown menu in the nav
        const nav = page.locator('nav');
        await nav.getByRole('button', { name: /E2E Test User/i }).click();

        await page.getByRole('link', { name: /profile/i }).click();
        await expect(page).toHaveURL(/\/profile/);
    });

    test('profile page shows update forms', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        // The profile page should have name and email fields
        await expect(page.getByLabel('Name')).toBeVisible();
        await expect(page.getByLabel('Email')).toBeVisible();
    });
});
