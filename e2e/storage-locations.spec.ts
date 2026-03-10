import { test, expect, type Page } from './fixtures/auth';

/**
 * E2E Tests: Storage Locations
 *
 * Covers CRUD for hierarchical storage locations within a location.
 *
 * Routes covered:
 *   StorageLocationController@index        GET   /locations/{loc}/storage-locations
 *   StorageLocationController@store        POST  /locations/{loc}/storage-locations
 *   StorageLocationController@update       PATCH /locations/{loc}/storage-locations/{sl}
 *   StorageLocationController@destroy      DELETE /locations/{loc}/storage-locations/{sl}
 *   StorageLocationController@reorder      POST  /locations/{loc}/storage-locations/reorder
 *   StorageLocationController@updateMode   PATCH /locations/{loc}/storage-location-mode
 *
 * Seeded users (all password: "Password123!"):
 *   e2e@example.com – test user created by global setup
 */

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

async function createLocation(page: Page, name: string): Promise<number> {
    await page.goto('/locations/create');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: /create location/i }).click();
    await page.waitForURL(/\/locations\/(\d+)/);
    const match = page.url().match(/\/locations\/(\d+)/);
    return Number(match![1]);
}

/**
 * Extract storage-location IDs from the Inertia page props.
 */
async function getStorageLocationIds(page: Page): Promise<{ id: number; name: string }[]> {
    return page.evaluate(() => {
        const appEl = document.getElementById('app');
        const vue = (appEl as any)?.__vue_app__;
        const pageStore = vue?.config?.globalProperties?.$page;
        if (pageStore?.props?.storageLocations) {
            const flatten = (locs: any[]): any[] => {
                const result: any[] = [];
                for (const l of locs) {
                    result.push({ id: l.id, name: l.name });
                    if (l.children) result.push(...flatten(l.children));
                }
                return result;
            };
            return flatten(pageStore.props.storageLocations);
        }
        const dataPage = appEl?.getAttribute('data-page');
        if (dataPage) {
            try {
                const parsed = JSON.parse(dataPage);
                const flatten = (locs: any[]): any[] => {
                    const result: any[] = [];
                    for (const l of locs) {
                        result.push({ id: l.id, name: l.name });
                        if (l.children) result.push(...flatten(l.children));
                    }
                    return result;
                };
                return flatten(parsed.props?.storageLocations || []);
            } catch { /* empty */ }
        }
        return [];
    });
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Storage Locations CRUD', () => {
    // Run serially — tests share a location and modify its storage locations.
    test.describe.configure({ mode: 'serial' });

    let locationId: number;

    test.beforeAll(async ({ browser }) => {
        const context = await browser.newContext();
        const page = await context.newPage();

        await page.goto('/login');
        await page.getByLabel('Email').fill('e2e@example.com');
        await page.getByLabel('Password').fill('Password123!');
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/(dashboard|locations|verify-email)/);

        if (page.url().includes('verify-email')) {
            await page.goto('/locations');
        }

        locationId = await createLocation(page, `SL Test Location ${Date.now()}`);
        await context.close();
    });

    // -----------------------------------------------------------------------
    // Index
    // -----------------------------------------------------------------------

    test('storage locations index page loads with empty state', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        await expect(page.getByRole('heading', { name: 'Storage Locations' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add Root Location' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Storage Location Mode', exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Storage Location Hierarchy' })).toBeVisible();
        await expect(
            page.getByText('No storage locations defined yet. Click "Add Root Location" to create one.'),
        ).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Create (root)
    // -----------------------------------------------------------------------

    test('can create a root storage location', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        await page.getByRole('button', { name: 'Add Root Location' }).click();

        // Add form appears
        await expect(page.getByText('Add New Storage Location')).toBeVisible();
        await expect(page.locator('#add-name')).toBeVisible();

        const name = `Root Shelf ${Date.now()}`;
        await page.locator('#add-name').fill(name);
        await page.getByRole('button', { name: 'Add', exact: true }).click();

        // Flash success
        await expect(
            page.getByText('Storage location created successfully.'),
        ).toBeVisible({ timeout: 10_000 });

        // Location appears in the tree
        await expect(page.getByText(name)).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Create (child)
    // -----------------------------------------------------------------------

    test('can create a child storage location', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        // Create a parent first
        const parentName = `Parent Bin ${Date.now()}`;
        await page.getByRole('button', { name: 'Add Root Location' }).click();
        await page.locator('#add-name').fill(parentName);
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('Storage location created successfully.')).toBeVisible({ timeout: 10_000 });

        // Click "+ Add Child" on the newly created parent (.first() to pick the desktop button)
        const parentRow = page.locator('div').filter({ hasText: parentName }).first();
        await parentRow.getByRole('button', { name: '+ Add Child' }).first().click();

        // Form should show parent context
        const childName = `Child Drawer ${Date.now()}`;
        await page.locator('#add-name').fill(childName);
        await page.getByRole('button', { name: 'Add', exact: true }).click();

        await expect(
            page.getByText('Storage location created successfully.'),
        ).toBeVisible({ timeout: 10_000 });

        // Child appears in the tree (use exact match to avoid matching the path string too)
        await expect(page.getByText(childName, { exact: true })).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Edit
    // -----------------------------------------------------------------------

    test('can edit a storage location name', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        // Create a location to edit
        const originalName = `Edit Target ${Date.now()}`;
        await page.getByRole('button', { name: 'Add Root Location' }).click();
        await page.locator('#add-name').fill(originalName);
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('Storage location created successfully.')).toBeVisible({ timeout: 10_000 });

        // Click Edit button for that location (.first() to pick the desktop button)
        const locationRow = page.locator('div').filter({ hasText: originalName }).first();
        await locationRow.getByRole('button', { name: 'Edit' }).first().click();

        // Inline edit form appears — clear and type new name
        const updatedName = `Renamed Target ${Date.now()}`;
        const editInput = page.getByRole('textbox').first();
        await editInput.clear();
        await editInput.fill(updatedName);

        await page.getByRole('button', { name: 'Save', exact: true }).click();

        await expect(
            page.getByText('Storage location updated successfully.'),
        ).toBeVisible({ timeout: 10_000 });
        await expect(page.getByText(updatedName)).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Cancel add form
    // -----------------------------------------------------------------------

    test('cancel button hides add form', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        await page.getByRole('button', { name: 'Add Root Location' }).click();
        await expect(page.getByText('Add New Storage Location')).toBeVisible();

        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByText('Add New Storage Location')).not.toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Delete
    // -----------------------------------------------------------------------

    test('can delete a leaf storage location', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        // Create a location to delete
        const deleteName = `Delete Me ${Date.now()}`;
        await page.getByRole('button', { name: 'Add Root Location' }).click();
        await page.locator('#add-name').fill(deleteName);
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('Storage location created successfully.')).toBeVisible({ timeout: 10_000 });

        // Accept the confirm dialog
        page.on('dialog', (dialog) => dialog.accept());

        // Click Delete on the location (.first() to pick the desktop button)
        const locationRow = page.locator('div').filter({ hasText: deleteName }).first();
        await locationRow.getByRole('button', { name: 'Delete' }).first().click();

        await expect(
            page.getByText('Storage location deleted successfully.'),
        ).toBeVisible({ timeout: 10_000 });
        await expect(page.getByText(deleteName)).not.toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Delete parent with children (prevented)
    // -----------------------------------------------------------------------

    test('cannot delete a storage location that has children', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        // Create parent
        const parentName = `Protected Parent ${Date.now()}`;
        await page.getByRole('button', { name: 'Add Root Location' }).click();
        await page.locator('#add-name').fill(parentName);
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('Storage location created successfully.')).toBeVisible({ timeout: 10_000 });

        // Create child under the parent (.first() to pick the desktop button)
        const parentRow = page.locator('div').filter({ hasText: parentName }).first();
        await parentRow.getByRole('button', { name: '+ Add Child' }).first().click();
        await page.locator('#add-name').fill(`Child of Protected ${Date.now()}`);
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('Storage location created successfully.')).toBeVisible({ timeout: 10_000 });

        // Accept the confirm dialog
        page.on('dialog', (dialog) => dialog.accept());

        // Try to delete the parent — should be rejected (.first() for desktop button)
        const parentRowAfter = page.locator('div').filter({ hasText: parentName }).first();
        await parentRowAfter.getByRole('button', { name: 'Delete' }).first().click();

        // Parent should still be visible after failed delete
        await page.waitForTimeout(1000);
        await expect(page.locator('span.font-medium').filter({ hasText: parentName })).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Mode update
    // -----------------------------------------------------------------------

    test('can change storage location mode', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        // Change mode to hierarchy
        await page.locator('select').first().selectOption('hierarchy');
        await page.getByRole('button', { name: 'Save Mode' }).click();

        await expect(
            page.getByText('Storage location mode updated.'),
        ).toBeVisible({ timeout: 10_000 });

        // Reload and verify it persisted
        await page.goto(`/locations/${locationId}/storage-locations`);
        await expect(page.locator('select').first()).toHaveValue('hierarchy');

        // Reset back to freeform
        await page.locator('select').first().selectOption('freeform');
        await page.getByRole('button', { name: 'Save Mode' }).click();
        await expect(
            page.getByText('Storage location mode updated.'),
        ).toBeVisible({ timeout: 10_000 });
    });

    // -----------------------------------------------------------------------
    // Validation: empty name
    // -----------------------------------------------------------------------

    test('shows validation error for empty name', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/storage-locations`);

        await page.getByRole('button', { name: 'Add Root Location' }).click();

        // Remove required attribute to test server-side validation
        await page.locator('#add-name').evaluate((el) => el.removeAttribute('required'));

        await page.getByRole('button', { name: 'Add', exact: true }).click();

        await expect(
            page.getByText('The name field is required.'),
        ).toBeVisible({ timeout: 10_000 });
    });
});
