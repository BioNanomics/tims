import { test, expect } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

/**
 * E2E tests for Bulk Item Import Validation
 *
 * Prerequisites:
 * - Database must be seeded with test data
 * - Location with ID 2 (Team Alpha) must exist
 * - User admin@tims.local must have admin access to location 2
 *
 * To seed test data, run: php artisan db:seed
 */

// Helper to create temp CSV file
function createTempCsv(filename: string, content: string): string {
    const tempPath = path.join('/tmp', filename);
    fs.writeFileSync(tempPath, content);
    return tempPath;
}

// Helper function to login
async function login(page: any) {
    await page.goto('http://localhost:8080/login');
    await page.waitForLoadState('networkidle');
    await page.fill('#email', 'admin@tims.local');
    await page.fill('#password', 'password');
    await page.click('button:has-text("Log in")');
    await page.waitForURL('**/dashboard');
    await page.waitForLoadState('networkidle');
}

// Helper to upload file and map columns
async function uploadAndMapFile(page: any, csvPath: string, locationId: number = 2) {
    await page.goto(`http://localhost:8080/locations/${locationId}/items/import`);
    await page.waitForLoadState('networkidle');

    // Find the file input element (may be hidden)
    const fileInput = page.locator('input[type="file"]');

    // Use setInputFiles which works even with hidden inputs
    await fileInput.setInputFiles(csvPath);

    // Wait for file to be shown and upload button enabled
    await page.waitForSelector('button:has-text("Upload & Continue"):not([disabled])', { timeout: 10000 });
    await page.click('button:has-text("Upload & Continue")');

    // Wait for Map Columns step
    await page.waitForSelector('h3:has-text("Map Columns")', { timeout: 15000 });
    await page.waitForLoadState('networkidle');

    // Wait for auto-mapping to complete
    await page.waitForTimeout(1000);
}

