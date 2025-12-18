import { test, expect } from '@playwright/test';

test.describe('Vendor Management Refactor', () => {
    test.beforeEach(async ({ page }) => {
        // Login as Mady (owner of FRC 3494)
        await page.goto('http://localhost:8080/login');
        await page.fill('input[name="email"]', 'mady.stricker@gmail.com');
        await page.fill('input[name="password"]', 'password');
        await page.click('button[type="submit"]');
        await page.waitForURL('**/dashboard');
    });

    test('should create a global vendor with only name (all other fields optional)', async ({ page }) => {
        // Navigate to create vendor page
        await page.goto('http://localhost:8080/vendors/create');
        
        // Fill only the required field (name)
        await page.fill('input[name="name"]', 'Test Vendor - Name Only');
        
        // Ensure is_global is checked
        const isGlobalCheckbox = page.locator('input[name="is_global"]');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }
        
        // Submit the form
        await page.click('button[type="submit"]');
        
        // Should redirect to vendors index
        await page.waitForURL('**/vendors');
        
        // Verify success message
        await expect(page.locator('text=created successfully')).toBeVisible();
        
        // Verify vendor appears in list
        await expect(page.locator('text=Test Vendor - Name Only')).toBeVisible();
    });

    test('should create a vendor with all optional fields filled', async ({ page }) => {
        await page.goto('http://localhost:8080/vendors/create');
        
        await page.fill('input[name="name"]', 'Test Vendor - Full Info');
        await page.fill('input[name="customer_service_email"]', 'support@testvendor.com');
        await page.fill('input[name="customer_service_phone"]', '555-1234');
        await page.fill('input[name="website"]', 'https://testvendor.com');
        
        const isGlobalCheckbox = page.locator('input[name="is_global"]');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }
        
        await page.click('button[type="submit"]');
        await page.waitForURL('**/vendors');
        
        await expect(page.locator('text=created successfully')).toBeVisible();
    });

    test('should display global vendor information on show page', async ({ page }) => {
        // First create a vendor
        await page.goto('http://localhost:8080/vendors/create');
        await page.fill('input[name="name"]', 'Test Vendor - Show Page');
        await page.fill('input[name="customer_service_email"]', 'cs@testvendor.com');
        await page.fill('input[name="customer_service_phone"]', '555-5678');
        await page.fill('input[name="website"]', 'https://testvendor.com');
        
        const isGlobalCheckbox = page.locator('input[name="is_global"]');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }
        
        await page.click('button[type="submit"]');
        await page.waitForURL('**/vendors');
        
        // Click on the vendor to view details
        await page.click('text=Test Vendor - Show Page');
        
        // Verify global vendor information is displayed
        await expect(page.locator('text=Global Vendor Information')).toBeVisible();
        await expect(page.locator('text=cs@testvendor.com')).toBeVisible();
        await expect(page.locator('text=555-5678')).toBeVisible();
        await expect(page.locator('text=https://testvendor.com')).toBeVisible();
    });

    test('should edit vendor with new field names', async ({ page }) => {
        // Create a vendor first
        await page.goto('http://localhost:8080/vendors/create');
        await page.fill('input[name="name"]', 'Test Vendor - Edit');
        await page.fill('input[name="customer_service_email"]', 'old@testvendor.com');
        
        const isGlobalCheckbox = page.locator('input[name="is_global"]');
        if (!await isGlobalCheckbox.isChecked()) {
            await isGlobalCheckbox.check();
        }
        
        await page.click('button[type="submit"]');
        await page.waitForURL('**/vendors');
        
        // Click on the vendor
        await page.click('text=Test Vendor - Edit');
        
        // Click Edit button
        await page.click('button:has-text("Edit")');
        
        // Update the email
        await page.fill('input[name="customer_service_email"]', 'new@testvendor.com');
        await page.fill('input[name="customer_service_phone"]', '555-9999');
        
        // Submit
        await page.click('button[type="submit"]');
        
        // Verify update
        await expect(page.locator('text=updated successfully')).toBeVisible();
        await expect(page.locator('text=new@testvendor.com')).toBeVisible();
        await expect(page.locator('text=555-9999')).toBeVisible();
    });

    test('should verify vendor_relationships table no longer exists', async ({ page }) => {
        // This is a database-level test - we'll verify by checking that old routes don't exist
        // Try to access the old vendor-relationships route
        await page.goto('http://localhost:8080/locations/1/vendor-relationships');
        
        // Should get a 404 or redirect since the route no longer exists
        // The exact behavior depends on Laravel's routing, but it shouldn't work
        const url = page.url();
        expect(url).not.toContain('vendor-relationships');
    });
});

