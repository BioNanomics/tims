import { test, expect, type Page } from './fixtures/auth';

/**
 * Helper: create a location via the UI and return its show-page URL.
 */
async function createLocation(page: Page, name: string): Promise<string> {
    await page.goto('/locations/create');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: /create location/i }).click();

    // Should redirect to the show page for the new location
    await page.waitForURL(/\/locations\/\d+/);
    return page.url();
}

test.describe('Location Show / Edit / Delete', () => {
    test('show page displays location info', async ({ authenticatedPage: page }) => {
        const locationName = `Show Test ${Date.now()}`;
        await createLocation(page, locationName);

        // Location name appears as heading
        await expect(page.getByRole('heading', { name: locationName })).toBeVisible();

        // Quick Actions section is present
        await expect(page.getByText('Quick Actions')).toBeVisible();

        // Items link is visible in Quick Actions
        await expect(page.getByRole('link', { name: 'Items' })).toBeVisible();
    });

    test('show page has Edit and Delete buttons for owner', async ({ authenticatedPage: page }) => {
        const locationName = `Buttons Test ${Date.now()}`;
        await createLocation(page, locationName);

        // Edit button should be visible (desktop or mobile variant)
        const editButton = page.getByRole('link', { name: /^edit$/i }).or(
            page.getByRole('link', { name: /edit location/i }),
        );
        await expect(editButton.first()).toBeVisible();

        // Delete button should be visible
        const deleteButton = page.getByRole('button', { name: /^delete$/i }).or(
            page.getByRole('button', { name: /delete location/i }),
        );
        await expect(deleteButton.first()).toBeVisible();
    });

    test('edit form loads with current values', async ({ authenticatedPage: page }) => {
        const locationName = `Edit Load ${Date.now()}`;
        await createLocation(page, locationName);

        // Navigate to edit page
        const editLink = page.getByRole('link', { name: /^edit$/i }).or(
            page.getByRole('link', { name: /edit location/i }),
        );
        await editLink.first().click();
        await page.waitForURL(/\/locations\/\d+\/edit/);

        // Heading
        await expect(page.getByRole('heading', { name: 'Edit Location' })).toBeVisible();

        // Name field should be pre-filled
        await expect(page.getByLabel('Name')).toHaveValue(locationName);

        // Save Changes and Cancel buttons
        await expect(page.getByRole('button', { name: /save changes/i })).toBeVisible();
        await expect(page.getByRole('link', { name: /cancel/i })).toBeVisible();
    });

    test('can update location name and see success flash', async ({ authenticatedPage: page }) => {
        const originalName = `Update Test ${Date.now()}`;
        await createLocation(page, originalName);

        // Navigate to edit
        const editLink = page.getByRole('link', { name: /^edit$/i }).or(
            page.getByRole('link', { name: /edit location/i }),
        );
        await editLink.first().click();
        await page.waitForURL(/\/locations\/\d+\/edit/);

        // Update the name
        const updatedName = `Updated ${Date.now()}`;
        const nameInput = page.getByLabel('Name');
        await nameInput.clear();
        await nameInput.fill(updatedName);

        await page.getByRole('button', { name: /save changes/i }).click();

        // Should redirect to show page with success flash
        await page.waitForURL(/\/locations\/\d+$/);
        await expect(page.getByText('Location updated successfully.')).toBeVisible({ timeout: 10_000 });

        // Updated name should appear in the heading
        await expect(page.getByRole('heading', { name: updatedName })).toBeVisible();
    });

    test('shows validation error for empty name on edit', async ({ authenticatedPage: page }) => {
        const locationName = `Validate Test ${Date.now()}`;
        await createLocation(page, locationName);

        // Navigate to edit
        const editLink = page.getByRole('link', { name: /^edit$/i }).or(
            page.getByRole('link', { name: /edit location/i }),
        );
        await editLink.first().click();
        await page.waitForURL(/\/locations\/\d+\/edit/);

        // Clear the name and bypass HTML5 required validation
        const nameInput = page.getByLabel('Name');
        await nameInput.clear();
        await nameInput.evaluate((el) => el.removeAttribute('required'));

        await page.getByRole('button', { name: /save changes/i }).click();

        // Should show server-side validation error
        await expect(page.getByText('The name field is required.')).toBeVisible({ timeout: 10_000 });
    });

    test('delete location with confirmation redirects to index', async ({ authenticatedPage: page }) => {
        const locationName = `Delete Test ${Date.now()}`;
        await createLocation(page, locationName);

        // Set up dialog handler to accept the confirm dialog
        page.on('dialog', (dialog) => dialog.accept());

        // Click Delete button
        const deleteButton = page.getByRole('button', { name: /^delete$/i }).or(
            page.getByRole('button', { name: /delete location/i }),
        );
        await deleteButton.first().click();

        // Should redirect to locations index with success flash
        await page.waitForURL(/\/locations$/);
        await expect(page.getByText('Location deleted successfully.')).toBeVisible({ timeout: 10_000 });
    });

    test('dismissing delete confirmation keeps user on show page', async ({ authenticatedPage: page }) => {
        const locationName = `Cancel Delete ${Date.now()}`;
        const showUrl = await createLocation(page, locationName);

        // Set up dialog handler to dismiss the confirm dialog
        page.on('dialog', (dialog) => dialog.dismiss());

        // Click Delete button
        const deleteButton = page.getByRole('button', { name: /^delete$/i }).or(
            page.getByRole('button', { name: /delete location/i }),
        );
        await deleteButton.first().click();

        // Should still be on the same show page
        await expect(page).toHaveURL(showUrl);
        await expect(page.getByRole('heading', { name: locationName })).toBeVisible();
    });
});
