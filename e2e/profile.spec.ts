import { test, expect } from './fixtures/auth';

test.describe('Profile Management', () => {
    test('profile page loads with user info', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');
        await expect(page).toHaveURL(/\/profile/);

        // Page heading
        await expect(page.getByRole('heading', { name: /profile/i }).first()).toBeVisible();

        // Profile Information section heading
        await expect(page.getByRole('heading', { name: 'Profile Information' })).toBeVisible();

        // Name and Email fields should be pre-filled with test user data
        const nameInput = page.getByLabel('Name');
        await expect(nameInput).toBeVisible();
        await expect(nameInput).toHaveValue('E2E Test User');

        const emailInput = page.getByLabel('Email');
        await expect(emailInput).toBeVisible();
        await expect(emailInput).toHaveValue('e2e@example.com');
    });

    test('shows Update Password section', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        await expect(page.getByRole('heading', { name: 'Update Password' })).toBeVisible();
        await expect(page.getByLabel('Current Password')).toBeVisible();
        await expect(page.getByLabel('New Password')).toBeVisible();
        await expect(page.getByLabel('Confirm Password')).toBeVisible();
    });

    test('shows Delete Account section', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        await expect(page.getByRole('heading', { name: 'Delete Account' })).toBeVisible();
        await expect(page.getByRole('button', { name: /delete account/i })).toBeVisible();
    });

    test('can update profile name', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        const nameInput = page.getByLabel('Name');
        await nameInput.clear();
        await nameInput.fill('E2E Updated Name');

        // Click Save in the Profile Information section
        const profileSection = page.locator('section', { has: page.getByRole('heading', { name: 'Profile Information' }) });
        await profileSection.getByRole('button', { name: /save/i }).click();

        // Should show success feedback (Saved.)
        await expect(profileSection.getByText(/saved/i)).toBeVisible({ timeout: 10_000 });

        // Restore original name for other tests
        await nameInput.clear();
        await nameInput.fill('E2E Test User');
        await profileSection.getByRole('button', { name: /save/i }).click();
        await expect(profileSection.getByText(/saved/i)).toBeVisible({ timeout: 10_000 });
    });

    test('shows validation error for empty name', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        const nameInput = page.getByLabel('Name');
        await nameInput.clear();

        // Bypass browser HTML5 validation so the request reaches Laravel
        await nameInput.evaluate((el) => el.removeAttribute('required'));

        const profileSection = page.locator('section', { has: page.getByRole('heading', { name: 'Profile Information' }) });
        await profileSection.getByRole('button', { name: /save/i }).click();

        // Should show a server-side validation error
        await expect(page.getByText('The name field is required.')).toBeVisible({ timeout: 10_000 });
    });

    test('shows validation error for invalid email', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        const emailInput = page.getByLabel('Email');
        await emailInput.clear();
        await emailInput.fill('not-an-email');

        // Bypass browser HTML5 type="email" validation
        await emailInput.evaluate((el) => el.setAttribute('type', 'text'));

        const profileSection = page.locator('section', { has: page.getByRole('heading', { name: 'Profile Information' }) });
        await profileSection.getByRole('button', { name: /save/i }).click();

        // Should show a server-side validation error
        await expect(page.getByText('The email field must be a valid email address.')).toBeVisible({ timeout: 10_000 });
    });

    test('rejects wrong current password when updating password', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        await page.getByLabel('Current Password').fill('WrongPassword123!');
        await page.getByLabel('New Password').fill('NewPassword456!');
        await page.getByLabel('Confirm Password').fill('NewPassword456!');

        const passwordSection = page.locator('section', { has: page.getByRole('heading', { name: 'Update Password' }) });
        await passwordSection.getByRole('button', { name: /save/i }).click();

        // Should show current password error
        await expect(page.getByText(/password.*incorrect|current password.*incorrect|doesn't match/i)).toBeVisible({ timeout: 10_000 });
    });

    test('delete account modal opens and can be cancelled', async ({ authenticatedPage: page }) => {
        await page.goto('/profile');

        await page.getByRole('button', { name: /delete account/i }).click();

        // Modal should appear
        await expect(page.getByText('Are you sure you want to delete your account?')).toBeVisible();
        await expect(page.getByPlaceholder('Password')).toBeVisible();

        // Cancel the modal
        await page.getByRole('button', { name: /cancel/i }).click();

        // Modal should close
        await expect(page.getByText('Are you sure you want to delete your account?')).not.toBeVisible();
    });
});
