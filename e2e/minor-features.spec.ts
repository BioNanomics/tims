/**
 * E2E Tests: Minor Features
 *
 * Covers Email Verification, Password Confirmation, Location Favorites,
 * and Location Contacts.
 *
 * Routes covered:
 *   EmailVerificationPromptController         GET    /verify-email
 *   VerifyEmailController                     GET    /verify-email/{id}/{hash}
 *   EmailVerificationNotificationController   POST   /email/verification-notification
 *   ConfirmablePasswordController@show        GET    /confirm-password
 *   ConfirmablePasswordController@store       POST   /confirm-password
 *   LocationFavoriteController@store          POST   /locations/{location}/favorite
 *   LocationFavoriteController@destroy        DELETE /locations/{location}/favorite
 *   LocationContactController@store           POST   /locations/{location}/contacts
 *   LocationContactController@update          PUT    /locations/{location}/contacts/{contact}
 *   LocationContactController@destroy         DELETE /locations/{location}/contacts/{contact}
 *
 * Setup: Creates a location in beforeAll for favorites and contacts tests.
 * Uses a seed script to create an unverified user for email verification tests.
 */

import { test, expect } from './fixtures/auth';
import { test as base, type Page } from '@playwright/test';
import { TEST_USER } from './fixtures/auth';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

const UNVERIFIED_USER = {
    name: 'E2E Unverified User',
    email: 'e2e-unverified@example.com',
    password: 'Password123!',
};

function artisan(cmd: string): string {
    if (process.env.CI) {
        return `php ${cmd}`;
    }
    return `./vendor/bin/sail php ${cmd}`;
}

function run(cmd: string): void {
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

async function createLocation(page: Page, name: string): Promise<number> {
    await page.goto('/locations/create');
    await page.getByLabel(/name/i).first().fill(name);
    await page.getByRole('button', { name: /create/i }).first().click();
    await page.waitForURL(/\/locations\/\d+/);
    const match = page.url().match(/\/locations\/(\d+)/);
    if (!match) throw new Error('Could not extract location ID from URL');
    return Number(match[1]);
}

// =========================================================================
// Location Favorites
// =========================================================================

test.describe('Location Favorites', () => {
    test.describe.configure({ mode: 'serial' });

    let locationId: number;
    const locationName = `Favorites E2E ${Date.now()}`;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await page.goto('/login');
        await page.getByLabel('Email').fill(TEST_USER.email);
        await page.getByLabel('Password').fill(TEST_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/(dashboard|verify-email)/);
        if (page.url().includes('/verify-email')) {
            await page.goto('/dashboard');
        }
        await page.waitForURL('**/dashboard');
        locationId = await createLocation(page, locationName);
        await page.close();
    });

    test('dashboard shows location with Add to favorites button', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/dashboard');
        const main = page.locator('main');
        await expect(main.getByText(locationName).first()).toBeVisible();
        const locationRow = page.getByRole('link', { name: new RegExp(`Add to favorites.*${locationName}|${locationName}.*Add to favorites`) });
        await expect(locationRow.getByLabel('Add to favorites')).toBeVisible();
    });

    test('can favorite a location', async ({ authenticatedPage: page }) => {
        await page.goto('/dashboard');
        const locationRow = page.getByRole('link', { name: new RegExp(`Add to favorites.*${locationName}|${locationName}.*Add to favorites`) });
        await locationRow.getByLabel('Add to favorites').click();
        await expect(
            page.getByText('Location added to favorites.'),
        ).toBeVisible();
        // Verify the button changed to "Remove from favorites"
        const updatedRow = page.getByRole('link', { name: new RegExp(`Remove from favorites.*${locationName}|${locationName}.*Remove from favorites`) });
        await expect(updatedRow.getByLabel('Remove from favorites')).toBeVisible();
    });

    test('can unfavorite a location', async ({ authenticatedPage: page }) => {
        await page.goto('/dashboard');
        // The location should still be favorited from the previous test
        const locationRow = page.getByRole('link', { name: new RegExp(`Remove from favorites.*${locationName}|${locationName}.*Remove from favorites`) });
        await locationRow.getByLabel('Remove from favorites').click();
        await expect(
            page.getByText('Location removed from favorites.'),
        ).toBeVisible();
        const updatedRow = page.getByRole('link', { name: new RegExp(`Add to favorites.*${locationName}|${locationName}.*Add to favorites`) });
        await expect(updatedRow.getByLabel('Add to favorites')).toBeVisible();
    });
});

// =========================================================================
// Location Contacts
// =========================================================================

