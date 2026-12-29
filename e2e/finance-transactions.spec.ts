/**
 * E2E Tests: Finance transactions (#299)
 *
 * Routes covered:
 *   FinanceTransactionController@index    GET    /locations/{loc}/finances/transactions
 *   FinanceTransactionController@store    POST   /locations/{loc}/finances/transactions
 *   FinanceTransactionController@update   PATCH  /locations/{loc}/finances/transactions/{transaction}
 *   FinanceTransactionController@destroy  DELETE /locations/{loc}/finances/transactions/{transaction}
 *
 * Uses Team Beta (location 3), whose finances only the finance specs touch. Moves out of the
 * REFINERY account need TIMS_REFINERY_LOCATION_ID, which CI doesn't set; PHPUnit covers them.
 */

import { test, expect, type Page } from '@playwright/test';

test.describe.configure({ mode: 'serial' });

const BETA_ADMIN = { email: 'beta-admin@tims.local', password: 'password' };
const BETA_MEMBER = { email: 'beta-member@tims.local', password: 'password' };
const FINANCES = '/locations/3/finances';

async function openTransactions(page: Page, creds: { email: string; password: string }) {
    await page.goto('/login');
    await page.getByLabel('Email').fill(creds.email);
    await page.getByLabel('Password').fill(creds.password);
    await page.getByRole('button', { name: /log in/i }).click();
    await page.waitForURL('**/dashboard');
    await page.goto(`${FINANCES}/transactions`);
    await expect(page.getByRole('heading', { name: /^Transactions - / })).toBeVisible();
}

