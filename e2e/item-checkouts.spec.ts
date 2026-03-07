/**
 * E2E Tests: Item Checkouts
 *
 * Covers checking out and returning durable items.
 *
 * Routes covered:
 *   ItemCheckoutController@index     GET   /locations/{location}/checkouts
 *   ItemCheckoutController@checkout  POST  /locations/{location}/items/{item}/checkout
 *   ItemCheckoutController@checkin   POST  /locations/{location}/items/{item}/checkouts/{checkout}/checkin
 *
 * Setup: Creates a location and durable item via the UI in beforeAll,
 * then runs checkout/check-in flows in serial order.
 */

import { test, expect } from './fixtures/auth';
import { type Page } from '@playwright/test';

// Serial — tests mutate shared checkout state.
test.describe.configure({ mode: 'serial' });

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

async function createDurableItem(
    page: Page,
    locationId: number,
    name: string,
    quantity: number,
): Promise<number> {
    await page.goto(`/locations/${locationId}/items/create`);
    await page.locator('#name').fill(name);
    await page.locator('#quantity_on_hand').fill(String(quantity));
    // Uncheck "Consumable Item" to make it durable
    const consumableCheckbox = page.getByRole('checkbox', { name: 'Consumable Item' });
    if (await consumableCheckbox.isChecked()) {
        await consumableCheckbox.uncheck();
    }
    await page.getByRole('button', { name: 'Create Item' }).click();
    await page.waitForURL(/\/locations\/\d+\/items(?:\/?\?|$)/);
    // Click the item in the table to get its ID
    await page.getByText(name, { exact: true }).first().click();
    await page.waitForURL(/\/locations\/\d+\/items\/\d+/);
    const match = page.url().match(/\/items\/(\d+)/);
    if (!match) throw new Error(`Could not extract item ID from URL for "${name}"`);
    return Number(match[1]);
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Item Checkouts', () => {
    let locationId: number;
    let itemId: number;
    const locationName = `Checkout E2E ${Date.now()}`;
    const itemName = 'E2E Durable Widget';

    test.beforeAll(async ({ browser }) => {
        test.setTimeout(120_000);
        const page = await browser.newPage();
        // Manual login (beforeAll doesn't support fixtures)
        await page.goto('/login');
        await page.getByLabel('Email').fill('e2e@example.com');
        await page.getByLabel('Password').fill('Password123!');
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/(dashboard|verify-email)/);
        if (page.url().includes('/verify-email')) {
            await page.goto('/dashboard');
        }
        await page.waitForURL('**/dashboard');

        locationId = await createLocation(page, locationName);
        itemId = await createDurableItem(page, locationId, itemName, 10);
        await page.close();
    });

    // ── 1. Checkouts index shows empty state ─────────────────────────────
    test('checkouts index shows empty state when no active checkouts', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/checkouts`);

        await expect(
            page.getByRole('heading', { name: 'Active Checkouts' }),
        ).toBeVisible();
        await expect(page.getByText('No active checkouts.')).toBeVisible();
    });

    // ── 2. Checkout an item from the show page ───────────────────────────
    test('can checkout an item from the item show page', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        await expect(
            page.getByRole('heading', { name: 'Checkout Item' }),
        ).toBeVisible();
        await expect(page.getByText('10 available for checkout')).toBeVisible();

        // Fill checkout form
        await page.getByLabel('Quantity').fill('3');
        await page.getByLabel('Notes (Optional)').fill('E2E checkout test');
        await page.getByRole('button', { name: 'Checkout' }).click();

        // Flash message
        await expect(page.getByText('Item checked out successfully.')).toBeVisible();

        // Available quantity updated
        await expect(page.getByText('7 available for checkout')).toBeVisible();

        // Active Checkouts section appears
        await expect(
            page.getByRole('heading', { name: 'Active Checkouts' }),
        ).toBeVisible();
        await expect(page.getByText('E2E checkout test').first()).toBeVisible();
    });

    // ── 3. Checkouts index lists active checkouts ────────────────────────
    test('checkouts index lists active checkouts', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/checkouts`);

        await expect(
            page.getByRole('heading', { name: 'Active Checkouts' }),
        ).toBeVisible();

        // The checkout from test 2 should be visible
        await expect(page.getByText(itemName).first()).toBeVisible();
        await expect(page.getByText('E2E Test User').first()).toBeVisible();

        // "Check In" button present
        await expect(
            page.getByRole('button', { name: 'Check In' }),
        ).toBeVisible();
    });

    // ── 4. Checkout with notes ───────────────────────────────────────────
    test('checkout notes appear in active checkouts and on show page', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        await page.getByLabel('Quantity').fill('1');
        await page.getByLabel('Notes (Optional)').fill('Borrowed for lab work');
        await page.getByRole('button', { name: 'Checkout' }).click();

        await expect(page.getByText('Item checked out successfully.')).toBeVisible();
        await expect(page.getByText('Borrowed for lab work').first()).toBeVisible();
    });

    // ── 5. Search checkouts by item name ─────────────────────────────────
    test('can search checkouts by item name', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/checkouts`);

        const searchInput = page.getByPlaceholder('Search by item, borrower, or notes...');
        await expect(searchInput).toBeVisible();

        await searchInput.fill(itemName);
        await page.waitForTimeout(800); // debounce (400ms) + server round-trip
        await expect(page.getByText(itemName).first()).toBeVisible();

        // Non-existent search shows "not found" message
        await searchInput.fill('zzz-nonexistent-999');
        await page.waitForTimeout(800);
        await expect(
            page.getByText(/No checkouts found matching/),
        ).toBeVisible();
    });

    // ── 6. Check in (return) from item show page ─────────────────────────
    test('can return an item from the item show page', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        // Click the first "Return" button in the Active Checkouts table
        await page.getByRole('button', { name: 'Return' }).first().click();

        // Flash message
        await expect(page.getByText('Item checked in successfully.')).toBeVisible();
    });

    // ── 7. Check in from checkouts index ─────────────────────────────────
    test('can check in from the checkouts index page', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/checkouts`);

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Check In' }).click();

        // Redirects to item show with flash
        await expect(page.getByText('Item checked in successfully.')).toBeVisible();

        // Navigate back — should be empty now
        await page.goto(`/locations/${locationId}/checkouts`);
        await expect(page.getByText('No active checkouts.')).toBeVisible();
    });

    // ── 8. Checkout displays user name and timestamp ─────────────────────
    test('checkout displays user name and checkout date', async ({
        authenticatedPage: page,
    }) => {
        // Create a fresh checkout
        await page.goto(`/locations/${locationId}/items/${itemId}`);
        await page.getByLabel('Quantity').fill('1');
        await page.getByRole('button', { name: 'Checkout' }).click();
        await expect(page.getByText('Item checked out successfully.')).toBeVisible();

        // Verify the Active Checkouts section shows the user's name
        await expect(page.getByText('E2E Test User').first()).toBeVisible();

        // Verify the checkout date column contains today's date
        const today = new Date();
        const monthNames = [
            'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
            'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
        ];
        const datePattern = `${monthNames[today.getMonth()]} ${today.getDate()}, ${today.getFullYear()}`;
        await expect(page.getByText(datePattern).first()).toBeVisible();

        // Clean up — return the checkout
        await page.getByRole('button', { name: 'Return' }).first().click();
        await expect(page.getByText('Item checked in successfully.')).toBeVisible();
    });

    // ── 9. Transaction history reflects checkouts ────────────────────────
    test('transaction history shows checkout and check-in entries', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        await expect(
            page.getByRole('heading', { name: 'Transaction History' }),
        ).toBeVisible();

        // Should contain checkout/check-in entries from earlier tests
        await expect(page.getByText('Checked Out').first()).toBeVisible();
        await expect(page.getByText('Checked In').first()).toBeVisible();
    });
});
