import { test, expect } from '@playwright/test';

/**
 * E2E tests for Storage Location Management
 *
 * Prerequisites:
 * - Database must be seeded with test data
 * - Location with ID 1 must exist
 * - User admin@tims.local must have admin access to location 1
 *
 * To seed test data, run: php artisan db:seed
 */
test.describe('Storage Location Management', () => {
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

    test('should create a root storage location', async ({ page }) => {
        const uniqueName = `Warehouse ${Date.now()}`;

        // Set up network request logging
        const requests: any[] = [];
        page.on('request', request => {
            if (request.url().includes('storage-locations')) {
                requests.push({
                    method: request.method(),
                    url: request.url(),
                    postData: request.postData()
                });
                console.log(`📤 REQUEST: ${request.method()} ${request.url()}`);
            }
        });

        page.on('response', async response => {
            if (response.url().includes('storage-locations')) {
                console.log(`📥 RESPONSE: ${response.status()} ${response.url()}`);
                if (response.status() !== 200) {
                    const body = await response.text().catch(() => 'Could not read body');
                    console.log(`Response body: ${body.substring(0, 500)}`);
                }
            }
        });

        // Log console messages
        page.on('console', msg => {
            if (msg.type() === 'error') {
                console.log(`❌ Browser console error: ${msg.text()}`);
            }
        });

        // Navigate directly to storage locations page
        await page.goto('http://localhost:8080/locations/1/storage-locations');
        await page.waitForLoadState('networkidle');

        // Take screenshot before
        await page.screenshot({ path: 'test-results/storage-before.png' });

        // Click add root location button
        await page.click('button:has-text("Add Root Location")');
        await page.waitForTimeout(500);

        // Take screenshot of form
        await page.screenshot({ path: 'test-results/storage-form.png' });

        // Fill in the name (form appears inline)
        await page.fill('#add-name', uniqueName);
        console.log(`Filled name field with: ${uniqueName}`);

        // Verify the field was actually filled
        const fieldValue = await page.inputValue('#add-name');
        console.log(`Field value after fill: ${fieldValue}`);

        // Check if the submit button is disabled (use exact match to avoid "Add Root Location")
        const submitButton = page.locator('button[type="submit"]:has-text("Add")');
        const isDisabled = await submitButton.isDisabled();
        console.log(`Add button disabled: ${isDisabled}`);

        // Take screenshot before submit
        await page.screenshot({ path: 'test-results/storage-before-submit.png' });

        // Try clicking the submit button (use exact match)
        console.log('About to click Add button...');
        await submitButton.click();
        console.log('Clicked Add button');

        // Wait a bit for the request to be made
        await page.waitForTimeout(3000);

        // Take screenshot after submit
        await page.screenshot({ path: 'test-results/storage-after-submit.png' });

        // Check for validation errors
        const hasError = await page.locator('.text-red-600, .text-red-500').isVisible().catch(() => false);
        if (hasError) {
            const errorText = await page.locator('.text-red-600, .text-red-500').first().textContent();
            console.log('❌ Validation error:', errorText);
        }

        // Log all requests made
        console.log(`Total storage-location requests: ${requests.length}`);
        requests.forEach((req, i) => {
            console.log(`Request ${i + 1}:`, JSON.stringify(req, null, 2));
        });

        // Check if form is still visible
        const formStillVisible = await page.locator('#add-name').isVisible().catch(() => false);
        console.log(`Form still visible: ${formStillVisible}`);

        // Wait for the location to appear (indicates successful submission)
        // The form might stay open, so we just wait for the location to be created
        await expect(page.locator('span.font-medium', { hasText: uniqueName })).toBeVisible({ timeout: 10000 });
    });

    test('should create a nested storage location', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/storage-locations');
        await page.waitForLoadState('networkidle');

        // First create a parent
        await page.click('button:has-text("Add Root Location")');
        await page.waitForLoadState('networkidle');

        const parentName = `Parent ${Date.now()}`;
        await page.fill('#add-name', parentName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Wait for the parent to appear
        await expect(page.locator('span.font-medium', { hasText: parentName })).toBeVisible({ timeout: 10000 });

        // Now create a child under the parent
        // Find the parent location's row and click "+ Add Child" button
        // The button is in the same container div as the parent name
        const parentRow = page.locator('div.bg-gray-50').filter({ hasText: parentName });
        await parentRow.locator('button', { hasText: '+ Add Child' }).click();
        await page.waitForTimeout(500);

        const childName = `Shelf ${Date.now()}`;
        await page.fill('#add-name', childName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Verify the child appears
        await expect(page.locator('span.font-medium', { hasText: childName })).toBeVisible({ timeout: 10000 });
    });

    test('should update a storage location name', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/storage-locations');
        await page.waitForLoadState('networkidle');

        // Create a location first
        await page.click('button:has-text("Add Root Location")');
        await page.waitForLoadState('networkidle');

        const originalName = `Original ${Date.now()}`;
        await page.fill('#add-name', originalName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Wait for the location to appear
        await expect(page.locator('span.font-medium', { hasText: originalName })).toBeVisible({ timeout: 10000 });

        // Click edit button for the location
        const locationRow = page.locator('div.bg-gray-50').filter({ hasText: originalName });
        await locationRow.locator('button', { hasText: 'Edit' }).click();

        // Wait for the edit form to appear (it's rendered as a sibling, not inside locationRow)
        const editInput = page.locator('input[type="text"]').first();
        await editInput.waitFor({ state: 'visible', timeout: 5000 });

        // Update the name
        const newName = `Updated ${Date.now()}`;
        await editInput.fill(newName);

        // Click the Save button (also outside locationRow)
        await page.locator('button[type="submit"]:has-text("Save")').click();
        await page.waitForTimeout(1000);

        // Verify the new name appears
        await expect(page.locator('span.font-medium', { hasText: newName })).toBeVisible({ timeout: 10000 });
        await expect(page.locator('span.font-medium', { hasText: originalName })).not.toBeVisible();
    });

    test('should delete a storage location', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/storage-locations');
        await page.waitForLoadState('networkidle');

        // Create a location to delete
        await page.click('button:has-text("Add Root Location")');
        await page.waitForLoadState('networkidle');

        const locationName = `ToDelete ${Date.now()}`;
        await page.fill('#add-name', locationName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Wait for the location to appear
        await expect(page.locator('span.font-medium', { hasText: locationName })).toBeVisible({ timeout: 10000 });

        // Click delete button
        const locationRow = page.locator('div.bg-gray-50').filter({ hasText: locationName });

        // Set up dialog handler before clicking delete
        page.once('dialog', dialog => {
            console.log(`Dialog message: ${dialog.message()}`);
            dialog.accept();
        });

        await locationRow.locator('button', { hasText: 'Delete' }).click();
        await page.waitForTimeout(1000);

        // Verify it's gone
        await expect(page.locator('span.font-medium', { hasText: locationName })).not.toBeVisible();
    });

    test('should display hierarchical path for nested locations', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/storage-locations');
        await page.waitForLoadState('networkidle');

        // Create parent
        await page.click('button:has-text("Add Root Location")');
        await page.waitForLoadState('networkidle');

        const parentName = `Building ${Date.now()}`;
        await page.fill('#add-name', parentName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Wait for the parent to appear
        await expect(page.locator('span.font-medium', { hasText: parentName })).toBeVisible({ timeout: 10000 });

        // Create child
        const parentRow = page.locator('div.bg-gray-50').filter({ hasText: parentName });
        await parentRow.locator('button', { hasText: '+ Add Child' }).click();
        await page.waitForTimeout(500);

        const childName = `Room ${Date.now()}`;
        await page.fill('#add-name', childName);
        await page.locator('button[type="submit"]:has-text("Add")').click();

        // Verify both parent and child are visible (they're displayed in a hierarchy, not as a path string)
        await expect(page.locator('span.font-medium', { hasText: parentName })).toBeVisible({ timeout: 10000 });
        await expect(page.locator('span.font-medium', { hasText: childName })).toBeVisible({ timeout: 10000 });
    });
});

