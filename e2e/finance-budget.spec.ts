/**
 * E2E Tests: Season budget (#298)
 *
 * Routes covered:
 *   FinanceBudgetController@index    GET    /locations/{loc}/finances/budget
 *   FinanceBudgetController@store    POST   /locations/{loc}/finances/budget
 *   FinanceBudgetController@update   PATCH  /locations/{loc}/finances/budget/{line}
 *   FinanceBudgetController@destroy  DELETE /locations/{loc}/finances/budget/{line}
 *
 * Uses Team Beta (location 3), whose budget no other spec touches.
 */

import { test, expect, type Page } from '@playwright/test';

test.describe.configure({ mode: 'serial' });

const BETA_ADMIN = { email: 'beta-admin@tims.local', password: 'password' };
const BETA_MEMBER = { email: 'beta-member@tims.local', password: 'password' };
const BUDGET = '/locations/3/finances/budget';

async function openBudget(page: Page, creds: { email: string; password: string }) {
    await page.goto('/login');
    await page.getByLabel('Email').fill(creds.email);
    await page.getByLabel('Password').fill(creds.password);
    await page.getByRole('button', { name: /log in/i }).click();
    await page.waitForURL('**/dashboard');
    await page.goto(BUDGET);
    await expect(page.getByRole('heading', { name: /^Budget - / })).toBeVisible();
}

test.describe('Season budget', () => {
    // Unique per attempt: retries share the database.
    const tag = Date.now();
    const laptop = `Laptop ${tag}`;
    const charger = `Charger ${tag}`;

    test('an admin adds, duplicates, edits and removes lines', async ({ page }) => {
        await openBudget(page, BETA_ADMIN);
        const add = page.getByTestId('add-line');
        const computers = page.getByRole('region', { name: 'Computers' });

        await add.getByLabel('Description').fill(laptop);
        await add.getByLabel('Quantity').fill('2');
        await add.getByLabel('Unit cost ($)').fill('450');
        await add.getByLabel('Category').selectOption('Computers');
        await add.getByLabel('Durable or consumable').selectOption('Durable (reusable)');
        await expect(page.getByTestId('add-total')).toHaveText('$900.00');
        await add.getByRole('button', { name: 'Add line' }).click();

        const line = computers.getByRole('listitem').filter({ hasText: laptop });
        await expect(line).toContainText('2 × $450.00 · Durable');
        await expect(line).toContainText('No date or account');
        await expect(line).toContainText('$900.00');

        // Ready for the next line: cleared, focused, and still on the same category.
        await expect(add.getByLabel('Description')).toHaveValue('');
        await expect(add.getByLabel('Description')).toBeFocused();
        await expect(add.getByLabel('Category').locator('option:checked')).toHaveText('Computers');

        // Duplicate fills the form in; nothing is saved until it's added.
        await page.getByRole('button', { name: `Duplicate ${laptop}` }).click();
        await expect(add.getByLabel('Description')).toHaveValue(laptop);
        await expect(add.getByLabel('Unit cost ($)')).toHaveValue('450.00');
        await add.getByLabel('Description').fill(charger);
        await add.getByLabel('Unit cost ($)').fill('0.055');
        await add.getByRole('button', { name: 'Add line' }).click();
        await expect(computers.getByRole('listitem').filter({ hasText: charger })).toContainText('2 × $0.055');

        // Edit
        await page.getByRole('button', { name: `Edit ${laptop}` }).click();
        await computers.getByLabel('Quantity').fill('3');
        await computers.getByRole('button', { name: 'Save' }).click();
        await expect(line).toContainText('$1,350.00');

        // Remove both, so a retry starts clean.
        page.on('dialog', (dialog) => dialog.accept());
        for (const name of [laptop, charger]) {
            await page.getByRole('button', { name: `Remove ${name}` }).click();
            await expect(page.getByRole('button', { name: `Remove ${name}` })).toHaveCount(0);
        }
    });

    // A slow save used to wipe a line duplicated, or close another line opened, while it was in flight.
    test('nothing else can be entered while a line is being saved', async ({ page }) => {
        await openBudget(page, BETA_ADMIN);
        const add = page.getByTestId('add-line');
        const row = (name: string) => page.getByRole('listitem').filter({ hasText: name });
        const button = (action: string, name: string) => page.getByRole('button', { name: `${action} ${name}` });

        await add.getByLabel('Description').fill(laptop);
        await add.getByLabel('Unit cost ($)').fill('450');
        await add.getByLabel('Category').selectOption('Computers');
        await add.getByRole('button', { name: 'Add line' }).click();
        await expect(row(laptop)).toBeVisible();

        // Hold each save until released.
        let release = () => {};
        await page.route('**/finances/budget**', async (route) => {
            if (route.request().method() !== 'GET') await new Promise<void>((resolve) => (release = resolve));
            await route.continue();
        });

        await add.getByLabel('Description').fill(charger);
        await add.getByLabel('Unit cost ($)').fill('50');
        const adding = page.waitForRequest((request) => request.method() === 'POST');
        await add.getByRole('button', { name: 'Add line' }).click();
        await adding;
        await expect(add.getByLabel('Description')).toBeDisabled();
        for (const action of ['Edit', 'Duplicate', 'Remove']) await expect(button(action, laptop)).toBeDisabled();
        release();
        await expect(row(charger)).toBeVisible();
        await expect(add.getByLabel('Description')).toBeFocused();
        await expect(button('Edit', laptop)).toBeEnabled();

        await button('Edit', laptop).click();
        const saving = page.waitForRequest((request) => request.url().includes('/finances/budget/') && request.method() !== 'GET');
        await page.getByRole('listitem').getByRole('button', { name: 'Save' }).click();
        await saving;
        await expect(button('Edit', charger)).toBeDisabled();
        release();
        await expect(button('Edit', laptop)).toBeEnabled();

        await page.unroute('**/finances/budget**');
        page.on('dialog', (dialog) => dialog.accept());
        for (const name of [laptop, charger]) {
            await button('Remove', name).click();
            await expect(button('Remove', name)).toHaveCount(0);
        }
    });

    test('a member can view the budget but not edit it', async ({ page }) => {
        await openBudget(page, BETA_MEMBER);
        await expect(page.getByTestId('budget-starting')).toBeVisible();
        await expect(page.getByTestId('budget-net')).toBeVisible();
        await expect(page.getByTestId('add-line')).toHaveCount(0);
        await expect(page.getByRole('button', { name: /^(Edit|Duplicate|Remove) / })).toHaveCount(0);
    });

    test('fits on a phone', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 740 });
        await openBudget(page, BETA_ADMIN);
        await expect(page.getByTestId('add-line')).toBeVisible();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(0);
    });
});
