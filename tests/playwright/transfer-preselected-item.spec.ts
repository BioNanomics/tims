import { test, expect } from '@playwright/test';

/**
 * E2E tests for Transfer Creation with Preselected Item
 *
 * Prerequisites:
 * - Database must be seeded with test data
 * - Location with ID 1 must exist with at least one item
 * - User admin@tims.local must have access to location 1
 *
 * To seed test data, run: php artisan db:seed
 */
test.describe('Transfer Creation with Preselected Item', () => {
    test.beforeEach(async ({ page }) => {
        // Login as admin
        await page.goto('http://localhost:8080/login');
        await page.waitForLoadState('networkidle');
        await page.fill('#email', 'admin@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');
    });

    test('should preselect item when clicking Transfer button from item detail page', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        // Check if there are any items - on mobile, items are cards with click handlers
        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        const itemCount = await itemCards.count();

        if (itemCount === 0) {
            test.skip(true, 'No items available in location 1. Please seed test data.');
        }

        // Click on first item to go to detail page
        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Get the item name for verification later
        const itemNameElement = page.locator('h2.text-xl.font-semibold');
        const itemName = await itemNameElement.textContent();

        // Click the Transfer button (desktop or mobile version)
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible. User may not have manageInventory permission.');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Verify we're on the transfer creation page
        await expect(page).toHaveURL(/\/locations\/1\/transfers\/create\?item_id=\d+/);
        await expect(page.locator('h2:has-text("Create Transfer")')).toBeVisible();

        // Verify transfer direction is set to "Send Items" (outgoing)
        const outgoingButton = page.locator('button:has-text("Send Items")');
        await expect(outgoingButton).toHaveClass(/border-indigo-500/);

        // Verify the item is preselected in the SearchableSelect dropdown
        // The button should show the item name instead of the placeholder
        const searchableSelectButton = page.locator('button:has-text("Select an item")').or(
            page.locator(`button:has-text("${itemName?.trim()}")`)
        );
        
        // The button text should contain the item name, not the placeholder
        const buttonText = await searchableSelectButton.first().textContent();
        expect(buttonText).toContain(itemName?.trim());
        expect(buttonText).not.toBe('Select an item');

        // Verify quantity defaults to 1
        const quantityInput = page.locator('input[type="number"][placeholder="Qty"]');
        await expect(quantityInput).toHaveValue('1');

        // Verify transfer type defaults to "Permanent"
        const transferTypeSelect = page.locator('select').filter({ hasText: 'Permanent' }).first();
        await expect(transferTypeSelect).toHaveValue('permanent');
    });

    test('should allow user to change preselected item', async ({ page }) => {
        // Navigate to items page and select first item
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        // Go to first item's detail page
        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Click Transfer button
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Click on the SearchableSelect to open dropdown
        const selectButton = page.locator('button').filter({ hasText: /Select an item|.+/ }).first();
        await selectButton.click();
        await page.waitForTimeout(300); // Wait for dropdown animation

        // Verify dropdown is open and shows search input
        const searchInput = page.locator('input[placeholder*="Search"]');
        await expect(searchInput).toBeVisible();

        // Verify there are options in the dropdown
        const options = page.locator('div[class*="cursor-pointer"]').filter({ hasText: /.+/ });
        const optionCount = await options.count();
        
        if (optionCount > 1) {
            // Click on a different item (second option)
            await options.nth(1).click();
            await page.waitForTimeout(300);

            // Verify the selection changed
            const newButtonText = await selectButton.textContent();
            expect(newButtonText).not.toBe('Select an item');
        }
    });

    test('should validate quantity against available stock for preselected item', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        // Go to first item
        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Get available quantity from the item detail page
        const availableText = await page.locator('dt:has-text("Available for Checkout")').locator('..').locator('dd').textContent();
        const availableQty = parseInt(availableText?.match(/\d+/)?.[0] || '0');

        // Click Transfer button
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Try to set quantity higher than available
        const quantityInput = page.locator('input[type="number"][placeholder="Qty"]');
        await quantityInput.fill((availableQty + 10).toString());
        await page.waitForTimeout(300);

        // Verify error message appears
        const errorMessage = page.locator('text=/Cannot transfer.*Only.*available/');
        if (availableQty > 0) {
            await expect(errorMessage).toBeVisible();
        }

        // Set valid quantity
        await quantityInput.fill('1');
        await page.waitForTimeout(300);

        // Error should disappear
        if (availableQty > 0) {
            await expect(errorMessage).not.toBeVisible();
        }
    });

    test('should show available quantity for preselected item', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        // Go to first item
        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Click Transfer button
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Verify "Available: X units" message is displayed
        const availableMessage = page.locator('text=/Available: \\d+ units/');
        await expect(availableMessage).toBeVisible();
    });

    test('should allow adding preselected item to transfer list', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemLinks = page.locator('a[href*="/locations/1/items/"]');
        if (await itemLinks.count() === 0) {
            test.skip(true, 'No items available');
        }

        // Go to first item
        await itemLinks.first().click();
        await page.waitForLoadState('networkidle');

        // Get item name
        const itemNameElement = page.locator('h2.text-xl.font-semibold');
        const itemName = await itemNameElement.textContent();

        // Click Transfer button
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Click the "Add" button to add item to the transfer list
        const addButton = page.locator('button:has-text("Add")').first();
        await addButton.click();
        await page.waitForTimeout(500);

        // Verify item appears in the selected items list
        const selectedItemsList = page.locator('div.bg-gray-50.rounded-lg.border-gray-200');
        await expect(selectedItemsList.filter({ hasText: itemName?.trim() || '' })).toBeVisible();

        // Verify the "Add an item" form is reset
        const selectButton = page.locator('button:has-text("Select an item")');
        await expect(selectButton).toBeVisible();

        // Verify quantity input is reset to 1
        const quantityInput = page.locator('input[type="number"][placeholder="Qty"]');
        await expect(quantityInput).toHaveValue('1');
    });

    test('should preserve preselected item when switching between transfer modes', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemLinks = page.locator('a[href*="/locations/1/items/"]');
        if (await itemLinks.count() === 0) {
            test.skip(true, 'No items available');
        }

        // Go to first item
        await itemLinks.first().click();
        await page.waitForLoadState('networkidle');

        const itemNameElement = page.locator('h2.text-xl.font-semibold');
        const itemName = await itemNameElement.textContent();

        // Click Transfer button
        const transferButton = page.locator('button:has-text("Transfer"), a:has-text("Transfer Item")').first();
        if (!await transferButton.isVisible()) {
            test.skip(true, 'Transfer button not visible');
        }

        await transferButton.click();
        await page.waitForLoadState('networkidle');

        // Switch to "Use Pairing Code" mode
        const pairingCodeButton = page.locator('button:has-text("Use Pairing Code")');
        await pairingCodeButton.click();
        await page.waitForTimeout(500);

        // Verify item is still selected
        const selectButton = page.locator('button').filter({ hasText: itemName?.trim() || '' }).first();
        await expect(selectButton).toBeVisible();

        // Switch back to "Trusted Location" mode
        const trustedLocationButton = page.locator('button:has-text("Trusted Location")');
        await trustedLocationButton.click();
        await page.waitForTimeout(500);

        // Verify item is still selected
        await expect(selectButton).toBeVisible();
    });
});
