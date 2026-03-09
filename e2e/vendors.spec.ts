import { test, expect, type Page } from './fixtures/auth';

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
 * Helper: create a vendor via the UI and return its ID.
 * Navigates to the vendor create form, fills the name, unchecks global,
 * submits, then clicks through to the show page to extract the ID.
 */
async function createVendor(
    page: Page,
    locationId: number,
    name: string,
    options: { website?: string; email?: string; phone?: string } = {},
): Promise<number> {
    await page.goto(`/vendors/create?location_id=${locationId}`);
    await page.getByLabel('Name *').fill(name);
    if (options.email) {
        await page.getByLabel('Customer Service Email').fill(options.email);
    }
    if (options.phone) {
        await page.getByLabel('Customer Service Phone').fill(options.phone);
    }
    if (options.website) {
        await page.getByLabel('Website').fill(options.website);
    }
    // Uncheck "Request Global Vendor Status" (checked by default) to create a local vendor
    const globalCheckbox = page.getByRole('checkbox', { name: /global/i });
    if (await globalCheckbox.isChecked()) {
        await globalCheckbox.uncheck();
    }
    await page.getByRole('button', { name: 'Create Vendor' }).click();
    await page.waitForURL(new RegExp(`/locations/${locationId}/vendors$`));

    // Click through to the vendor show page to extract the vendor ID
    await page.getByText(name, { exact: true }).first().click();
    await page.waitForURL(/\/vendors\/\d+/);
    const match = page.url().match(/\/vendors\/(\d+)/);
    if (!match) throw new Error(`Could not extract vendor ID from URL for "${name}"`);
    return Number(match[1]);
}

