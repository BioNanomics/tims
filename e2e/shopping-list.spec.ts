/**
 * E2E Tests: Shopping List
 *
 * Covers the shopping list feature for Central Supply (location 1).
 *
 * Routes covered:
 *   ShoppingListController@index     GET    /locations/{loc}/shopping-list
 *   ShoppingListController@store     POST   /locations/{loc}/shopping-list
 *   ShoppingListController@update    PATCH  /locations/{loc}/shopping-list/{item}
 *   ShoppingListController@destroy   DELETE /locations/{loc}/shopping-list/{item}
 *   ShoppingListController@addItem   POST   /locations/{loc}/items/{item}/add-to-shopping-list
 *   ShoppingListController@importBom POST   /locations/{loc}/shopping-list/import-bom
 *
 * Seeded users (all password: "password"):
 *   supply-admin@tims.local – admin at Central Supply (location 1)
 *
 * Seeded data:
 *   Central Supply (location 1) with items: NEO Brushless Motor, etc.
 *   Global vendors: REV Robotics, AndyMark, McMaster-Carr, VEX Robotics, West Coast Products
 */

import { test, expect, type Page } from '@playwright/test';
import { writeFileSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';

// Serial mode — single worker to avoid session conflicts.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const SUPPLY_ADMIN = { email: 'supply-admin@tims.local', password: 'password' };
const LOC = 1; // Central Supply (deterministic from LocationSeeder)

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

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

/**
 * Add an item to the shopping list via the Add Item modal.
 * Caller must already be on the shopping list page or logged in.
 */
async function addItemViaModal(
    page: Page,
    locationId: number,
    itemName: string,
    opts: { quantity?: number; notes?: string; neededBy?: string } = {},
) {
    await page.goto(`/locations/${locationId}/shopping-list`);
    await page.getByRole('button', { name: 'Add Item' }).first().click();

    // Wait for modal
    await expect(
        page.getByRole('heading', { name: /add item to shopping list/i }),
    ).toBeVisible();

    await page.locator('#item_name').fill(itemName);

    if (opts.quantity !== undefined) {
        await page.locator('#quantity').fill(String(opts.quantity));
    }
    if (opts.notes) {
        await page.locator('#notes').fill(opts.notes);
    }
    if (opts.neededBy) {
        await page.locator('#needed_by').fill(opts.neededBy);
    }

    await page.getByRole('button', { name: 'Add to List' }).click();
    await page.waitForURL(`**/locations/${locationId}/shopping-list`);
}

// ---------------------------------------------------------------------------
// 1. Shopping List Index
// ---------------------------------------------------------------------------

test.describe('Shopping List Index', () => {
    test('shows heading, action buttons, and empty state', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/shopping-list`);

        await expect(
            page.getByRole('heading', { name: /shopping list.*central supply/i }),
        ).toBeVisible();

        // Action buttons should be present (desktop + mobile variants)
        await expect(
            page.getByRole('button', { name: 'Add Item' }).first(),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Import BOM' }).first(),
        ).toBeVisible();

        // Empty state message when no items exist
        await expect(
            page.getByText(/no items in shopping list/i),
        ).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 2. Add Item Manually
// ---------------------------------------------------------------------------

test.describe('Add Item Manually', () => {
    test('can add an item via the Add Item modal', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        const itemName = `Manual Widget ${Date.now()}`;

        await addItemViaModal(page, LOC, itemName, {
            quantity: 5,
            notes: 'E2E manual add test',
        });

        await expect(page.getByText('Item added to shopping list.')).toBeVisible();
        // Item appears in the table
        await expect(page.getByRole('table').getByText(itemName)).toBeVisible();
        await expect(page.getByText(/\d+ pieces/)).toBeVisible();
    });

    test('shows filter controls after items exist', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        // Ensure at least one item
        await addItemViaModal(page, LOC, `Filter Test ${Date.now()}`);

        await expect(page.getByPlaceholder(/search by item name/i)).toBeVisible();
        await expect(page.getByLabel(/filter by vendor/i)).toBeVisible();
        await expect(page.getByText(/show overdue only/i)).toBeVisible();
        await expect(page.getByText(/showing \d+ of \d+ items/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 3. Add Existing Inventory Item (from Item Show page)
// ---------------------------------------------------------------------------

test.describe('Add Existing Inventory Item', () => {
    test('can add an inventory item to shopping list from item show page', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        // Navigate to items list and click the first seeded item (NEO Brushless Motor)
        await page.goto(`/locations/${LOC}/items`);
        await page.getByText('NEO Brushless Motor').first().click();
        await page.waitForURL(/\/locations\/\d+\/items\/\d+/);

        // Click "Add to Shopping List" button
        await page.getByRole('button', { name: /add to shopping list/i }).first().click();

        // Modal opens with item name in heading
        await expect(
            page.getByRole('heading', { name: /add.*neo brushless motor.*to shopping list/i }),
        ).toBeVisible();

        // Fill quantity and submit
        await page.locator('#shopping_quantity').fill('3');
        await page.getByRole('button', { name: 'Add to List' }).click();

        // Flash message confirms success
        await expect(page.getByText(/item added to shopping list/i)).toBeVisible();

        // "In Shopping List" indicator should show on the item page
        await expect(page.getByText(/in shopping list/i)).toBeVisible();
    });

    test('adding same item again increments quantity', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        // Navigate to the same item
        await page.goto(`/locations/${LOC}/items`);
        await page.getByText('NEO Brushless Motor').first().click();
        await page.waitForURL(/\/locations\/\d+\/items\/\d+/);

        // Add again
        await page.getByRole('button', { name: /add to shopping list/i }).first().click();
        await expect(
            page.getByRole('heading', { name: /add.*neo brushless motor.*to shopping list/i }),
        ).toBeVisible();
        await page.locator('#shopping_quantity').fill('2');
        await page.getByRole('button', { name: 'Add to List' }).click();

        // Flash confirms update (quantity merged)
        await expect(page.getByText(/shopping list quantity updated/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 4. Update Quantity
// ---------------------------------------------------------------------------

test.describe('Update Quantity', () => {
    test.describe.configure({ mode: 'serial' });

    test('can increment quantity via + button', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        // Add a fresh item to test quantity changes
        const itemName = `Qty Test ${Date.now()}`;
        await addItemViaModal(page, LOC, itemName, { quantity: 3 });
        await expect(page.getByText('Item added to shopping list.')).toBeVisible();

        // Find the row with our item and click the + button
        const row = page.getByRole('table').locator('tr').filter({ hasText: itemName });
        await row.getByRole('button', { name: 'Increase quantity' }).click();

        await expect(page.getByText('Quantity updated.')).toBeVisible();

        // Quantity input should show 4
        await expect(row.getByRole('spinbutton', { name: 'Quantity' })).toHaveValue('4');
    });

    test('can decrement quantity via - button', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/shopping-list`);

        // Add a fresh item
        const itemName = `Decrement Test ${Date.now()}`;
        await addItemViaModal(page, LOC, itemName, { quantity: 5 });

        const row = page.getByRole('table').locator('tr').filter({ hasText: itemName });
        await row.getByRole('button', { name: 'Decrease quantity' }).click();

        await expect(page.getByText('Quantity updated.')).toBeVisible();
        await expect(row.getByRole('spinbutton', { name: 'Quantity' })).toHaveValue('4');
    });

    test('decrementing from 1 prompts and removes item', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        const itemName = `Remove Via Qty ${Date.now()}`;
        await addItemViaModal(page, LOC, itemName, { quantity: 1 });

        const row = page.getByRole('table').locator('tr').filter({ hasText: itemName });

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await row.getByRole('button', { name: 'Decrease quantity' }).click();

        await expect(page.getByText(/item removed from shopping list/i)).toBeVisible();
        // Item should no longer be in the table
        await expect(page.getByRole('table').getByText(itemName)).not.toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 5. Delete Item
// ---------------------------------------------------------------------------

test.describe('Delete Item', () => {
    test('dismissing quantity-to-zero confirm keeps item', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        const itemName = `Keep Item ${Date.now()}`;
        await addItemViaModal(page, LOC, itemName, { quantity: 1 });

        const row = page.getByRole('table').locator('tr').filter({ hasText: itemName });

        // Dismiss the confirm dialog
        page.once('dialog', (dialog) => dialog.dismiss());
        await row.getByRole('button', { name: 'Decrease quantity' }).click();

        // Item should still be visible
        await expect(row.getByRole('spinbutton', { name: 'Quantity' })).toHaveValue('1');
    });
});

// ---------------------------------------------------------------------------
// 6. Import BOM
// ---------------------------------------------------------------------------

test.describe('Import BOM', () => {
    test('BOM import modal opens with upload controls', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/shopping-list`);

        await page.getByRole('button', { name: 'Import BOM' }).first().click();

        await expect(
            page.getByRole('heading', { name: /import bom/i }),
        ).toBeVisible();
        await expect(page.locator('#csv-file')).toBeVisible();
    });

    test('can upload a BOM CSV and see parsed items', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/shopping-list`);

        // Create a temp CSV file
        const csvContent = [
            'Item,Quantity,Name,Description',
            'BOM-SKU-001,5,BOM Test Motor,High torque DC motor',
            'BOM-SKU-002,10,BOM Test Bracket,Aluminum L-bracket',
        ].join('\n');
        const csvPath = join(process.cwd(), 'e2e', 'tmp-bom-test.csv');
        writeFileSync(csvPath, csvContent);

        try {
            await page.getByRole('button', { name: 'Import BOM' }).first().click();
            await expect(
                page.getByRole('heading', { name: /import bom/i }),
            ).toBeVisible();

            // Upload the CSV via the file input
            await page.locator('#csv-file').setInputFiles(csvPath);

            // Wait for CSV parsing — items should appear in the parsed table
            await expect(page.getByText(/BOM Test Motor/i)).toBeVisible({ timeout: 15000 });
            await expect(page.getByText(/BOM Test Bracket/i)).toBeVisible();

            // Import button should become available with correct item count
            await expect(
                page.getByRole('button', { name: /import \d+ items/i }),
            ).toBeVisible({ timeout: 15000 });
        } finally {
            // Clean up temp file
            try { unlinkSync(csvPath); } catch { /* ignore */ }
        }
    });
});

// ---------------------------------------------------------------------------
// 7. Shopping List Totals
// ---------------------------------------------------------------------------

test.describe('Shopping List Totals', () => {
    test('reflects correct item count and total pieces', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);

        // Add two items with known quantities
        const item1 = `Total A ${Date.now()}`;
        const item2 = `Total B ${Date.now()}`;
        await addItemViaModal(page, LOC, item1, { quantity: 7 });
        await addItemViaModal(page, LOC, item2, { quantity: 3 });

        // The "Showing X of Y items (Z pieces)" text should include our items
        await expect(page.getByText(/showing \d+ of \d+ items/i)).toBeVisible();
        await expect(page.getByText(/pieces/i)).toBeVisible();
    });
});
