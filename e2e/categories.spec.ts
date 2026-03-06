import { test, expect, type Page } from './fixtures/auth';

/**
 * Helper: create a location via the UI and return its id extracted from the URL.
 */
async function createLocation(page: Page, name: string): Promise<number> {
    await page.goto('/locations/create');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: /create location/i }).click();
    await page.waitForURL(/\/locations\/(\d+)/);

    const match = page.url().match(/\/locations\/(\d+)/);
    return Number(match![1]);
}

/**
 * Helper: extract category IDs from the Inertia page props on the categories index.
 */
async function getCategoryIds(page: Page): Promise<{ id: number; name: string }[]> {
    return page.evaluate(() => {
        const appEl = document.getElementById('app');
        const dataPage = appEl?.getAttribute('data-page');
        if (!dataPage) return [];
        try {
            const parsed = JSON.parse(dataPage);
            const flatten = (cats: { id: number; name: string; children?: any[] }[]): { id: number; name: string }[] => {
                const result: { id: number; name: string }[] = [];
                for (const c of cats) {
                    result.push({ id: c.id, name: c.name });
                    if (c.children) result.push(...flatten(c.children));
                }
                return result;
            };
            return flatten(parsed.props?.categories || []);
        } catch {
            return [];
        }
    });
}

/**
 * Helper: create a category via the UI inside a given location.
 * Returns the category ID extracted from Inertia page props.
 */
async function createCategory(page: Page, locationId: number, name: string): Promise<number> {
    await page.goto(`/locations/${locationId}/categories/create`);
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: /create category/i }).click();

    // Redirects to categories index with success flash
    await page.waitForURL(new RegExp(`/locations/${locationId}/categories$`));
    await expect(page.getByText('Category created successfully.')).toBeVisible({ timeout: 10_000 });

    // Extract the newly created category ID from Inertia page props
    // data-page is only set on initial render; for Inertia client-side navigations
    // we need to read from the Vue app's page store instead
    const categories = await page.evaluate(() => {
        const appEl = document.getElementById('app');
        // Try __vue_app__ for client-side navigation props
        const vue = (appEl as any)?.__vue_app__;
        const pageStore = vue?.config?.globalProperties?.$page;
        if (pageStore?.props?.categories) {
            const flatten = (cats: any[]): any[] => {
                const result: any[] = [];
                for (const c of cats) {
                    result.push({ id: c.id, name: c.name });
                    if (c.children) result.push(...flatten(c.children));
                }
                return result;
            };
            return flatten(pageStore.props.categories);
        }
        // Fallback: try data-page attribute
        const dataPage = appEl?.getAttribute('data-page');
        if (dataPage) {
            try {
                const parsed = JSON.parse(dataPage);
                const flatten = (cats: any[]): any[] => {
                    const result: any[] = [];
                    for (const c of cats) {
                        result.push({ id: c.id, name: c.name });
                        if (c.children) result.push(...flatten(c.children));
                    }
                    return result;
                };
                return flatten(parsed.props?.categories || []);
            } catch { /* empty */ }
        }
        return [];
    });

    const created = categories.find((c: { name: string }) => c.name === name);
    if (!created) throw new Error(`Category "${name}" not found in page props after creation`);
    return created.id;
}

test.describe('Categories CRUD', () => {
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

        locationId = await createLocation(page, `Cat Test Location ${Date.now()}`);
        await context.close();
    });

    test('categories index page loads', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/categories`);

        await expect(page.getByRole('heading', { name: /categories/i })).toBeVisible();
        await expect(page.getByRole('link', { name: /create category/i })).toBeVisible();
    });

    test('can create a new root category', async ({ authenticatedPage: page }) => {
        const categoryName = `E2E Category ${Date.now()}`;
        await page.goto(`/locations/${locationId}/categories/create`);

        await expect(page.getByRole('heading', { name: 'Create Category' })).toBeVisible();

        await page.getByLabel('Name').fill(categoryName);
        await page.getByLabel('Description').fill('E2E test category description');

        const parentSelect = page.locator('#parent_id');
        await expect(parentSelect).toBeVisible();

        await page.getByRole('button', { name: /create category/i }).click();

        // Redirects to index with success flash
        await page.waitForURL(new RegExp(`/locations/${locationId}/categories$`));
        await expect(page.getByText('Category created successfully.')).toBeVisible({ timeout: 10_000 });
    });

    test('shows validation error for empty category name', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/categories/create`);

        const nameInput = page.getByLabel('Name');
        await nameInput.evaluate((el) => el.removeAttribute('required'));

        await page.getByRole('button', { name: /create category/i }).click();

        await expect(page.getByText('The name field is required.')).toBeVisible({ timeout: 10_000 });
    });

    test('can view category details', async ({ authenticatedPage: page }) => {
        const categoryName = `View Cat ${Date.now()}`;
        const categoryId = await createCategory(page, locationId, categoryName);

        // Navigate directly to the show page using extracted ID
        await page.goto(`/locations/${locationId}/categories/${categoryId}`);

        await expect(page.getByRole('heading', { name: categoryName })).toBeVisible();
        await expect(page.getByText('Category Details')).toBeVisible();
    });

    test('can edit category name', async ({ authenticatedPage: page }) => {
        const originalName = `Edit Cat ${Date.now()}`;
        const categoryId = await createCategory(page, locationId, originalName);

        // Navigate directly to edit page
        await page.goto(`/locations/${locationId}/categories/${categoryId}/edit`);
        await expect(page.getByLabel('Name')).toHaveValue(originalName);

        const updatedName = `Updated Cat ${Date.now()}`;
        const nameInput = page.getByLabel('Name');
        await nameInput.clear();
        await nameInput.fill(updatedName);

        await page.getByRole('button', { name: /update category/i }).click();

        // Redirects to index with success flash
        await page.waitForURL(new RegExp(`/locations/${locationId}/categories$`));
        await expect(page.getByText('Category updated successfully.')).toBeVisible({ timeout: 10_000 });
    });

    test('can delete a category', async ({ authenticatedPage: page }) => {
        const categoryName = `Delete Cat ${Date.now()}`;
        const categoryId = await createCategory(page, locationId, categoryName);

        // Navigate directly to edit page where delete button is
        await page.goto(`/locations/${locationId}/categories/${categoryId}/edit`);

        // Set up dialog handler to accept
        page.on('dialog', (dialog) => dialog.accept());

        // Click Delete button
        const deleteButton = page.getByRole('button', { name: /^delete$/i }).or(
            page.getByRole('button', { name: /delete category/i }),
        );
        await deleteButton.first().click();

        // Should redirect to index with success flash
        await page.waitForURL(new RegExp(`/locations/${locationId}/categories$`));
        await expect(page.getByText('Category deleted successfully.')).toBeVisible({ timeout: 10_000 });
    });

    test('cancel on create returns to index', async ({ authenticatedPage: page }) => {
        await page.goto(`/locations/${locationId}/categories/create`);
        await expect(page.getByRole('heading', { name: 'Create Category' })).toBeVisible();

        // The "Back to categories" link in the header navigates back to index
        await page.getByRole('link', { name: /back to categories/i }).click();

        // Should return to categories index
        await page.waitForURL(new RegExp(`/locations/${locationId}/categories$`), { timeout: 10_000 });
    });
});
