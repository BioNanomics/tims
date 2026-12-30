import { test, expect } from '@playwright/test';
import { TEST_USER } from './fixtures/auth';

test.describe('Authentication', () => {
    test.describe('Login', () => {
        test('shows the login form', async ({ page }) => {
            await page.goto('/login');

            await expect(page.getByLabel('Email')).toBeVisible();
            await expect(page.getByLabel('Password')).toBeVisible();
            await expect(page.getByRole('button', { name: /log in/i })).toBeVisible();
        });

        test('logs in with valid credentials and redirects past login', async ({ page }) => {
            await page.goto('/login');

            await page.getByLabel('Email').fill(TEST_USER.email);
            await page.getByLabel('Password').fill(TEST_USER.password);
            await page.getByRole('button', { name: /log in/i }).click();

            // After login, app redirects to dashboard or verify-email
            await expect(page).toHaveURL(/\/(dashboard|verify-email)/);
        });

        test('shows validation error with invalid credentials', async ({ page }) => {
            await page.goto('/login');

            await page.getByLabel('Email').fill('wrong@example.com');
            await page.getByLabel('Password').fill('WrongPassword!');
            await page.getByRole('button', { name: /log in/i }).click();

            // Should stay on login and show an error
            await expect(page).toHaveURL(/\/login/);
            await expect(page.locator('text=These credentials do not match')).toBeVisible();
        });

        test('shows validation error when fields are empty', async ({ page }) => {
            await page.goto('/login');
            await page.getByRole('button', { name: /log in/i }).click();

            // HTML5 validation or Laravel validation should prevent submission
            await expect(page).toHaveURL(/\/login/);
        });

        test('has a link to forgot password', async ({ page }) => {
            await page.goto('/login');

            const forgotLink = page.getByRole('link', { name: /forgot your password/i });
            await expect(forgotLink).toBeVisible();
        });

        test('has no way to sign up', async ({ page }) => {
            await page.goto('/login');

            await expect(page.getByRole('button', { name: /log in/i })).toBeVisible();
            await expect(page.getByRole('link', { name: /create account|register|sign up/i })).toHaveCount(0);
        });

        test('is where the home page leads', async ({ page }) => {
            await page.goto('/');

            await expect(page).toHaveURL(/\/login/);
        });
    });

    // Signing up through a join link is covered in join-links.spec.ts.
    test.describe('Registration', () => {
        test('is invite-only', async ({ page }) => {
            await page.goto('/register');

            await expect(page.getByRole('heading', { name: 'TIMS is invite-only' })).toBeVisible();
            await expect(page.getByLabel('Email')).toHaveCount(0);

            await page.getByRole('link', { name: 'Log in' }).click();
            await expect(page).toHaveURL(/\/login/);
        });

        test('says when an invitation link no longer works', async ({ page }) => {
            await page.goto('/register?member_invitation=not-a-real-token');

            await expect(page.getByRole('alert')).toContainText('invalid, has expired or was already used');
        });
    });

    test.describe('Logout', () => {
        test('logs out and redirects to login', async ({ page }) => {
            // First log in
            await page.goto('/login');
            await page.getByLabel('Email').fill(TEST_USER.email);
            await page.getByLabel('Password').fill(TEST_USER.password);
            await page.getByRole('button', { name: /log in/i }).click();
            await page.waitForURL(/\/(dashboard|verify-email)/);

            // If on verify-email, navigate to dashboard
            if (page.url().includes('/verify-email')) {
                await page.goto('/dashboard');
            }

            // Open the user dropdown menu (button with the user's name in the nav)
            const nav = page.locator('nav');
            await nav.getByRole('button', { name: TEST_USER.name }).click();

            // Click the "Log Out" button in the dropdown
            await page.getByRole('button', { name: /log out/i }).click();

            await expect(page).toHaveURL(/\/login/);
        });
    });

    test.describe('Forgot Password', () => {
        test('shows the forgot password form', async ({ page }) => {
            await page.goto('/forgot-password');

            await expect(page.getByLabel('Email')).toBeVisible();
            await expect(page.getByRole('button', { name: /email password reset link/i })).toBeVisible();
        });

        test('submits with a valid email and shows status', async ({ page }) => {
            await page.goto('/forgot-password');

            await page.getByLabel('Email').fill(TEST_USER.email);
            await page.getByRole('button', { name: /email password reset link/i }).click();

            // Should show a success or status message (mail driver is log, so no actual email)
            await expect(page.locator('text=We have emailed').or(page.locator('[class*="status"]'))).toBeVisible({
                timeout: 10_000,
            });
        });
    });
});
