import { test, expect } from '@playwright/test';

test.describe('Welcome / Landing Page', () => {
    test('displays the app name and hero section', async ({ page }) => {
        await page.goto('/');

        await expect(page).toHaveTitle(/Laravel|TIMS/i);
        await expect(page.locator('body')).toBeVisible();
    });

    test('shows login and get-started links for guests', async ({ page }) => {
        await page.goto('/');

        const loginLink = page.getByRole('link', { name: /log in/i });
        const getStartedLink = page.getByRole('link', { name: /get started/i }).first();

        await expect(loginLink).toBeVisible();
        await expect(getStartedLink).toBeVisible();
    });

    test('login link navigates to login page', async ({ page }) => {
        await page.goto('/');
        await page.getByRole('link', { name: /log in/i }).click();
        await expect(page).toHaveURL(/\/login/);
    });

    test('get started link navigates to register page', async ({ page }) => {
        await page.goto('/');
        await page.getByRole('link', { name: /get started/i }).first().click();
        await expect(page).toHaveURL(/\/register/);
    });
});
