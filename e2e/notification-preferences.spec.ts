/**
 * E2E Tests: Notification Preferences
 *
 * Covers viewing and managing notification delivery preferences
 * (global defaults and location-specific overrides).
 *
 * Routes covered:
 *   NotificationPreferenceController@index    GET    /notification-preferences
 *   NotificationPreferenceController@update   PATCH  /notification-preferences
 *   NotificationPreferenceController@destroy  DELETE /notification-preferences
 *
 * Seeded data (via seed-notification-preferences.php):
 *   2 locations with admin role: "Prefs E2E Location A", "Prefs E2E Location B"
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared notification preference state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-notification-preferences.php';
const LOCATION_A = 'Prefs E2E Location A';
const LOCATION_B = 'Prefs E2E Location B';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): void {
    console.log(`[e2e:notification-preferences]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function seedLocations(): void {
    run(php(SEED_SCRIPT, TEST_USER.email, 'seed'));
}

function clearAll(): void {
    run(php(SEED_SCRIPT, TEST_USER.email, 'clear'));
}

async function loginAs(page: Page, creds: { email: string; password: string }) {
    await page.goto('/login');
    await page.getByLabel('Email').fill(creds.email);
    await page.getByLabel('Password').fill(creds.password);
    await page.getByRole('button', { name: /log in/i }).click();
    await page.waitForURL(/\/(dashboard|verify-email)/);
    if (page.url().includes('/verify-email')) {
        await page.goto('/dashboard');
    }
    await page.waitForURL('**/dashboard');
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Notification Preferences', () => {
    let page: Page;

    test.beforeAll(async ({ browser }) => {
        seedLocations();
        page = await browser.newPage();
        await loginAs(page, TEST_USER);
    });

    test.afterAll(async () => {
        clearAll();
        await page.close();
    });

    // ── 1. Page loads with current settings ──────────────────────────────
    test('preferences page loads with heading, sections, and all defaults enabled', async () => {
        await page.goto('/notification-preferences');

        // Page heading
        await expect(
            page.getByRole('heading', { name: 'Notification Preferences' }),
        ).toBeVisible();

        // Location tabs visible (user has 2 locations)
        await expect(page.getByRole('button', { name: 'Global Defaults' })).toBeVisible();
        await expect(page.getByRole('button', { name: LOCATION_A })).toBeVisible();
        await expect(page.getByRole('button', { name: LOCATION_B })).toBeVisible();

        // Global description text
        await expect(
            page.getByText('Configure your default notification preferences'),
        ).toBeVisible();

        // Two sections
        await expect(
            page.getByRole('heading', { name: 'Email Notifications' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'In-App Notifications' }),
        ).toBeVisible();

        // Sample notification types are present with descriptions
        await expect(page.getByText('Low Stock Alerts (Immediate)').first()).toBeVisible();
        await expect(page.getByText('Transfer Requests').first()).toBeVisible();
        await expect(page.getByText('Access Requests').first()).toBeVisible();

        // All email checkboxes default to checked (spot-check a few by ID)
        await expect(page.locator('#low_stock_immediate_email')).toBeChecked();
        await expect(page.locator('#transfer_request_email')).toBeChecked();
        await expect(page.locator('#access_request_email')).toBeChecked();

        // Save button present
        await expect(
            page.getByRole('button', { name: 'Save Preferences' }),
        ).toBeVisible();

        // No Reset button on global view
        await expect(
            page.getByRole('button', { name: 'Reset to Global Defaults' }),
        ).toHaveCount(0);
    });

    // ── 2. Toggle individual notification types ──────────────────────────
    test('toggle notification type checkbox off', async () => {
        // Uncheck "Low Stock Alerts (Immediate)" email checkbox
        const checkbox = page.locator('#low_stock_immediate_email');
        await expect(checkbox).toBeChecked();
        await checkbox.click();
        await expect(checkbox).not.toBeChecked();
    });

    // ── 3. Save global preference changes ────────────────────────────────
    test('saves global preference changes with confirmation', async () => {
        await page.getByRole('button', { name: 'Save Preferences' }).click();

        // Flash message
        await expect(
            page.getByText('Global notification preferences updated.'),
        ).toBeVisible();

        // Inline "Saved." confirmation
        await expect(page.getByText('Saved.')).toBeVisible();

        // Reload and verify persistence — the checkbox should remain unchecked
        await page.goto('/notification-preferences');
        const checkbox = page.locator('#low_stock_immediate_email');
        await expect(checkbox).not.toBeChecked();
    });

    // ── 4. Location tab shows location-specific UI ───────────────────────
    test('switching to location tab shows location-specific UI elements', async () => {
        await page.getByRole('button', { name: LOCATION_A }).click();
        await page.waitForURL(/notification-preferences\?location_id=\d+/);

        // Location-specific description
        await expect(
            page.getByText('Configure notification preferences for this specific location'),
        ).toBeVisible();

        // Info banner about badges
        await expect(
            page.getByText('Preferences marked with a badge'),
        ).toBeVisible();

        // "Using global" badges are present
        await expect(page.getByText('Using global').first()).toBeVisible();

        // Reset button appears on location view
        await expect(
            page.getByRole('button', { name: 'Reset to Global Defaults' }),
        ).toBeVisible();

        // The globally-disabled checkbox should also be unchecked here (inherited)
        const checkbox = page.locator('#low_stock_immediate_email');
        await expect(checkbox).not.toBeChecked();
    });

    // ── 5. Save location-specific overrides ──────────────────────────────
    test('saves location-specific preference and shows override badge', async () => {
        // Uncheck "Transfer Requests" email for this location
        const checkbox = page.locator('#transfer_request_email');
        await expect(checkbox).toBeChecked();
        await checkbox.click();
        await expect(checkbox).not.toBeChecked();

        await page.getByRole('button', { name: 'Save Preferences' }).click();

        // Flash message
        await expect(
            page.getByText('Location-specific notification preferences updated.'),
        ).toBeVisible();

        // "Location-specific" badge appears for the overridden type
        await expect(page.getByText('Location-specific').first()).toBeVisible();

        // Inline confirmation
        await expect(page.getByText('Saved.')).toBeVisible();
    });

    // ── 6. Reset location preferences to global defaults ─────────────────
    test('resets location preferences to global defaults via confirm dialog', async () => {
        // Set up dialog handler before clicking
        page.once('dialog', (dialog) => dialog.accept());

        await page.getByRole('button', { name: 'Reset to Global Defaults' }).click();

        // Flash message
        await expect(
            page.getByText('Location-specific preferences reset to global defaults.'),
        ).toBeVisible();

        // "Location-specific" override badges should be gone — all back to "Using global"
        // Use exact match to avoid matching the flash message text
        await expect(
            page.getByText('Location-specific', { exact: true }),
        ).toHaveCount(0);

        // Transfer Requests should now be checked again (global default is enabled)
        const checkbox = page.locator('#transfer_request_email');
        await expect(checkbox).toBeChecked();
    });

    // ── 7. Other location tab is independent ─────────────────────────────
    test('other location tab starts with global defaults', async () => {
        await page.getByRole('button', { name: LOCATION_B }).click();
        await page.waitForURL(/notification-preferences\?location_id=\d+/);

        // No "Location-specific" override badges — everything inherits global
        await expect(
            page.getByText('Location-specific', { exact: true }),
        ).toHaveCount(0);

        // "Using global" badges are present
        await expect(page.getByText('Using global').first()).toBeVisible();

        // The globally-disabled checkbox (Low Stock Immediate) is unchecked
        const checkbox = page.locator('#low_stock_immediate_email');
        await expect(checkbox).not.toBeChecked();
    });
});
