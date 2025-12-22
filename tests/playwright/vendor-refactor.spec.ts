import { test, expect } from '@playwright/test';

test.describe('Vendor Management Refactor', () => {
    test.beforeEach(async ({ page }) => {
        // Login as system admin (has permission to create global vendors directly)
        await page.goto('http://localhost:8080/login');
        await page.waitForLoadState('networkidle');
        await page.fill('#email', 'admin@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');
    });

    test('should create a global vendor with only name (all other fields optional)', async ({ page }) => {
        // Navigate to create vendor page
        await page.goto('http://localhost:8080/vendors/create');
        await page.waitForLoadState('networkidle');

        // Fill only the required field (name) - using id selector with unique timestamp
        const uniqueName = `Test Vendor - Name Only ${Date.now()}`;
        await page.fill('#name', uniqueName);

        // Ensure is_global is checked - using id selector
        const isGlobalCheckbox = page.locator('#is_global');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }

        // Submit the form
        await page.click('button:has-text("Create Vendor")');

        // Should redirect to dashboard (for global vendors created by admin)
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');

        // Verify we're on the dashboard (vendor was created successfully)
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    });

    test('should create a vendor with all optional fields filled', async ({ page }) => {
        await page.goto('http://localhost:8080/vendors/create');
        await page.waitForLoadState('networkidle');

        const uniqueName = `Test Vendor - Full Info ${Date.now()}`;
        await page.fill('#name', uniqueName);
        await page.fill('#customer_service_email', 'support@testvendor.com');
        await page.fill('#customer_service_phone', '555-555-1234'); // Must have 10+ digits
        await page.fill('#sales_email', 'sales@testvendor.com');
        await page.fill('#sales_phone', '555-555-5678');
        await page.fill('#website', 'https://testvendor.com');

        const isGlobalCheckbox = page.locator('#is_global');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }

        await page.click('button:has-text("Create Vendor")');

        // Should redirect to dashboard
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');

        // Verify we're on the dashboard (vendor was created successfully)
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    });

    test('should display vendor list with correct structure', async ({ page }) => {
        // Navigate to a location's vendors to verify structure
        await page.goto('http://localhost:8080/locations/2/vendors');
        await page.waitForLoadState('networkidle');

        // Verify page structure
        await expect(page.getByRole('heading', { name: /Vendors/ })).toBeVisible();

        // If there are vendors in the list, click on the first one
        const vendorRow = page.locator('table tbody tr').first();
        if (await vendorRow.isVisible()) {
            await vendorRow.click();
            await page.waitForLoadState('networkidle');

            // Should see vendor details page with name heading
            await expect(page.locator('h2')).toBeVisible();
        }
    });

    test('should show create vendor form with correct fields', async ({ page }) => {
        // Navigate to create vendor page from location context
        await page.goto('http://localhost:8080/locations/2/vendors');
        await page.waitForLoadState('networkidle');

        await page.getByRole('button', { name: 'Create Vendor' }).click();
        await page.waitForLoadState('networkidle');

        // Verify form fields exist with correct IDs
        await expect(page.locator('#name')).toBeVisible();
        await expect(page.locator('#customer_service_email')).toBeVisible();
        await expect(page.locator('#customer_service_phone')).toBeVisible();
        await expect(page.locator('#sales_email')).toBeVisible();
        await expect(page.locator('#sales_phone')).toBeVisible();
        await expect(page.locator('#website')).toBeVisible();
    });

    test('should verify vendor page loads correctly with new schema', async ({ page }) => {
        // Navigate to location vendors page to verify the new schema works
        await page.goto('http://localhost:8080/locations/2/vendors');
        await page.waitForLoadState('networkidle');

        // Should see the vendors page heading
        await expect(page.getByRole('heading', { name: /Vendors/ })).toBeVisible();

        // Should see Create Vendor button
        await expect(page.getByRole('button', { name: 'Create Vendor' })).toBeVisible();
    });
});

