/**
 * E2E Tests: Item Import (CSV Wizard)
 *
 * Covers the multi-step CSV import wizard — from file upload through
 * column mapping, validation, preview, and execution.
 *
 * Routes covered:
 *   ItemImportController@index               GET    /locations/{location}/items/import
 *   ItemImportController@uploadFile           POST   /locations/{location}/items/import/upload
 *   ItemImportController@downloadTemplate     GET    /locations/{location}/items/import/template
 *   ItemImportController@parseFile            GET    /locations/{location}/items/import/{session}/parse
 *   ItemImportController@getSuggestedMappings GET    /locations/{location}/items/import/{session}/suggested-mappings
 *   ItemImportController@saveMapping          POST   /locations/{location}/items/import/{session}/mapping
 *   ItemImportController@validateData         GET    /locations/{location}/items/import/{session}/validate
 *   ItemImportController@previewImport        GET    /locations/{location}/items/import/{session}/preview
 *   ItemImportController@executeImport        POST   /locations/{location}/items/import/{session}/execute
 *   ItemImportController@downloadErrors       GET    /locations/{location}/items/import/{session}/errors
 *   ItemImportController@destroy              DELETE /locations/{location}/items/import/{session}
 *
 * Setup: Creates a location via the UI in beforeAll, then runs wizard
 * flows in serial order.
 */

import { test, expect } from './fixtures/auth';
import { type Page } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests share location state and must run in order.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const FIXTURES_DIR = path.resolve(__dirname, 'fixtures');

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
 * Upload a CSV fixture through the hidden file input and click "Upload & Continue".
 * Returns after the Map Columns step has loaded.
 */
async function uploadCsv(page: Page, locationId: number, csvFilename: string): Promise<void> {
    await page.goto(`/locations/${locationId}/items/import`);
    await page.locator('input[type="file"]').setInputFiles(
        path.join(FIXTURES_DIR, csvFilename),
    );
    // The file name should appear in the upload zone (use the upload area, not the active sessions alert)
    await expect(page.locator('.font-medium', { hasText: csvFilename })).toBeVisible();
    await page.getByRole('button', { name: 'Upload & Continue' }).click();
    // Wait for Map Columns heading
    await expect(page.getByRole('heading', { name: 'Map Columns' })).toBeVisible({ timeout: 15_000 });
}

/**
 * Accept the auto-suggested column mappings and click "Save & Continue".
 * Returns after the Validate step has loaded.
 */
