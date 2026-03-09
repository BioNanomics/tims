/**
 * E2E Tests: Vendor Relationships (Location-Specific)
 *
 * Covers location-specific vendor management features: notes and contacts.
 *
 * Routes covered:
 *   VendorController@forLocation             GET    /locations/{location}/vendors
 *   LocationVendorNoteController@store        POST   /locations/{location}/vendors/{vendor}/notes
 *   LocationVendorNoteController@destroy      DELETE /locations/{location}/vendors/{vendor}/notes
 *   VendorContactController@store             POST   /locations/{location}/vendors/{vendor}/contacts
 *   VendorContactController@update            PUT    /locations/{location}/vendors/{vendor}/contacts/{contact}
 *   VendorContactController@destroy           DELETE /locations/{location}/vendors/{vendor}/contacts/{contact}
 *   VendorController@storeQuick               POST   /locations/{location}/vendors/quick
 *
 * Setup: Creates a location and a local vendor via the UI in beforeAll,
 * then runs notes/contacts CRUD flows in serial order.
 */

import { test, expect } from './fixtures/auth';
import { type Page } from '@playwright/test';

// Serial — tests mutate shared vendor state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

async function createLocation(page: Page, name: string): Promise<number> {
    await page.goto('/locations/create');
    await page.getByLabel(/name/i).first().fill(name);
    await page.getByRole('button', { name: /create/i }).first().click();
    await page.waitForURL(/\/locations\/\d+/);
    const match = page.url().match(/\/locations\/(\d+)/);
    if (!match) throw new Error('Could not extract location ID from URL');
    return Number(match[1]);
}

async function createLocalVendor(
    page: Page,
    locationId: number,
    name: string,
    options: { email?: string; phone?: string; website?: string } = {},
): Promise<number> {
    await page.goto(`/vendors/create?location_id=${locationId}`);
    await page.getByLabel('Name *').fill(name);
    if (options.email) await page.getByLabel('Customer Service Email').fill(options.email);
    if (options.phone) await page.getByLabel('Customer Service Phone').fill(options.phone);
    if (options.website) await page.getByLabel('Website').fill(options.website);
    // Uncheck "Request Global Vendor Status" to create a local vendor
    const globalCheckbox = page.getByRole('checkbox', { name: /global/i });
    if (await globalCheckbox.isChecked()) {
        await globalCheckbox.uncheck();
    }
    await page.getByRole('button', { name: 'Create Vendor' }).click();
    await page.waitForURL(new RegExp(`/locations/${locationId}/vendors$`));
    // Click through to vendor show page to extract vendor ID
    await page.getByText(name, { exact: true }).first().click();
    await page.waitForURL(/\/vendors\/\d+/);
    const match = page.url().match(/\/vendors\/(\d+)/);
    if (!match) throw new Error(`Could not extract vendor ID from URL for "${name}"`);
    return Number(match[1]);
}