test.describe('Vendors CRUD', () => {
    let locationId: number;
    const locationName = `Vendors E2E ${Date.now()}`;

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

    test('vendors index page lists seeded global vendors', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/vendors`);
        await expect(
            page.getByRole('heading', { name: new RegExp(`Vendors.*${locationName}`, 'i') }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Create Vendor' }).first(),
        ).toBeVisible();
        // Seeded global vendors should be present (use table scope to avoid mobile card duplicates)
        const table = page.getByRole('table');
        await expect(table.getByText('AndyMark', { exact: true })).toBeVisible();
        await expect(table.getByText('Global').first()).toBeVisible();
    });

    test('can create a new local vendor', async ({ authenticatedPage: page }) => {
        const vendorName = `Test Vendor ${Date.now()}`;
        await page.goto(`/vendors/create?location_id=${locationId}`);
        await expect(page.getByRole('heading', { name: /create vendor/i })).toBeVisible();
        await page.getByLabel('Name *').fill(vendorName);
        await page.getByLabel('Customer Service Email').fill('cs@testvendor.com');
        await page.getByLabel('Customer Service Phone').fill('555-987-6543');
        await page.getByLabel('Website').fill('https://testvendor.com');

        // Uncheck "Request Global Vendor Status" to create a local vendor
        const globalCheckbox = page.getByRole('checkbox', { name: /global/i });
        if (await globalCheckbox.isChecked()) {
            await globalCheckbox.uncheck();
        }
        await page.getByRole('button', { name: 'Create Vendor' }).click();

        await page.waitForURL(new RegExp(`/locations/${locationId}/vendors$`));
        await expect(page.getByText('Local vendor created successfully.')).toBeVisible();
        const table = page.getByRole('table');
        await expect(table.getByText(vendorName)).toBeVisible();
        await expect(table.getByText('Local').first()).toBeVisible();
    });

    test('shows validation error for empty vendor name', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/vendors/create?location_id=${locationId}`);
        // Remove the HTML5 required attribute so server-side validation kicks in
        await page.locator('#name').evaluate((el) => el.removeAttribute('required'));
        // Uncheck global to enable the "Create Vendor" button text
        const globalCheckbox = page.getByRole('checkbox', { name: /global/i });
        if (await globalCheckbox.isChecked()) {
            await globalCheckbox.uncheck();
        }
        await page.getByRole('button', { name: 'Create Vendor' }).click();
        await expect(page.getByText('The name field is required.')).toBeVisible();
    });

    test('can view vendor details page', async ({ authenticatedPage: page }) => {
        const vendorName = `Detail Vendor ${Date.now()}`;
        const vendorId = await createVendor(page, locationId, vendorName, {
            email: 'detail@vendor.com',
            phone: '555-111-2222',
            website: 'https://detailvendor.com',
        });
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await expect(page.getByRole('heading', { name: new RegExp(vendorName) }).first()).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Global Vendor Information' })).toBeVisible();
        await expect(page.getByText('detail@vendor.com')).toBeVisible();
        await expect(page.getByText('https://detailvendor.com')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Edit' })).toBeVisible();
    });

    test('can edit a vendor', async ({ authenticatedPage: page }) => {
        const originalName = `Edit Target ${Date.now()}`;
        const vendorId = await createVendor(page, locationId, originalName);
        await page.goto(`/vendors/${vendorId}/edit?location_id=${locationId}`);
        await expect(page.getByRole('heading', { name: 'Edit Vendor' })).toBeVisible();
        await expect(page.getByLabel('Name *')).toHaveValue(originalName);

        const updatedName = `Updated ${originalName}`;
        await page.getByLabel('Name *').fill(updatedName);
        await page.getByLabel('Website').fill('https://updated-vendor.com');
        await page.getByRole('button', { name: 'Update Vendor' }).click();

        await page.waitForURL(/\/vendors\/\d+/);
        await expect(page.getByText('Vendor updated successfully.')).toBeVisible();
        await expect(page.getByRole('heading', { name: new RegExp(updatedName) }).first()).toBeVisible();
    });

    test('can delete a vendor via the edit page', async ({ authenticatedPage: page }) => {
        const vendorName = `Delete Target ${Date.now()}`;
        const vendorId = await createVendor(page, locationId, vendorName);
        await page.goto(`/vendors/${vendorId}/edit?location_id=${locationId}`);

        // Click "Delete Vendor" to open confirmation modal
        await page.getByRole('button', { name: 'Delete Vendor' }).click();

        // Confirm deletion in the modal
        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();
        await expect(
            modal.getByText('Are you sure you want to delete this vendor?'),
        ).toBeVisible();
        await modal.getByRole('button', { name: 'Delete Vendor' }).click();

        await page.waitForURL(new RegExp(`/locations/${locationId}/vendors$`), {
            timeout: 10_000,
        });
        await expect(page.getByText('Vendor deleted successfully.')).toBeVisible();
        await expect(page.getByText(vendorName)).not.toBeVisible();
    });

    test('cancel delete keeps vendor intact', async ({ authenticatedPage: page }) => {
        const vendorName = `Keep Target ${Date.now()}`;
        const vendorId = await createVendor(page, locationId, vendorName);
        await page.goto(`/vendors/${vendorId}/edit?location_id=${locationId}`);

        // Click "Delete Vendor" to open confirmation modal
        await page.getByRole('button', { name: 'Delete Vendor' }).click();
        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();

        // Cancel the deletion
        await modal.getByRole('button', { name: 'Cancel' }).click();
        await expect(modal).not.toBeVisible();

        // Verify we're still on the edit page
        await expect(page).toHaveURL(/\/vendors\/\d+\/edit/);
        await expect(page.getByRole('heading', { name: 'Edit Vendor' })).toBeVisible();
    });

    test('vendor show page displays items section', async ({
        authenticatedPage: page,
    }) => {
        const vendorName = `Items Section ${Date.now()}`;
        const vendorId = await createVendor(page, locationId, vendorName);
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await expect(
            page.getByRole('heading', { name: new RegExp(`Items from ${vendorName}`) }),
        ).toBeVisible();
        await expect(page.getByText('No items found from this vendor.')).toBeVisible();
    });

    test('cancel on create returns to vendor index', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/vendors/create?location_id=${locationId}`);
        await expect(page.getByRole('heading', { name: /create vendor/i })).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.waitForURL(new RegExp(`/locations/${locationId}/vendors$`), {
            timeout: 10_000,
        });
    });
});