test.describe('Finance transactions', () => {
    // Unique per attempt: retries share the database.
    const tag = Date.now();
    const school = `School ${tag}`;
    const first = `FIRST ${tag}`;
    const fee = `Fee ${tag}`;
    const hotel = `Hotel ${tag}`;
    const topUp = `Top-up ${tag}`;

    test('an admin adds, duplicates, edits, moves, filters and removes', async ({ page }) => {
        await openTransactions(page, BETA_ADMIN);

        await page.goto(FINANCES);
        for (const [name, opening] of [[school, '1000'], [first, '0']]) {
            await page.locator('#new-account-name').fill(name);
            await page.locator('#new-account-opening').fill(opening);
            await page.getByRole('button', { name: 'Add account' }).click();
            await expect(page.getByText(name, { exact: true })).toBeVisible();
        }
        await page.getByRole('link', { name: 'Transactions', exact: true }).click();

        const add = page.getByTestId('add-transaction');
        const list = page.getByTestId('transactions');
        const row = (text: string) => list.getByRole('listitem').filter({ hasText: text });
        const balance = (name: string) => page.locator('dl > div').filter({ hasText: name }).locator('dd');

        await add.getByLabel('Description').fill(fee);
        await add.getByLabel('Account').selectOption(school);
        await add.getByLabel('Category').selectOption('Registration');
        await add.getByLabel('Quantity').fill('2');
        await add.getByLabel('Unit cost ($)').fill('150');
        await add.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(row(fee)).toContainText('−$300.00');
        await expect(balance(school)).toHaveText('$700.00');

        // Ready for the next one.
        await expect(add.getByLabel('Description')).toHaveValue('');
        await expect(add.getByLabel('Description')).toBeFocused();
        await expect(add.getByLabel('Account').locator('option:checked')).toHaveText(school);

        // Duplicate
        await page.getByRole('button', { name: `Duplicate ${fee}` }).click();
        await add.getByLabel('Description').fill(hotel);
        await add.getByLabel('Category').selectOption('Travel');
        await add.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(balance(school)).toHaveText('$400.00');

        // Edit
        await page.getByRole('button', { name: `Edit ${hotel}` }).click();
        await list.getByLabel('Quantity').fill('1');
        await list.getByRole('button', { name: 'Save' }).click();
        await expect(row(hotel)).toContainText('−$150.00');
        await expect(balance(school)).toHaveText('$550.00');

        // Move between accounts
        await add.getByLabel('Type').selectOption('move');
        await add.getByLabel('Description').fill(topUp);
        await add.getByLabel('From account').selectOption(school);
        await add.getByLabel('To account').selectOption(first);
        await add.getByLabel('Amount ($)').fill('50');
        await add.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(row(topUp)).toContainText(`${school} → ${first}`);
        await expect(balance(school)).toHaveText('$500.00');
        await expect(balance(first)).toHaveText('$50.00');

        // Filter
        await page.getByLabel('Show account').selectOption(first);
        await expect(row(fee)).toHaveCount(0);
        await expect(row(topUp)).toHaveCount(1);
        await page.getByRole('button', { name: 'Clear filters' }).click();
        await expect(row(fee)).toHaveCount(1);

        page.on('dialog', (dialog) => dialog.accept());
        for (const name of [fee, hotel, topUp]) {
            await page.getByRole('button', { name: `Remove ${name}` }).click();
            await expect(page.getByRole('button', { name: `Remove ${name}` })).toHaveCount(0);
        }
        await expect(balance(school)).toHaveText('$1,000.00');
    });

    // A slow save used to wipe or close whatever was opened while it was in flight.
    test('nothing else can be entered while a transaction is being saved', async ({ page }) => {
        const account = `Slow ${tag}`;
        await openTransactions(page, BETA_ADMIN);
        await page.goto(FINANCES);
        await page.locator('#new-account-name').fill(account);
        await page.locator('#new-account-opening').fill('0');
        await page.getByRole('button', { name: 'Add account' }).click();
        await expect(page.getByText(account, { exact: true })).toBeVisible();
        await page.getByRole('link', { name: 'Transactions', exact: true }).click();

        const add = page.getByTestId('add-transaction');
        const list = page.getByTestId('transactions');
        const button = (action: string, name: string) => page.getByRole('button', { name: `${action} ${name}` });

        await add.getByLabel('Description').fill(fee);
        await add.getByLabel('Account').selectOption(account);
        await add.getByLabel('Category').selectOption('Registration');
        await add.getByLabel('Unit cost ($)').fill('10');
        await add.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(button('Edit', fee)).toBeEnabled();

        // Hold each save until released.
        let release = () => {};
        await page.route('**/finances/transactions**', async (route) => {
            if (route.request().method() !== 'GET') await new Promise<void>((resolve) => (release = resolve));
            await route.continue();
        });
        const saveSent = () => page.waitForRequest((request) => request.url().includes('/finances/transactions') && request.method() !== 'GET');

        await add.getByLabel('Description').fill(hotel);
        await add.getByLabel('Unit cost ($)').fill('20');
        const adding = saveSent();
        await add.getByRole('button', { name: 'Add', exact: true }).click();
        await adding;
        await expect(add.getByLabel('Description')).toBeDisabled();
        await expect(page.getByLabel('Show account')).toBeDisabled();
        for (const action of ['Edit', 'Duplicate', 'Remove']) await expect(button(action, fee)).toBeDisabled();
        release();
        await expect(button('Edit', hotel)).toBeEnabled();
        await expect(add.getByLabel('Description')).toBeFocused();

        await button('Edit', fee).click();
        const saving = saveSent();
        await list.getByRole('button', { name: 'Save' }).click();
        await saving;
        await expect(button('Edit', hotel)).toBeDisabled();
        release();
        await expect(button('Edit', fee)).toBeEnabled();

        await page.unroute('**/finances/transactions**');
        page.on('dialog', (dialog) => dialog.accept());
        for (const name of [fee, hotel]) {
            await button('Remove', name).click();
            await expect(button('Remove', name)).toHaveCount(0);
        }
    });

    test('a member can view transactions but not edit them', async ({ page }) => {
        await openTransactions(page, BETA_MEMBER);
        await expect(page.getByTestId('filters')).toBeVisible();
        await expect(page.getByTestId('add-transaction')).toHaveCount(0);
        await expect(page.getByRole('button', { name: /^(Edit|Duplicate|Remove) / })).toHaveCount(0);
    });

    test('fits on a phone', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 740 });
        await openTransactions(page, BETA_ADMIN);
        await expect(page.getByTestId('add-transaction')).toBeVisible();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(0);
    });
});