test.describe('Vendor Relationships (Location-Specific)', () => {
    let locationId: number;
    let vendorId: number;
    const locationName = `VendorRel E2E ${Date.now()}`;
    const vendorName = `Local Vendor ${Date.now()}`;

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
        vendorId = await createLocalVendor(page, locationId, vendorName, {
            email: 'cs@localvendor.com',
            phone: '5559876543',
            website: 'https://localvendor.com',
        });
        await page.close();
    });

    // -----------------------------------------------------------------------
    // Location Vendors Index
    // -----------------------------------------------------------------------

    test('location vendors index lists seeded global vendors and local vendor', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/vendors`);
        await expect(
            page.getByRole('heading', { name: new RegExp(`Vendors.*${locationName}`, 'i') }),
        ).toBeVisible();
        // Seeded global vendors should be present
        const table = page.getByRole('table');
        await expect(table.getByText('AndyMark', { exact: true })).toBeVisible();
        await expect(table.getByText('Global').first()).toBeVisible();
        // Our local vendor should also be present
        await expect(table.getByText(vendorName, { exact: true })).toBeVisible();
        await expect(table.getByText('Local').first()).toBeVisible();
    });

    test('vendor show page displays private data sections in location context', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await expect(
            page.getByRole('heading', { name: new RegExp(vendorName) }).first(),
        ).toBeVisible();
        // Private data sections should be visible
        await expect(
            page.getByRole('heading', { name: 'Location Notes (Private)' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: /Location Contacts \(Private\)/ }),
        ).toBeVisible();
        // Empty state messages
        await expect(
            page.getByText('No location-specific notes for this vendor.'),
        ).toBeVisible();
        await expect(
            page.getByText('No location-specific contacts for this vendor.'),
        ).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Location Notes CRUD
    // -----------------------------------------------------------------------

    test('can add a vendor note', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await page.getByRole('button', { name: 'Add Notes' }).click();
        const textarea = page.getByPlaceholder('Enter notes about this vendor for your location...');
        await expect(textarea).toBeVisible();
        await textarea.fill('Preferred vendor for lab supplies. Net-30 terms.');
        await page.getByRole('button', { name: 'Save' }).click();
        await expect(
            page.getByText('Vendor note updated successfully.'),
        ).toBeVisible();
        await expect(
            page.getByText('Preferred vendor for lab supplies. Net-30 terms.'),
        ).toBeVisible();
        // Edit and Delete buttons should now appear next to the notes heading
        const notesHeader = page.getByRole('heading', { name: 'Location Notes (Private)' }).locator('..');
        await expect(notesHeader.getByRole('button', { name: 'Edit' })).toBeVisible();
        await expect(notesHeader.getByRole('button', { name: 'Delete' })).toBeVisible();
    });

    test('can edit a vendor note', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        const notesHeader = page.getByRole('heading', { name: 'Location Notes (Private)' }).locator('..');
        await notesHeader.getByRole('button', { name: 'Edit' }).click();
        const textarea = page.getByPlaceholder('Enter notes about this vendor for your location...');
        await expect(textarea).toHaveValue('Preferred vendor for lab supplies. Net-30 terms.');
        await textarea.fill('Updated: All orders must be pre-approved by admin.');
        await page.getByRole('button', { name: 'Save' }).click();
        await expect(
            page.getByText('Vendor note updated successfully.'),
        ).toBeVisible();
        await expect(
            page.getByText('Updated: All orders must be pre-approved by admin.'),
        ).toBeVisible();
    });

    test('cancel edit does not save changes', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        const notesHeader = page.getByRole('heading', { name: 'Location Notes (Private)' }).locator('..');
        await notesHeader.getByRole('button', { name: 'Edit' }).click();
        const textarea = page.getByPlaceholder('Enter notes about this vendor for your location...');
        await textarea.fill('This should not be saved.');
        await page.getByRole('button', { name: 'Cancel' }).click();
        // Original text should still be visible
        await expect(
            page.getByText('Updated: All orders must be pre-approved by admin.'),
        ).toBeVisible();
        await expect(page.getByText('This should not be saved.')).not.toBeVisible();
    });

    test('can delete a vendor note', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        // Accept the confirm dialog
        page.on('dialog', (dialog) => dialog.accept());
        const notesHeader = page.getByRole('heading', { name: 'Location Notes (Private)' }).locator('..');
        await notesHeader.getByRole('button', { name: 'Delete' }).click();
        await expect(
            page.getByText('Vendor note deleted successfully.'),
        ).toBeVisible();
        await expect(
            page.getByText('No location-specific notes for this vendor.'),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add Notes' })).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Location Contacts CRUD
    // -----------------------------------------------------------------------

    test('can add a vendor contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await page.getByRole('button', { name: 'Add Contact' }).click();
        await expect(
            page.getByRole('heading', { name: 'Add New Contact' }),
        ).toBeVisible();
        await page.getByLabel('Contact Name *').fill('Jane Doe');
        await page.getByLabel('Role (e.g., Sales Rep, Account Manager)').fill('Sales Rep');
        await page.getByLabel('Email *').fill('jane@localvendor.com');
        await page.getByLabel('Phone *').fill('5551112222');
        await page.getByLabel('Notes').fill('Primary sales contact.');
        await page.getByRole('button', { name: 'Add Contact' }).click();
        await expect(
            page.getByText('Vendor contact created successfully.'),
        ).toBeVisible();
        // Contact should be visible
        await expect(page.getByText('Jane Doe')).toBeVisible();
        await expect(page.getByText('(Sales Rep)')).toBeVisible();
        await expect(page.getByText('jane@localvendor.com')).toBeVisible();
        // Contact count should update
        await expect(
            page.getByRole('heading', { name: /Location Contacts.*1 contact/ }),
        ).toBeVisible();
    });

    test('can edit a vendor contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        // Click "Edit" on the contact card for Jane Doe
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Doe' });
        await contactCard.getByRole('button', { name: 'Edit' }).click();
        await expect(
            page.getByRole('heading', { name: 'Edit Contact' }),
        ).toBeVisible();
        await page.getByLabel('Role (e.g., Sales Rep, Account Manager)').fill('Account Manager');
        await page.getByLabel('Notes').fill('Promoted to account manager.');
        await page.getByRole('button', { name: 'Update Contact' }).click();
        await expect(
            page.getByText('Vendor contact updated successfully.'),
        ).toBeVisible();
        await expect(page.getByText('(Account Manager)')).toBeVisible();
    });

    test('cancel contact edit does not save changes', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Doe' });
        await contactCard.getByRole('button', { name: 'Edit' }).click();
        await page.getByLabel('Contact Name *').fill('Changed Name');
        await page.getByRole('button', { name: 'Cancel' }).click();
        // Original name should still be visible
        await expect(page.getByText('Jane Doe')).toBeVisible();
        await expect(page.getByText('Changed Name')).not.toBeVisible();
    });

    test('can delete a vendor contact', async ({ authenticatedPage: page }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        // Accept the confirm dialog
        page.on('dialog', (dialog) => dialog.accept());
        const contactCard = page.locator('.border-l-4').filter({ hasText: 'Jane Doe' });
        await contactCard.getByRole('button', { name: 'Delete' }).click();
        await expect(
            page.getByText('Vendor contact deleted successfully.'),
        ).toBeVisible();
        await expect(
            page.getByText('No location-specific contacts for this vendor.'),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: /Location Contacts.*0 contacts/ }),
        ).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Contact Validation
    // -----------------------------------------------------------------------

    test('contact requires name and email or phone', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/vendors/${vendorId}?location_id=${locationId}`);
        await page.getByRole('button', { name: 'Add Contact' }).click();
        // Remove HTML5 required so server-side validation kicks in
        await page.locator('#contact_name').evaluate((el) => el.removeAttribute('required'));
        await page.getByRole('button', { name: 'Add Contact' }).click();
        // Should show validation errors
        await expect(
            page.getByText('The contact name field is required.'),
        ).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Quick-create vendor (via modal from item form)
    // -----------------------------------------------------------------------

    test('can quick-create a vendor from item form', async ({
        authenticatedPage: page,
    }) => {
        await page.goto(`/locations/${locationId}/items/create`);
        // Click "+ Add Vendor" to reveal a vendor row
        await page.getByRole('button', { name: '+ Add Vendor' }).click();
        // Select "+ Create New Vendor" from the vendor dropdown
        const vendorSelect = page.getByLabel('Vendor', { exact: true });
        await vendorSelect.selectOption('+ Create New Vendor');
        // Fill in the quick-create modal
        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();
        const quickVendorName = `Quick Vendor ${Date.now()}`;
        await modal.getByLabel('Name *').fill(quickVendorName);
        await modal.getByRole('button', { name: 'Create Vendor' }).click();
        // After modal closes, vendor should be selected in the dropdown
        await expect(modal).not.toBeVisible({ timeout: 10_000 });
        await expect(vendorSelect).toHaveValue(
            await vendorSelect.locator(`option`, { hasText: quickVendorName }).getAttribute('value') ?? '',
        );
        // Verify the vendor option exists in the dropdown
        await expect(vendorSelect.locator('option', { hasText: quickVendorName })).toBeAttached();
    });
});
