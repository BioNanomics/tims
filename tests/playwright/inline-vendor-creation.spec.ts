import { test, expect } from '@playwright/test';

test.describe('Inline Vendor Creation', () => {
    test.beforeEach(async ({ page }) => {
        // Login as a location member
        await page.goto('http://localhost:8080/login');
        await page.waitForLoadState('networkidle');
        await page.fill('#email', 'admin@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');
    });

    test('should create item with new vendor via inline modal', async ({ page }) => {
        // Navigate to create item page
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        // Fill in basic item details
        const uniqueItemName = `Test Item ${Date.now()}`;
        await page.fill('#name', uniqueItemName);
        await page.fill('#quantity_on_hand', '10');

        // Click "Add Vendor" button
        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500); // Wait for vendor row to appear

        // Find the vendor dropdown (should be the first one)
        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        
        // Select "+ Create New Vendor" option
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500); // Wait for modal to appear

        // Verify modal is visible
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).toBeVisible();

        // Fill in vendor details in modal
        const uniqueVendorName = `Inline Vendor ${Date.now()}`;
        await page.fill('#vendor_name', uniqueVendorName);
        await page.fill('#vendor_website', 'https://inlinevendor.com');
        await page.fill('#vendor_customer_service_email', 'support@inlinevendor.com');
        await page.fill('#vendor_customer_service_phone', '555-123-4567');

        // Submit the vendor creation form
        await page.click('button:has-text("Create Vendor")');
        
        // Wait for success message and modal to close
        await page.waitForTimeout(1000); // Wait for success message display + modal close

        // Verify modal is closed
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).not.toBeVisible();

        // Verify the new vendor is selected in the dropdown
        const selectedValue = await vendorSelect.inputValue();
        expect(selectedValue).not.toBe('');
        expect(selectedValue).not.toBe('__create_new__');

        // Submit the item form
        await page.click('button:has-text("Create Item")');
        await page.waitForLoadState('networkidle');

        // Verify we're redirected to items index
        await expect(page).toHaveURL(/\/locations\/\d+\/items$/);
    });

    test('should create item and add new vendor to existing item via edit page', async ({ page }) => {
        // First, create an item without vendors
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        const uniqueItemName = `Test Item for Edit ${Date.now()}`;
        await page.fill('#name', uniqueItemName);
        await page.fill('#quantity_on_hand', '5');
        await page.click('button:has-text("Create Item")');
        await page.waitForLoadState('networkidle');

        // Find and click on the newly created item
        await page.click(`text=${uniqueItemName}`);
        await page.waitForLoadState('networkidle');

        // Click "Edit" button
        await page.click('a:has-text("Edit")');
        await page.waitForLoadState('networkidle');

        // Click "Add Vendor" button
        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500);

        // Select "+ Create New Vendor" option
        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500);

        // Fill in vendor details
        const uniqueVendorName = `Edit Page Vendor ${Date.now()}`;
        await page.fill('#vendor_name', uniqueVendorName);

        // Submit vendor creation
        await page.click('button:has-text("Create Vendor")');
        await page.waitForTimeout(1000);

        // Verify the new vendor is selected
        const selectedValue = await vendorSelect.inputValue();
        expect(selectedValue).not.toBe('');
        expect(selectedValue).not.toBe('__create_new__');

        // Save the item
        await page.click('button:has-text("Update Item")');
        await page.waitForLoadState('networkidle');

        // Verify we're back on the item show page
        await expect(page.getByRole('heading', { name: uniqueItemName })).toBeVisible();
    });

    test('should show validation error when vendor name is empty', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        await page.fill('#name', `Test Item ${Date.now()}`);
        await page.fill('#quantity_on_hand', '10');

        // Add vendor and open modal
        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500);
        
        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500);

        // Try to submit without filling name
        await page.click('button:has-text("Create Vendor")');
        await page.waitForTimeout(500);

        // Verify error message is shown
        await expect(page.locator('text=/name.*required/i')).toBeVisible();

        // Modal should still be open
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).toBeVisible();
    });

    test('should show error when creating duplicate vendor', async ({ page }) => {
        // First, create a vendor via the regular vendor creation page
        await page.goto('http://localhost:8080/locations/2/vendors/create');
        await page.waitForLoadState('networkidle');

        const duplicateVendorName = `Duplicate Vendor ${Date.now()}`;
        await page.fill('#name', duplicateVendorName);
        await page.click('button:has-text("Create Vendor")');
        await page.waitForLoadState('networkidle');

        // Now try to create the same vendor via inline modal
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        await page.fill('#name', `Test Item ${Date.now()}`);
        await page.fill('#quantity_on_hand', '10');

        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500);

        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500);

        // Try to create duplicate vendor
        await page.fill('#vendor_name', duplicateVendorName);
        await page.click('button:has-text("Create Vendor")');
        await page.waitForTimeout(500);

        // Verify error message is shown
        await expect(page.locator('text=/already exists/i')).toBeVisible();

        // Modal should still be open
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).toBeVisible();
    });

    test('should close modal when cancel is clicked', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        await page.fill('#name', `Test Item ${Date.now()}`);
        await page.fill('#quantity_on_hand', '10');

        // Add vendor and open modal
        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500);

        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500);

        // Fill in some data
        await page.fill('#vendor_name', 'Test Vendor');
        await page.fill('#vendor_website', 'https://test.com');

        // Click cancel
        await page.click('button:has-text("Cancel")');
        await page.waitForTimeout(500);

        // Modal should be closed
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).not.toBeVisible();

        // Dropdown should be reset (no vendor selected)
        const selectedValue = await vendorSelect.inputValue();
        expect(selectedValue).toBe('');
    });

    test('should allow requesting global vendor status', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/2/items/create');
        await page.waitForLoadState('networkidle');

        await page.fill('#name', `Test Item ${Date.now()}`);
        await page.fill('#quantity_on_hand', '10');

        // Add vendor and open modal
        await page.click('button:has-text("Add Vendor")');
        await page.waitForTimeout(500);

        const vendorSelect = page.locator('select[id^="vendor_"]').first();
        await vendorSelect.selectOption('__create_new__');
        await page.waitForTimeout(500);

        // Fill in vendor details
        const uniqueVendorName = `Global Request Vendor ${Date.now()}`;
        await page.fill('#vendor_name', uniqueVendorName);

        // Check the global vendor checkbox
        await page.check('#vendor_is_global');

        // Submit vendor creation
        await page.click('button:has-text("Create Vendor")');
        await page.waitForTimeout(1000);

        // Modal should close successfully
        await expect(page.getByRole('heading', { name: 'Create New Vendor' })).not.toBeVisible();

        // Vendor should be selected
        const selectedValue = await vendorSelect.inputValue();
        expect(selectedValue).not.toBe('');
    });
});