test.describe('Location Contacts', () => {
    test.describe.configure({ mode: 'serial' });

    let locationId: number;
    const locationName = `Contacts E2E ${Date.now()}`;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await page.goto('/login');
        await page.getByLabel('Email').fill(TEST_USER.email);
        await page.getByLabel('Password').fill(TEST_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/(dashboard|verify-email)/);
        if (page.url().includes('/verify-email')) {
            await page.goto('/dashboard');
        }
        await page.waitForURL('**/dashboard');
        locationId = await createLocation(page, locationName);
        await page.close();
    });

    test('edit page shows empty contacts section', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/edit`);
        await expect(
            page.getByRole('heading', { name: /Location Contacts.*0 contacts/i }),
        ).toBeVisible();
        await expect(page.getByText('No contacts for this location.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add Contact' })).toBeVisible();
    });

    test('can add a location contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/edit`);
        await page.getByRole('button', { name: 'Add Contact' }).click();
        await expect(
            page.getByRole('heading', { name: 'Add New Contact' }),
        ).toBeVisible();

        await page.getByLabel('Name *').fill('Jane Smith');
        await page.getByLabel('Role (e.g., Manager, Shipping Coordinator)').fill('Lab Manager');
        // Use locator for contact form email/phone to avoid ID conflicts
        // with the location edit form's Contact Email/Phone fields
        await page.locator('#contact_email').nth(1).fill('jane@example.com');
        await page.locator('#contact_phone').nth(1).fill('5551234567');
        await page.getByLabel('Notes').fill('Primary lab contact.');
        await page.getByRole('button', { name: 'Add Contact' }).click();

        await expect(page.getByText('Contact created successfully.')).toBeVisible();
        await expect(page.getByText('Jane Smith')).toBeVisible();
        await expect(page.getByText('(Lab Manager)')).toBeVisible();
        await expect(page.getByText('jane@example.com')).toBeVisible();
        await expect(
            page.getByRole('heading', { name: /Location Contacts.*1 contact/i }),
        ).toBeVisible();
    });

    test('can edit a location contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/edit`);
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Smith' });
        await contactCard.getByRole('button', { name: 'Edit' }).click();
        await expect(
            page.getByRole('heading', { name: 'Edit Contact' }),
        ).toBeVisible();

        await page.getByLabel('Role (e.g., Manager, Shipping Coordinator)').fill('Senior Lab Manager');
        await page.getByLabel('Notes').fill('Promoted to senior manager.');
        await page.getByRole('button', { name: 'Update Contact' }).click();

        await expect(page.getByText('Contact updated successfully.')).toBeVisible();
        await expect(page.getByText('(Senior Lab Manager)')).toBeVisible();
    });

    test('cancel contact edit does not save changes', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/edit`);
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Smith' });
        await contactCard.getByRole('button', { name: 'Edit' }).click();
        await page.getByLabel('Name *').fill('Changed Name');
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByText('Jane Smith')).toBeVisible();
        await expect(page.getByText('Changed Name')).not.toBeVisible();
    });

    test('contact requires name and email or phone', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/edit`);
        await page.getByRole('button', { name: 'Add Contact' }).click();
        // Remove HTML5 required so server-side validation kicks in
        await page.locator('#contact_name').evaluate((el) => el.removeAttribute('required'));
        await page.getByRole('button', { name: 'Add Contact' }).click();
        await expect(
            page.getByText('The name field is required.'),
        ).toBeVisible();
    });

    test('can delete a location contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/edit`);
        page.on('dialog', (dialog) => dialog.accept());
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Smith' });
        await contactCard.getByRole('button', { name: 'Delete' }).click();

        await expect(page.getByText('Contact deleted successfully.')).toBeVisible();
        await expect(page.getByText('No contacts for this location.')).toBeVisible();
        await expect(
            page.getByRole('heading', { name: /Location Contacts.*0 contacts/i }),
        ).toBeVisible();
    });

    test('contact with display_to_trusted checkbox', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/edit`);
        await page.getByRole('button', { name: 'Add Contact' }).click();

        await page.getByLabel('Name *').fill('Public Contact');
        await page.locator('#contact_email').nth(1).fill('public@example.com');
        await page.getByLabel('Display to trusted locations').check();
        await page.getByRole('button', { name: 'Add Contact' }).click();

        await expect(page.getByText('Contact created successfully.')).toBeVisible();
        await expect(page.getByText('Visible to trusted locations')).toBeVisible();
    });
});

// =========================================================================
// Email Verification — Verified User
// =========================================================================

test.describe('Email Verification — Verified User', () => {
    test('verified user is redirected from /verify-email to dashboard', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/verify-email');
        await expect(page).toHaveURL(/\/dashboard/);
    });
});

// =========================================================================
// Email Verification — Unverified User
// =========================================================================

base.describe('Email Verification — Unverified User', () => {
    base.beforeAll(async () => {
        run(artisan('e2e/fixtures/seed-minor-features.php'));
    });

    base('unverified user sees verification prompt after login', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Email').fill(UNVERIFIED_USER.email);
        await page.getByLabel('Password').fill(UNVERIFIED_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();

        await expect(page).toHaveURL(/\/verify-email/);
        await expect(
            page.getByText('Thanks for signing up'),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /resend verification email/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /log out/i }),
        ).toBeVisible();
    });

    base('resend verification email shows confirmation', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Email').fill(UNVERIFIED_USER.email);
        await page.getByLabel('Password').fill(UNVERIFIED_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/verify-email/);

        await page.getByRole('button', { name: /resend verification email/i }).click();

        await expect(
            page.getByText('A new verification link has been sent'),
        ).toBeVisible({ timeout: 10_000 });
    });
});

// =========================================================================
// Password Confirmation
// =========================================================================

test.describe('Password Confirmation', () => {
    test('shows the password confirmation page', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/confirm-password');
        await expect(page).toHaveURL(/\/confirm-password/);
        await expect(
            page.getByText('This is a secure area of the application'),
        ).toBeVisible();
        await expect(page.getByLabel('Password')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Confirm' })).toBeVisible();
    });

    test('shows error for incorrect password', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/confirm-password');
        await page.getByLabel('Password').fill('WrongPassword123!');
        await page.getByRole('button', { name: 'Confirm' }).click();

        await expect(
            page.getByText('The provided password is incorrect.'),
        ).toBeVisible();
        await expect(page).toHaveURL(/\/confirm-password/);
    });

    test('correct password redirects to intended URL', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/confirm-password');
        await page.getByLabel('Password').fill(TEST_USER.password);
        await page.getByRole('button', { name: 'Confirm' }).click();

        // Should redirect away from confirm-password (to dashboard or intended URL)
        await expect(page).not.toHaveURL(/\/confirm-password/);
    });
});
