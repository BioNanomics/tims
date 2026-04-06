/**
 * E2E: Autofill from existing inventory (SharedItemClonePanel on create item page).
 *
 * Uses seeded data (migrate:fresh --seed from global setup):
 *   alpha-admin@tims.local / password — admin at Team Alpha (location id 2)
 *   Central Supply (location 1) items are visible to Team Alpha via approved trust + inventory browsing.
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

const ALPHA_ADMIN = { email: 'alpha-admin@tims.local', password: 'password' };
/** Team Alpha — second location in LocationSeeder */
const LOC_TEAM_ALPHA = 2;

function artisan(cmd: string): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail';
    return execSync(`${bin} artisan ${cmd}`, { cwd: PROJECT_ROOT }).toString().trim();
}

function artisanTinker(code: string): string {
    const escaped = code.replaceAll('"', '\\"');
    return artisan(`tinker --execute="${escaped}"`);
}

function setApprovedTrustBrowsing(allowed: boolean): void {
    artisanTinker(
        `\\App\\Models\\TrustRelationship::where('status','approved')->update(['requester_allow_inventory_browsing'=>${allowed ? 'true' : 'false'},'requested_allow_inventory_browsing'=>${allowed ? 'true' : 'false'}]);`,
    );
}

async function loginAs(page: Page, creds: { email: string; password: string }) {
    await page.goto('/login');
    await page.getByLabel('Email').fill(creds.email);
    await page.getByLabel('Password').fill(creds.password);
    await page.getByRole('button', { name: /log in/i }).click();
    await page.waitForURL(/\/(dashboard|verify-email)/);
    if (page.url().includes('/verify-email')) {
        await page.goto('/dashboard');
    }
    await page.waitForURL('**/dashboard');
}

test.beforeAll(() => {
    setApprovedTrustBrowsing(true);
});

test.describe('Item create — autofill from existing inventory panel', () => {
    test.beforeEach(() => {
        setApprovedTrustBrowsing(true);
    });

    test('create item page shows autofill panel', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await expect(page.getByRole('heading', { name: 'Create Item' })).toBeVisible();
        await expect(
            page.getByRole('heading', { name: /Autofill from existing inventory/i, level: 3 }),
        ).toBeVisible();
        await expect(page.getByText('Search by name, SKU, notes, or vendor part #')).toBeVisible();
        await expect(page.locator('#clone_search_q')).toBeVisible();
    });

    test('search shows no matches message when catalog has no hits', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        const q = page.locator('#clone_search_q');
        await q.fill('zzznomatchclone999');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        await expect(page.getByText('No items matched.')).toBeVisible();
    });

    test('search is disabled until query is at least 2 characters', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('a');
        await expect(page.getByRole('button', { name: /^search$/i })).toBeDisabled();
    });

    test('can prefill form from a trusted partner item', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('Falcon');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        const row = page.getByRole('listitem').filter({ hasText: 'Falcon 500 Motor' });
        await expect(row).toBeVisible();
        await expect(row.getByText('Trusted', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: /^prefill$/i }).click();
        await expect(page).toHaveURL(new RegExp(`/locations/${LOC_TEAM_ALPHA}/items/create`));
        await expect(page.locator('#name')).toHaveValue('Falcon 500 Motor');
    });

    test('prefill from trusted supplier row copies core fields and source quantity', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('NEO Brushless Motor');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        const row = page
            .getByRole('listitem')
            .filter({ hasText: 'NEO Brushless Motor' })
            .filter({ hasText: 'Trusted' });
        await row.getByRole('button', { name: /^prefill$/i }).click();
        await expect(page).toHaveURL(new RegExp(`/locations/${LOC_TEAM_ALPHA}/items/create`));
        await expect(page.locator('#name')).toHaveValue('NEO Brushless Motor');
        await expect(page.locator('#sku')).toHaveValue('REV-21-1650');
        await expect(page.locator('#price')).toHaveValue('60.00');
        await expect(page.locator('#notes')).toHaveValue(/High-performance brushless motor/i);
        await expect(page.locator('#quantity_on_hand')).toHaveValue('21');
        await expect(page.locator('#product_link_0')).toHaveValue(/revrobotics\.com\/rev-21-1650/i);
    });

    test('prefill from this-location row copies that items quantity', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('NEO Brushless Motor');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        const row = page
            .getByRole('listitem')
            .filter({ hasText: 'NEO Brushless Motor' })
            .filter({ hasText: 'This location' });
        await row.getByRole('button', { name: /^prefill$/i }).click();
        await expect(page).toHaveURL(new RegExp(`/locations/${LOC_TEAM_ALPHA}/items/create`));
        await expect(page.locator('#quantity_on_hand')).toHaveValue('4');
    });

    test('prefill includes core fields and vendor links', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('Falcon 500 Motor');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        const row = page.getByRole('listitem').filter({ hasText: 'Falcon 500 Motor' });
        await row.getByRole('button', { name: /^prefill$/i }).click();
        await expect(page).toHaveURL(new RegExp(`/locations/${LOC_TEAM_ALPHA}/items/create`));
        await expect(page.locator('#name')).toHaveValue('Falcon 500 Motor');
        await expect(page.locator('#sku')).toHaveValue('am-6515');
        await expect(page.locator('#price')).toHaveValue('140.00');
        await expect(page.locator('#notes')).toHaveValue(/high torque/i);
        await expect(page.locator('#product_link_0')).not.toHaveValue('');
    });

    test('prefill action is available in results', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/items/create`);

        await page.locator('#clone_search_q').fill('NEO');
        const searchResp = page.waitForResponse(
            (r) => r.url().includes('/items/clone-search') && r.request().method() === 'GET' && r.ok(),
        );
        await page.getByRole('button', { name: /^search$/i }).click();
        await searchResp;

        const row = page
            .getByRole('listitem')
            .filter({ hasText: 'NEO Brushless Motor' })
            .filter({ hasText: 'Trusted' });
        await expect(row.getByRole('button', { name: /^prefill$/i })).toBeVisible();
    });
});