test.describe('Item Import Validation', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('validates all rows successfully with correct data', async ({ page }) => {
        // Create a valid CSV file
        const csvContent = `name,sku,price,quantity_on_hand,restock_threshold,consumable,notes
Valid Item 1,VALID-001,19.99,10,5,false,Test item 1
Valid Item 2,VALID-002,29.99,20,10,true,Test item 2
Valid Item 3,VALID-003,39.99,30,15,no,Test item 3`;
        const csvPath = createTempCsv('valid-import.csv', csvContent);

        await uploadAndMapFile(page, csvPath);

        // Save mappings and continue
        await page.click('button:has-text("Save & Continue")');

        // Wait for validation step
        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Check validation results
        await expect(page.locator('text=Valid Rows').locator('..').locator('.text-green-600')).toContainText('3');
        await expect(page.locator('text=Invalid Rows').locator('..').locator('div').first()).toContainText('0');

        // Check success message
        await expect(page.locator('text=All rows are valid!')).toBeVisible();

        // Progress bar should be 100%
        await expect(page.locator('text=100% valid')).toBeVisible();

        // Continue button should be enabled and say "Continue"
        await expect(page.locator('button:has-text("Continue")')).toBeEnabled();
    });

    test('detects missing required field - name', async ({ page }) => {
        // CSV with missing name in row 2
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item,SKU-001,19.99,10
,SKU-002,29.99,20
Another Valid Item,SKU-003,39.99,30`;
        const csvPath = createTempCsv('missing-name.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        // Wait for validation
        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Check validation results - 2 valid, 1 invalid
        await expect(page.locator('text=Valid Rows').locator('..').locator('.text-green-600')).toContainText('2');
        await expect(page.locator('.text-red-600').first()).toContainText('1');

        // Check error details
        await expect(page.locator('text=Errors Found')).toBeVisible();
        // Error message is "Name is required." in a table cell
        await expect(page.locator('table tbody')).toContainText('Name is required');

        // Row number should be 3 (0-indexed row 1 + 2 for header offset)
        await expect(page.locator('table tbody tr').first()).toContainText('3');

        // Button should say "Proceed with X valid rows"
        await expect(page.locator('button:has-text("Proceed with 2 valid rows")')).toBeVisible();
    });

    test('detects missing required field - quantity', async ({ page }) => {
        // CSV with missing quantity in row 2
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item,SKU-001,19.99,10
Missing Quantity Item,SKU-002,29.99,
Another Valid Item,SKU-003,39.99,30`;
        const csvPath = createTempCsv('missing-quantity.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        // Wait for validation
        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Check validation results
        await expect(page.locator('text=Valid Rows').locator('..').locator('.text-green-600')).toContainText('2');
        await expect(page.locator('.text-red-600').first()).toContainText('1');

        // Check error message
        await expect(page.locator('table tbody')).toContainText('Quantity is required');
    });

    test('detects invalid quantity type', async ({ page }) => {
        // CSV with invalid quantity (not a number)
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item,SKU-001,19.99,10
Invalid Qty Item,SKU-002,29.99,abc
Negative Qty Item,SKU-003,39.99,-5`;
        const csvPath = createTempCsv('invalid-quantity.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Should have 2 invalid rows
        await expect(page.locator('.text-red-600').first()).toContainText('2');

        // Check error messages - should contain the quantity validation error
        await expect(page.locator('table tbody')).toContainText('non-negative integer');
    });

    test('detects invalid price format', async ({ page }) => {
        // CSV with invalid price
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item,SKU-001,19.99,10
Invalid Price Item,SKU-002,not-a-price,20
Negative Price Item,SKU-003,-50.00,30`;
        const csvPath = createTempCsv('invalid-price.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Should detect invalid prices
        await expect(page.locator('.text-red-600').first()).toBeVisible();
        await expect(page.locator('table tbody')).toContainText('non-negative number');
    });

    test('detects invalid consumable value', async ({ page }) => {
        // CSV with invalid consumable value
        const csvContent = `name,sku,price,quantity_on_hand,consumable
Valid Item,SKU-001,19.99,10,true
Invalid Consumable Item,SKU-002,29.99,20,maybe
Another Valid,SKU-003,39.99,30,yes`;
        const csvPath = createTempCsv('invalid-consumable.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Should have 1 invalid row
        await expect(page.locator('.text-red-600').first()).toContainText('1');

        // Check error message - consumable validation
        await expect(page.locator('table tbody')).toContainText('true/false');
    });

    test('detects duplicate SKUs within import file', async ({ page }) => {
        // CSV with duplicate SKUs
        const csvContent = `name,sku,price,quantity_on_hand
First Item,DUP-SKU-001,19.99,10
Second Item,DUP-SKU-002,29.99,20
Third Item,DUP-SKU-001,39.99,30`;
        const csvPath = createTempCsv('duplicate-sku.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Should detect duplicate SKU
        await expect(page.locator('.text-red-600').first()).toContainText('1');

        // Check error message contains "Duplicate SKU"
        await expect(page.locator('table tbody')).toContainText('Duplicate SKU');
    });

    test('shows error count and allows proceeding with valid rows only', async ({ page }) => {
        // CSV with multiple errors
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item 1,SKU-001,19.99,10
,SKU-002,29.99,20
Valid Item 3,SKU-003,invalid,30
Valid Item 4,SKU-004,49.99,
Valid Item 5,SKU-005,59.99,50`;
        const csvPath = createTempCsv('multiple-errors.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Check total rows
        await expect(page.locator('text=Total Rows').locator('..').locator('div').first()).toContainText('5');

        // Check valid rows (should be 2: row 1 and row 5)
        await expect(page.locator('text=Valid Rows').locator('..').locator('.text-green-600')).toContainText('2');

        // Check invalid rows (should be 3: rows 2, 3, 4)
        await expect(page.locator('.text-red-600').first()).toContainText('3');

        // Button should show proceed option
        await expect(page.locator('button:has-text("Proceed with 2 valid rows")')).toBeEnabled();
    });

    test('can download error report', async ({ page }) => {
        // CSV with errors
        const csvContent = `name,sku,price,quantity_on_hand
Valid Item,SKU-001,19.99,10
,SKU-002,29.99,20`;
        const csvPath = createTempCsv('error-report-test.csv', csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Error report download link should be visible
        await expect(page.locator('text=Download Error Report')).toBeVisible();

        // Set up download handler
        const downloadPromise = page.waitForEvent('download');

        // Click download
        await page.click('text=Download Error Report');

        // Wait for download to complete
        const download = await downloadPromise;
        expect(download.suggestedFilename()).toContain('error');
    });

    test('imports only valid rows when proceeding with partial validation', async ({ page }) => {
        // CSV with mixed valid and invalid rows
        // Use unique names AND SKUs to avoid conflicts with existing items
        const timestamp = Date.now();
        const csvContent = `name,sku,price,quantity_on_hand
Import Test ${timestamp} A,PARTIAL-TEST-${timestamp}-A,19.99,10
,PARTIAL-TEST-${timestamp}-B,29.99,20
Import Test ${timestamp} C,PARTIAL-TEST-${timestamp}-C,39.99,30
Import Test ${timestamp} Invalid,PARTIAL-TEST-${timestamp}-D,not-a-price,40
Import Test ${timestamp} E,PARTIAL-TEST-${timestamp}-E,59.99,50`;
        const csvPath = createTempCsv(`partial-import-${timestamp}.csv`, csvContent);

        await uploadAndMapFile(page, csvPath);
        await page.click('button:has-text("Save & Continue")');

        // Wait for validation
        await page.waitForSelector('h3:has-text("Validate Data")');
        await page.waitForSelector('text=Validating your data...', { state: 'hidden', timeout: 10000 });

        // Verify we have 3 valid and 2 invalid rows
        await expect(page.locator('text=Valid Rows').locator('..').locator('.text-green-600')).toContainText('3');
        await expect(page.locator('.text-red-600').first()).toContainText('2');

        // Click proceed with valid rows only
        await page.click('button:has-text("Proceed with 3 valid rows")');

        // Wait for Preview step
        await page.waitForSelector('h3:has-text("Preview Import")', { timeout: 10000 });

        // Verify only 3 items are shown in preview (not 5)
        await expect(page.locator('text=Total Items').locator('..').locator('div').first()).toContainText('3');
        await expect(page.locator('text=New Items').locator('..').locator('div').first()).toContainText('3');

        // Verify the valid items are listed (check for unique timestamp part)
        await expect(page.locator('table')).toContainText(`Import Test ${timestamp} A`);
        await expect(page.locator('table')).toContainText(`Import Test ${timestamp} C`);
        await expect(page.locator('table')).toContainText(`Import Test ${timestamp} E`);

        // Verify invalid items are NOT in the preview
        await expect(page.locator('table')).not.toContainText(`Import Test ${timestamp} Invalid`);
        // The row with missing name shouldn't appear either (it has no name to show)

        // Execute the import
        await page.click('button:has-text("Confirm Import")');

        // Wait for Complete step
        await page.waitForSelector('h3:has-text("Import Completed")', { timeout: 15000 });

        // Verify results show 3 items created (look for the "Created" card with count)
        const createdCard = page.locator('.bg-green-50').filter({ hasText: 'Created' });
        await expect(createdCard.locator('.text-2xl')).toContainText('3');

        // Navigate to items list to verify only valid items were imported
        await page.click('text=View Items');
        await page.waitForSelector('h2:has-text("Items")', { timeout: 10000 });

        // Use search to find the imported items (the list may be paginated)
        // Search for our unique test items using the SKU prefix
        await page.fill('input[type="search"], input[placeholder*="Search"]', `PARTIAL-TEST-${timestamp}`);
        await page.waitForTimeout(500); // Wait for search debounce
        await page.keyboard.press('Enter');
        await page.waitForLoadState('networkidle');

        // Verify the valid items exist (should find 3 items with our test SKU prefix)
        await expect(page.locator(`text=Import Test ${timestamp} A`)).toBeVisible({ timeout: 10000 });
        await expect(page.locator(`text=Import Test ${timestamp} C`)).toBeVisible();
        await expect(page.locator(`text=Import Test ${timestamp} E`)).toBeVisible();

        // Verify invalid items do NOT exist in search results
        await expect(page.locator(`text=Import Test ${timestamp} Invalid`)).not.toBeVisible();

        // Clean up: delete the test items to avoid affecting other tests
        // Note: We leave this cleanup as manual since items will have unique timestamps
    });
});

