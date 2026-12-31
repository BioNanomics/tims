import { test, expect } from './fixtures/auth';
import { type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

const PROJECT_ROOT = process.cwd();

function artisan(cmd: string): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail';
    return execSync(`${bin} artisan ${cmd}`, { cwd: PROJECT_ROOT }).toString().trim();
}

function artisanTinker(code: string): string {
    const escaped = code.replace(/"/g, '\\"');
    return artisan(`tinker --execute="${escaped}"`);
}

/**
 * Helper: create a location via the UI and return its ID from the URL.
 */
async function createLocation(page: Page, name: string): Promise<number> {
    await page.goto('/locations/create');
    await page.getByLabel(/name/i).first().fill(name);
    await page.getByRole('button', { name: /create/i }).first().click();
    await page.waitForURL(/\/locations\/\d+/);
    const match = page.url().match(/\/locations\/(\d+)/);
    if (!match) throw new Error('Could not extract location ID from URL');
    return Number(match[1]);
}

/**
 * Helper: create a basic item and return its ID.
 * Navigates to the create form, fills name + quantity, submits, then clicks
 * the item in the table to navigate to its show page and extract the ID.
 */
async function createItem(
    page: Page,
    locationId: number,
    name: string,
    quantity: number = 10,
): Promise<number> {
    await page.goto(`/locations/${locationId}/items/create`);
    await page.locator('#name').fill(name);
    await page.locator('#quantity_on_hand').fill(String(quantity));
    await page.getByRole('button', { name: 'Create Item' }).click();
    // Store redirects to the items index by default
    await page.waitForURL(/\/locations\/\d+\/items(?:\/?\?|$)/);
    // Click the item name in the table (table rows use @click to navigate)
    await page.getByText(name, { exact: true }).first().click();
    await page.waitForURL(/\/locations\/\d+\/items\/\d+/);
    const match = page.url().match(/\/items\/(\d+)/);
    if (!match) throw new Error(`Could not extract item ID from URL for "${name}"`);
    return Number(match[1]);
}

function createInventoryCountHistory(itemId: number, daysAgo: number): void {
    artisanTinker(
        `\\App\\Models\\ItemHistory::whereKey(\\App\\Models\\ItemHistory::log(\\App\\Models\\Item::find(${itemId}), 'inventory_count', null, 0, 'E2E inventory count')->id)->update(['created_at' => now()->subDays(${daysAgo})]);`,
    );
}

// The freshness filter treats items created inside the window as fresh, so test items
// that should count as stale need an older creation date.
function backdateItemCreation(itemId: number, daysAgo: number): void {
    artisanTinker(
        `\\App\\Models\\Item::whereKey(${itemId})->update(['created_at' => now()->subDays(${daysAgo})]);`,
    );
}

test.describe('Items CRUD', () => {
    let locationId: number;
    const locationName = `Items E2E ${Date.now()}`;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        // Manual login (not fixture — beforeAll doesn't support fixtures)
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
        await page.close();
    });

    // ── 1. Items index shows inventory list ──────────────────────────────
    test('items index page loads with heading and create button', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items`);
        await expect(
            page.getByRole('heading', { name: new RegExp(`Items.*${locationName}|${locationName}.*Items`, 'i') }),
        ).toBeVisible();
        // Create Item button should be present (may appear multiple times for desktop/mobile)
        await expect(
            page.getByRole('button', { name: 'Create Item' }).first(),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Perform Inventory' }).first(),
        ).toBeVisible();
    });

    // ── 2. Search / filter items ─────────────────────────────────────────
    test('can search items by name', async ({ authenticatedPage: page }) => {
        const itemName = `Searchable Widget ${Date.now()}`;
        await createItem(page, locationId, itemName, 5);
        // Go to index
        await page.goto(`/locations/${locationId}/items`);
        const searchInput = page.getByPlaceholder(/search/i);
        await expect(searchInput).toBeVisible();
        await searchInput.fill(itemName);
        // Wait for Inertia reload with search results (debounced)
        await page.waitForTimeout(1000);
        await expect(page.getByText(itemName).first()).toBeVisible();
        // Search for something that won't match
        await searchInput.fill('zzznonexistent999');
        await page.waitForTimeout(1000);
        await expect(page.getByText(itemName).first()).not.toBeVisible();
    });

    test('can filter items and inventory by inventory freshness', async ({
        authenticatedPage: page,
    }) => {
        const stamp = Date.now();
        const neverName = `Freshness Never ${stamp}`;
        const oldName = `Freshness Old ${stamp}`;
        const recentName = `Freshness Recent ${stamp}`;
        const oldId = await createItem(page, locationId, oldName, 10);
        const recentId = await createItem(page, locationId, recentName, 10);
        const neverId = await createItem(page, locationId, neverName, 10);

        for (const id of [neverId, oldId, recentId]) {
            backdateItemCreation(id, 40);
        }
        createInventoryCountHistory(oldId, 31);
        createInventoryCountHistory(recentId, 5);

        await page.goto(`/locations/${locationId}/items`);
        await page.getByRole('button', { name: /^filters$/i }).click();
        const itemsFreshness = page.getByLabel('Inventory Freshness');
        await expect(itemsFreshness).toBeVisible();
        await itemsFreshness.selectOption('30');
        await page.waitForURL(/inventory_age=30/);
        await expect(page.getByText(neverName).first()).toBeVisible();
        await expect(page.getByText(oldName).first()).toBeVisible();
        await expect(page.getByText(recentName).first()).not.toBeVisible();

        await page.goto(`/locations/${locationId}/items/inventory?inventory_age=30`);
        await page.getByRole('button', { name: /filters/i }).click();
        const inventoryFreshness = page.getByLabel('Inventory Freshness');
        await expect(inventoryFreshness).toBeVisible();
        await expect(inventoryFreshness).toHaveValue('30');
        await expect(page.getByText(neverName).first()).toBeVisible();
        await expect(page.getByText(oldName).first()).toBeVisible();
        await expect(page.getByText(recentName).first()).not.toBeVisible();
    });

    // ── 3. Create a new item ─────────────────────────────────────────────
    test('can create a new item with name, SKU, and quantity', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Test Item ${Date.now()}`;
        await page.goto(`/locations/${locationId}/items/create`);
        await expect(page.getByRole('heading', { name: 'Create Item' })).toBeVisible();

        await page.locator('#name').fill(itemName);
        await page.locator('#sku').fill('SKU-E2E-001');
        await page.locator('#quantity_on_hand').fill('25');
        await page.locator('#price').fill('9.99');

        await page.getByRole('button', { name: 'Create Item' }).click();
        // Should redirect to items index with flash message
        await page.waitForURL(/\/locations\/\d+\/items/);
        await expect(page.getByText('Item created successfully.')).toBeVisible();
    });

    // ── 4. Validation errors for required fields ─────────────────────────
    test('shows validation errors when required fields are empty', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/create`);
        // Clear any default values and bypass HTML5 validation
        const nameInput = page.locator('#name');
        const qtyInput = page.locator('#quantity_on_hand');
        await nameInput.fill('');
        await qtyInput.fill('');
        // Remove HTML5 required attributes to allow submission
        await nameInput.evaluate((el) => el.removeAttribute('required'));
        await qtyInput.evaluate((el) => el.removeAttribute('required'));

        await page.getByRole('button', { name: 'Create Item' }).click();
        // Server-side validation errors should appear
        await expect(page.getByText(/name.*required|required.*name/i).first()).toBeVisible();
    });

    // ── 5. View item details page ────────────────────────────────────────
    test('can view item details page with all sections', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Detail Item ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 15);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        // Heading
        await expect(page.getByRole('heading', { name: itemName })).toBeVisible();
        // Item Details section
        await expect(page.getByRole('heading', { name: 'Item Details' })).toBeVisible();
        await expect(page.getByText('Quantity on Hand', { exact: true })).toBeVisible();
        // Checkout section
        await expect(page.getByRole('heading', { name: 'Checkout Item' })).toBeVisible();
        // Adjust Quantity section (owner should have adjust permissions)
        await expect(page.getByRole('heading', { name: 'Adjust Quantity' })).toBeVisible();
        // Edit button
        await expect(
            page.getByRole('link', { name: 'Edit' }).or(page.getByRole('link', { name: 'Edit Item' })),
        ).toBeVisible();
    });

    // ── 6. Edit item properties ──────────────────────────────────────────
    test('can edit an existing item', async ({ authenticatedPage: page }) => {
        const originalName = `Edit Target ${Date.now()}`;
        const itemId = await createItem(page, locationId, originalName, 8);
        await page.goto(`/locations/${locationId}/items/${itemId}/edit`);

        await expect(page.getByRole('heading', { name: new RegExp(`Edit.*${originalName}`) })).toBeVisible();

        const updatedName = `Updated ${originalName}`;
        await page.locator('#name').fill(updatedName);
        await page.locator('#sku').fill('SKU-UPDATED');

        await page.getByRole('button', { name: 'Update Item' }).click();
        // Redirects to item show page
        await page.waitForURL(/\/locations\/\d+\/items\/\d+/);
        await expect(page.getByText('Item updated successfully.')).toBeVisible();
        await expect(page.getByRole('heading', { name: updatedName })).toBeVisible();
    });

    // ── 7. Adjust item quantity ──────────────────────────────────────────
    test('can adjust item quantity from the show page', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Adjust Target ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 20);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        // Fill the adjust form
        await page.locator('#adjust_amount').fill('5');
        await page.locator('#reason').fill('E2E test restock');
        await page.getByRole('button', { name: 'Adjust' }).click();

        await expect(page.getByText('Quantity adjusted successfully.')).toBeVisible();
        await expect(page.getByText(/On hand: 25 \|/)).toBeVisible();
    });

    test('can remove stock with the +/− toggle', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Adjust Down ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 20);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        // The toggle starts on "+"; tapping it switches to "−" without typing a minus
        // sign, which iOS numeric keypads don't have.
        const signToggle = page.locator('#adjust_sign');
        await expect(signToggle).toHaveText('+');
        await expect(signToggle).toHaveAccessibleName(/Adding stock/);
        await signToggle.click();
        await expect(signToggle).toHaveText('−');
        await expect(signToggle).toHaveAccessibleName(/Removing stock/);

        await page.locator('#adjust_amount').fill('5');
        await page.locator('#reason').fill('E2E test consumption');
        await page.getByRole('button', { name: 'Adjust' }).click();

        await expect(page.getByText('Quantity adjusted successfully.')).toBeVisible();
        await expect(page.getByText(/On hand: 15 \|/)).toBeVisible();
        // The form resets to adding stock after a successful submit.
        await expect(signToggle).toHaveText('+');
        await expect(page.locator('#adjust_amount')).toHaveValue('');
    });

    test('a typed minus sign wins over the toggle and is never dropped', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Adjust Typed Minus ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 20);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        const amount = page.locator('#adjust_amount');
        const signToggle = page.locator('#adjust_sign');

        // The typed sign stays in the box and the toggle follows it.
        await amount.pressSequentially('-3');
        await expect(amount).toHaveValue('-3');
        await expect(signToggle).toHaveText('−');

        // Replacing the text with an unsigned number goes back to adding stock.
        await amount.fill('3');
        await expect(signToggle).toHaveText('+');

        // A minus anywhere but the start is rejected, not silently dropped.
        await amount.fill('3-');
        await page.locator('#reason').fill('E2E typed minus');
        await page.getByRole('button', { name: 'Adjust' }).click();
        await expect(page.getByText('Enter a whole number, such as 5 or -5.')).toBeVisible();
        await expect(page.getByText(/On hand: 20 \|/)).toBeVisible();

        await amount.fill('-3');
        await page.getByRole('button', { name: 'Adjust' }).click();

        await expect(page.getByText('Quantity adjusted successfully.')).toBeVisible();
        await expect(page.getByText(/On hand: 17 \|/)).toBeVisible();
    });

    test('rejects decimal and locale-formatted amounts', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Adjust Decimal ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 20);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        await page.locator('#reason').fill('E2E decimal');
        for (const value of ['2.5', '1,5']) {
            await page.locator('#adjust_amount').fill(value);
            await page.getByRole('button', { name: 'Adjust' }).click();
            await expect(page.getByText('Enter a whole number, such as 5 or -5.')).toBeVisible();
        }
        await expect(page.getByText(/On hand: 20 \|/)).toBeVisible();
    });

    test('can take stock below zero with the toggle after confirming', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Adjust Below Zero ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 20);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        await page.locator('#adjust_sign').click();
        await page.locator('#adjust_amount').fill('25');
        await page.locator('#reason').fill('E2E below zero');
        await page.getByRole('button', { name: 'Adjust' }).click();

        // The confirmation re-submits the amount signed before the modal opened.
        await expect(page.getByText('Confirm Negative Inventory Adjustment')).toBeVisible();
        await expect(page.getByText(/negative inventory: -5 items on hand/)).toBeVisible();
        await page.getByRole('button', { name: 'Yes, Proceed Anyway' }).click();

        await expect(page.getByText('Quantity adjusted successfully.')).toBeVisible();
        await expect(page.getByText(/On hand: -5 \|/)).toBeVisible();
        await expect(page.locator('#adjust_sign')).toHaveText('+');
    });

    // ── 8. Delete item with confirmation ─────────────────────────────────
    test('can delete an item via the edit page', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Delete Target ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 3);
        await page.goto(`/locations/${locationId}/items/${itemId}/edit`);

        // Native confirm dialog
        page.on('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Delete' }).click();

        // Should redirect to items index with flash
        await page.waitForURL(/\/locations\/\d+\/items(?!\/)/, { timeout: 10000 });
        await expect(page.getByText('Item deleted successfully.')).toBeVisible();
    });

    // ── 9. Item type displays correctly ────────────────────────────────────
    test('item show page displays consumable type', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Type Check ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 1);
        await page.goto(`/locations/${locationId}/items/${itemId}`);

        // Default items are consumable
        await expect(page.getByText('Consumable').first()).toBeVisible();
    });

    // ── 10. Export items (CSV download) ──────────────────────────────────
    test('items index has an export button', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items`);
        const exportButton = page.getByRole('link', { name: 'Export' }).or(
            page.getByRole('button', { name: 'Export' }),
        );
        await expect(exportButton.first()).toBeVisible();
    });

    // ── 11. Bulk inventory across filtered results ───────────────────────
    test('can save bulk inventory counts entered across filtered results', async ({
        authenticatedPage: page,
    }) => {
        const firstName = `Inventory Alpha ${Date.now()}`;
        const secondName = `Inventory Beta ${Date.now()}`;
        const firstId = await createItem(page, locationId, firstName, 50);
        const secondId = await createItem(page, locationId, secondName, 60);

        await page.goto(`/locations/${locationId}/items`);
        await page.getByRole('link', { name: 'Perform Inventory' }).first().click();
        await page.waitForURL(/\/locations\/\d+\/items\/inventory/);

        const searchInput = page.getByPlaceholder(/search/i);
        await searchInput.fill(firstName);
        await page.waitForTimeout(1000);
        await page.getByLabel(`Counted Quantity for ${firstName}`).fill('4');

        await searchInput.fill(secondName);
        await page.waitForTimeout(1000);
        await expect(page.getByText(secondName).first()).toBeVisible();
        await page.getByLabel(`Counted Quantity for ${secondName}`).fill('6');

        await page.getByRole('button', { name: 'Save Counts' }).first().click();
        await expect(page.getByText('Inventory counts saved successfully.')).toBeVisible();

        await page.goto(`/locations/${locationId}/items/${firstId}`);
        await expect(page.getByText('Inventory Count').first()).toBeVisible();
        await expect(page.getByText('Quantity on Hand 50 -> 4').first()).toBeVisible();

        await page.goto(`/locations/${locationId}/items/${secondId}`);
        await expect(page.getByText('Inventory Count').first()).toBeVisible();
        await expect(page.getByText('Quantity on Hand 60 -> 6').first()).toBeVisible();
    });

    // ── Pack size confirmation (#366) ────────────────────────────────────
    for (const viewport of [
        { width: 1280, height: 720 },
        { width: 375, height: 667 },
    ]) {
        test(`asks in view before saving a pack size on a counted item (${viewport.width}px)`, async ({
            authenticatedPage: page,
        }) => {
            const itemName = `Pack Size Target ${Date.now()}`;
            const itemId = await createItem(page, locationId, itemName, 7);
            await page.setViewportSize(viewport);
            await page.goto(`/locations/${locationId}/items/${itemId}/edit`);

            await page.locator('#name').fill(`${itemName} Edited`);
            await page.getByRole('button', { name: 'Add Vendor' }).click();
            await page.locator('#vendor_0').selectOption({ index: 1 });
            await page.locator('#pack_size_0').fill('25');
            await page.getByRole('button', { name: 'Update Item' }).click();

            const prompt = page.getByRole('alertdialog', { name: "Your changes haven't been saved yet" });
            const confirm = prompt.getByRole('button', { name: 'Confirm single units and save' });
            await expect(prompt).toBeFocused();
            await expect(prompt).toContainText('7 on hand');
            await expect(prompt.getByRole('heading')).toBeInViewport({ ratio: 1 });
            await expect(confirm).toBeInViewport({ ratio: 1 });

            // Dismissing keeps the edits in the form, and saving asks again.
            await prompt.getByRole('button', { name: 'Keep editing' }).click();
            await expect(prompt).toBeHidden();
            await expect(page.locator('#name')).toHaveValue(`${itemName} Edited`);
            await expect(page.locator('#pack_size_0')).toHaveValue('25');
            await page.getByRole('button', { name: 'Update Item' }).click();
            await expect(prompt).toBeFocused();
            await page.keyboard.press('Escape');
            await expect(prompt).toBeHidden();
            await expect(page.getByRole('button', { name: 'Update Item' })).toBeFocused();
            await page.getByRole('button', { name: 'Update Item' }).click();

            await confirm.click();
            await page.waitForURL(new RegExp(`/items/${itemId}(\\?|$)`));
            await expect(page.getByRole('heading', { name: `${itemName} Edited` }).first()).toBeVisible();
            await expect(page.getByText('25 per pack').filter({ visible: true })).toBeVisible();
        });
    }

    test('a failed save does not show an old pack size confirmation', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Pack Size Failure ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 7);
        await page.goto(`/locations/${locationId}/items/${itemId}/edit`);

        const updateButton = page.getByRole('button', { name: 'Update Item' });
        const prompt = page.getByRole('alertdialog', { includeHidden: true });
        const itemUrl = new RegExp(`/items/${itemId}\\?`);

        await page.getByRole('button', { name: 'Add Vendor' }).click();
        await page.locator('#vendor_0').selectOption({ index: 1 });
        await page.locator('#pack_size_0').fill('25');
        await updateButton.click();
        await expect(prompt).toBeFocused();

        // A server error closes the dialog, so Inertia's error overlay isn't behind it.
        await page.route(itemUrl, (route) => route.fulfill({ status: 500, contentType: 'text/html', body: 'Server broke' }));
        await prompt.getByRole('button', { name: 'Confirm single units and save' }).click();
        await expect(prompt).toBeHidden();
        await expect(page.frameLocator('iframe').getByText('Server broke')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('iframe')).toHaveCount(0);

        // A lost connection doesn't bring back the message from the earlier save.
        await page.unroute(itemUrl);
        await page.route(itemUrl, (route) => route.abort());
        await page.locator('#pack_size_0').fill('1');
        const failed = page.waitForEvent('requestfailed');
        await updateButton.click();
        await failed;
        await expect(updateButton).toBeEnabled();
        await page.waitForTimeout(300);
        await expect(prompt).toBeHidden();
        await expect(page.locator('#pack_size_0')).toHaveValue('1');
    });

    // ── 12. Dismiss delete confirmation ──────────────────────────────────
    test('dismissing delete confirmation keeps item intact', async ({
        authenticatedPage: page,
    }) => {
        const itemName = `Keep Target ${Date.now()}`;
        const itemId = await createItem(page, locationId, itemName, 5);
        await page.goto(`/locations/${locationId}/items/${itemId}/edit`);

        // Dismiss the native confirm dialog
        page.on('dialog', (dialog) => dialog.dismiss());
        await page.getByRole('button', { name: 'Delete' }).click();

        // Should stay on the edit page
        await expect(page).toHaveURL(/\/items\/\d+\/edit/);
        await expect(page.getByRole('heading', { name: new RegExp(itemName) })).toBeVisible();
    });
});
