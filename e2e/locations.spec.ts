import { test, expect } from './fixtures/auth';

test.describe('Locations CRUD', () => {
    test('shows the locations index page', async ({ authenticatedPage: page }) => {
        await page.goto('/locations');
        await expect(page).toHaveURL(/\/locations/);
    });

    test('has a create location button or link', async ({ authenticatedPage: page }) => {
        await page.goto('/locations');

        const createButton = page.getByRole('link', { name: /create|new|add/i }).or(
            page.getByRole('button', { name: /create|new|add/i }),
        );
        await expect(createButton.first()).toBeVisible();
    });

    test('can navigate to create location form', async ({ authenticatedPage: page }) => {
        await page.goto('/locations/create');

        await expect(page.getByLabel(/name/i).first()).toBeVisible();
    });

    test('can create a new location', async ({ authenticatedPage: page }) => {
        await page.goto('/locations/create');

        const locationName = `E2E Location ${Date.now()}`;
        await page.getByLabel(/name/i).first().fill(locationName);

        // Fill any other required fields if present
        const addressField = page.getByLabel(/address/i);
        if (await addressField.isVisible()) {
            await addressField.fill('123 Test Street');
        }

        await page.getByRole('button', { name: /create|save|submit/i }).first().click();

        // Should redirect to the location show page or index
        await expect(page).toHaveURL(/\/locations/);
    });
});
