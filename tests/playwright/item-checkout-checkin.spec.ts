import { test, expect } from '@playwright/test';

/**
 * E2E tests for Item Checkout and Checkin Flow
 *
 * Prerequisites:
 * - Database must be seeded with test data
 * - Location with ID 1 must exist
 * - At least one item must exist in location 1 with available quantity > 0
 * - User admin@tims.local must have access to location 1
 *
 * To seed test data, run: php artisan db:seed
 */
test.describe('Item Checkout and Checkin Flow', () => {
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

    test('should checkout an item with expected return date', async ({ page }) => {
        // Navigate to items page
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        // Check if there are any items - on mobile, items are cards with click handlers, not links
        // On desktop, items are table rows with click handlers
        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        const itemCount = await itemCards.count();

        if (itemCount === 0) {
            test.skip(true, 'No items available in location 1. Please seed test data.');
        }

        // Click on first item (works for both mobile cards and desktop table rows)
        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Check if checkout form is visible (item must have available quantity)
        const checkoutForm = page.locator('#checkout_quantity');
        if (!await checkoutForm.isVisible()) {
            test.skip(true, 'Item has no available quantity for checkout.');
        }

        // Fill checkout form (form is directly on the page, no modal)
        await page.fill('#checkout_quantity', '1');

        // Set expected return date to 7 days from now
        const futureDate = new Date();
        futureDate.setDate(futureDate.getDate() + 7);
        const dateString = futureDate.toISOString().split('T')[0];
        await page.fill('#expected_return_at', dateString);

        await page.fill('#checkout_notes', 'Test checkout');

        // Submit checkout form
        await page.click('button:has-text("Checkout")');
        await page.waitForLoadState('networkidle');

        // Verify checkout appears in active checkouts
        await expect(page.locator('text=Active Checkouts')).toBeVisible();
        await expect(page.locator('text=Test checkout')).toBeVisible();
    });

    test('should checkout an item without expected return date', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        if (!await page.locator('#checkout_quantity').isVisible()) {
            test.skip(true, 'No available quantity');
        }

        await page.fill('#checkout_quantity', '1');
        await page.fill('#checkout_notes', 'No return date checkout');

        await page.click('button:has-text("Checkout")');
        await page.waitForLoadState('networkidle');

        await expect(page.locator('text=Active Checkouts')).toBeVisible();
        await expect(page.locator('text=No return date checkout')).toBeVisible();
    });

    test('should checkin an item', async ({ page }) => {
        // First, checkout an item
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        if (!await page.locator('#checkout_quantity').isVisible()) {
            test.skip(true, 'No available quantity');
        }

        await page.fill('#checkout_quantity', '1');
        await page.fill('#checkout_notes', 'Checkout for checkin test');

        await page.click('button:has-text("Checkout")');
        await page.waitForLoadState('networkidle');

        // Verify checkout appears
        await expect(page.locator('text=Active Checkouts')).toBeVisible();

        // Now checkin the item - click the Return button in the active checkouts table
        await page.locator('button:has-text("Return")').first().click();
        await page.waitForLoadState('networkidle');

        // Verify checkout is no longer in active checkouts or notes are not visible
        await expect(page.locator('text=Checkout for checkin test')).not.toBeVisible();
    });

    test('should warn when attempting to overbook', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        // Get the available quantity from the page
        const availableLocator = page.locator('text=/\\d+ available for checkout/');
        if (!await availableLocator.isVisible()) {
            test.skip(true, 'No available quantity');
        }

        const availableText = await availableLocator.textContent();
        const available = parseInt(availableText?.match(/\d+/)?.[0] || '0');

        // Try to checkout more than available
        await page.fill('#checkout_quantity', (available + 10).toString());

        await page.click('button:has-text("Checkout")');
        await page.waitForLoadState('networkidle');

        // Should see overbooking warning
        await expect(page.locator('text=/exceeds available quantity|Overbooking/')).toBeVisible();
    });

    test('should allow overbooking with confirmation', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        const itemCards = page.locator('.cursor-pointer').filter({ hasText: 'Quantity' });
        if (await itemCards.count() === 0) {
            test.skip(true, 'No items available');
        }

        await itemCards.first().click();
        await page.waitForLoadState('networkidle');

        const availableLocator = page.locator('text=/\\d+ available for checkout/');
        if (!await availableLocator.isVisible()) {
            test.skip(true, 'No available quantity');
        }

        const availableText = await availableLocator.textContent();
        const available = parseInt(availableText?.match(/\d+/)?.[0] || '0');

        await page.fill('#checkout_quantity', (available + 5).toString());

        await page.click('button:has-text("Checkout")');
        await page.waitForLoadState('networkidle');

        // Should see warning with a "Proceed Anyway" button
        await expect(page.locator('text=/Overbooking/')).toBeVisible();

        // Click the proceed button to confirm overbooking
        await page.click('button:has-text("Yes, Proceed Anyway")');
        await page.waitForLoadState('networkidle');

        // Should succeed - verify active checkouts section is visible
        await expect(page.locator('text=Active Checkouts')).toBeVisible();
    });
});