async function acceptMappingsAndContinue(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Save & Continue' }).click();
    await expect(page.getByRole('heading', { name: 'Validate Data' })).toBeVisible({ timeout: 15_000 });
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Item Import (CSV Wizard)', () => {
    let locationId: number;
    const locationName = `Import E2E ${Date.now()}`;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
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

    // ── 1. Import page loads ─────────────────────────────────────────────
    test('import page loads with wizard and upload step', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/import`);

        // Page heading includes location name
        await expect(
            page.getByRole('heading', { name: new RegExp(`Import Items.*${locationName}`, 'i') }),
        ).toBeVisible();

        // Upload step heading
        await expect(
            page.getByRole('heading', { name: 'Upload Import File' }),
        ).toBeVisible();

        // Progress navigation shows all 5 steps
        const progressNav = page.getByRole('navigation', { name: 'Progress' });
        await expect(progressNav).toBeVisible();
        for (const step of ['Upload', 'Map Columns', 'Validate', 'Preview', 'Complete']) {
            await expect(progressNav.getByText(step)).toBeVisible();
        }

        // Upload zone is visible
        await expect(page.getByText('Click to upload or drag and drop')).toBeVisible();
        await expect(page.getByText('CSV or XLSX files up to 5MB')).toBeVisible();

        // Upload button starts disabled
        const uploadButton = page.getByRole('button', { name: 'Upload & Continue' });
        await expect(uploadButton).toBeDisabled();

        // Available Fields section present with required Name field
        await expect(page.getByRole('heading', { name: 'Available Fields' })).toBeVisible();
        await expect(page.getByText('* Required fields')).toBeVisible();
    });

    // ── 2. Download CSV template ─────────────────────────────────────────
    test('can download CSV template', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/items/import`);

        const downloadPromise = page.waitForEvent('download');
        await page.getByRole('button', { name: 'Download Template' }).click();
        const download = await downloadPromise;

        expect(download.suggestedFilename()).toBe('item-import-template.csv');
    });

    // ── 3. Upload a CSV file ─────────────────────────────────────────────
    test('can upload a CSV file and proceed to mapping step', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/import`);

        // Select the file
        await page.locator('input[type="file"]').setInputFiles(
            path.join(FIXTURES_DIR, 'import-valid.csv'),
        );

        // File info should appear in the upload zone
        await expect(page.locator('.font-medium', { hasText: 'import-valid.csv' })).toBeVisible();

        // Remove file button should be available
        await expect(page.getByRole('button', { name: 'Remove file' })).toBeVisible();

        // Upload & Continue should be enabled
        const uploadButton = page.getByRole('button', { name: 'Upload & Continue' });
        await expect(uploadButton).toBeEnabled();

        // Click upload
        await uploadButton.click();

        // Should advance to Map Columns step
        await expect(
            page.getByRole('heading', { name: 'Map Columns' }),
        ).toBeVisible({ timeout: 15_000 });
    });

    // ── 4. Column mapping step displays correctly ────────────────────────
    test('column mapping step shows headers and auto-suggests mappings', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-valid.csv');

        // Description text
        await expect(
            page.getByText(/match each column from your file/i),
        ).toBeVisible();

        // Mapping table should show CSV headers as rows
        const table = page.locator('table');
        await expect(table).toBeVisible();

        // Column headers in the table
        await expect(table.getByRole('columnheader', { name: 'File Column' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Sample Values' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Map To Field' })).toBeVisible();

        // Each CSV header should appear in the "File Column" column
        for (const header of ['name', 'sku', 'quantity_on_hand', 'price', 'cost']) {
            await expect(table.getByRole('cell', { name: header, exact: true })).toBeVisible();
        }

        // Sample values should be visible
        await expect(table.getByText('Import Item Alpha')).toBeVisible();
        await expect(table.getByText('IMP-001')).toBeVisible();

        // Auto-suggested mappings should be pre-selected
        // (The system auto-maps name→Name, sku→SKU, etc.)
        const comboboxes = table.getByRole('combobox');
        const count = await comboboxes.count();
        expect(count).toBe(5); // One per CSV column

        // Save & Continue should be enabled with valid mappings
        await expect(
            page.getByRole('button', { name: 'Save & Continue' }),
        ).toBeEnabled();
    });

    // ── 5. Validation step — all rows valid ──────────────────────────────
    test('validation step shows all rows valid for clean CSV', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-valid.csv');
        await acceptMappingsAndContinue(page);

        // Summary cards
        await expect(page.getByText('Total Rows', { exact: true })).toBeVisible();
        await expect(page.getByText('Valid Rows', { exact: true })).toBeVisible();
        await expect(page.getByText('Invalid Rows', { exact: true })).toBeVisible();

        // All 3 rows should be valid
        await expect(page.getByText('All rows are valid!')).toBeVisible({ timeout: 10_000 });

        // Continue button should be available (not "Proceed with N valid rows")
        await expect(
            page.getByRole('button', { name: 'Continue' }),
        ).toBeEnabled();
    });

    // ── 6. Preview step — shows items to import ──────────────────────────
    test('preview step shows new items to create', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-valid.csv');
        await acceptMappingsAndContinue(page);

        // Click Continue to go to Preview
        await page.getByRole('button', { name: 'Continue' }).click();
        await expect(
            page.getByRole('heading', { name: 'Preview Import' }),
        ).toBeVisible({ timeout: 15_000 });

        // Summary cards
        await expect(page.getByText('Total Items', { exact: true })).toBeVisible();
        await expect(page.getByText('New Items', { exact: true })).toBeVisible();

        // New Items table with our CSV data
        await expect(
            page.getByRole('heading', { name: 'New Items to Create' }),
        ).toBeVisible();

        const table = page.locator('table');
        await expect(table.getByText('Import Item Alpha')).toBeVisible();
        await expect(table.getByText('Import Item Beta')).toBeVisible();
        await expect(table.getByText('Import Item Gamma')).toBeVisible();

        // Confirm Import button should be present and enabled
        await expect(
            page.getByRole('button', { name: 'Confirm Import' }),
        ).toBeEnabled();
    });

    // ── 7. Execute import creates items ──────────────────────────────────
    test('executing import creates items and shows success', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-valid.csv');
        await acceptMappingsAndContinue(page);

        // Continue through validation
        await page.getByRole('button', { name: 'Continue' }).click();
        await expect(
            page.getByRole('heading', { name: 'Preview Import' }),
        ).toBeVisible({ timeout: 15_000 });

        // Confirm the import
        await page.getByRole('button', { name: 'Confirm Import' }).click();

        // Should reach the Complete step
        await expect(
            page.getByRole('heading', { name: /import completed successfully/i }),
        ).toBeVisible({ timeout: 15_000 });

        // Results summary
        await expect(page.getByText('Created')).toBeVisible();
        await expect(page.getByText('Updated')).toBeVisible();
        await expect(page.getByText('Skipped')).toBeVisible();
        await expect(page.getByText('Failed')).toBeVisible();

        // "View Items" and "Start New Import" buttons
        await expect(page.getByRole('button', { name: 'View Items' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Start New Import' })).toBeVisible();

        // Navigate to items index and verify items were actually created
        await page.getByRole('button', { name: 'View Items' }).click();
        await page.waitForURL(/\/locations\/\d+\/items/);

        await expect(page.getByText('Import Item Alpha').first()).toBeVisible();
        await expect(page.getByText('Import Item Beta').first()).toBeVisible();
        await expect(page.getByText('Import Item Gamma').first()).toBeVisible();
    });

    // ── 8. Validation with errors — shows error table ────────────────────
    test('validation step shows errors for invalid CSV data', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-with-errors.csv');
        await acceptMappingsAndContinue(page);

        // Wait for validation to complete
        await expect(page.getByText('Invalid Rows', { exact: true })).toBeVisible({ timeout: 15_000 });

        // Should show errors detected
        await expect(page.getByRole('heading', { name: 'Errors Found' })).toBeVisible();

        // Error table with Row / Field / Error columns
        const errorTable = page.locator('table');
        await expect(errorTable.getByRole('columnheader', { name: 'Row' })).toBeVisible();
        await expect(errorTable.getByRole('columnheader', { name: 'Field' })).toBeVisible();
        await expect(errorTable.getByRole('columnheader', { name: 'Error' })).toBeVisible();

        // Should have at least the "Name is required" and "Category does not exist" errors
        await expect(errorTable.getByText(/name is required/i)).toBeVisible();
        await expect(errorTable.getByText(/does not exist/i)).toBeVisible();

        // "Download Error Report" button should be visible
        await expect(
            page.getByRole('button', { name: 'Download Error Report' }),
        ).toBeVisible();

        // "Proceed with N valid rows" button for partial import
        await expect(
            page.getByRole('button', { name: /proceed with \d+ valid row/i }),
        ).toBeVisible();
    });

    // ── 9. Download error report ─────────────────────────────────────────
    test('can download validation error report', async ({
        authenticatedPage: page,
    }) => {
        await uploadCsv(page, locationId, 'import-with-errors.csv');
        await acceptMappingsAndContinue(page);

        // Wait for validation errors to appear
        await expect(page.getByRole('heading', { name: 'Errors Found' })).toBeVisible({ timeout: 15_000 });

        const downloadPromise = page.waitForEvent('download');
        await page.getByRole('button', { name: 'Download Error Report' }).click();
        const download = await downloadPromise;

        expect(download.suggestedFilename()).toMatch(/^import-errors-.*\.csv$/);
    });

    // ── 10. Cancel / navigate back from import ───────────────────────────
    test('cancel button navigates back to items list', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/import`);
        await expect(
            page.getByRole('heading', { name: 'Upload Import File' }),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.waitForURL(/\/locations\/\d+\/items/);

        // Should be on the items index page
        await expect(page.getByRole('heading', { name: /items/i })).toBeVisible();
    });
});
