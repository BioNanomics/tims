/**
 * E2E Tests: Trusted Inventory Browsing
 *
 * Covers:
 *   TrustedInventoryController@index  GET /trusted-inventory/{trustedLocation}
 *
 * Verifies that authorised users (any active member of a location
 * with an active trust relationship) can browse a trusted partner's
 * inventory in read-only mode, search items, and apply filters.
 *
 * Seeded users (all password: "password")
 *   supply-admin@tims.local      – admin at Central Supply (location 1)
 *   alpha-admin@tims.local       – admin at Team Alpha     (location 2)
 *   alpha-invmgr@tims.local      – inventory_manager at Team Alpha
 *   alpha-member@tims.local      – member at Team Alpha
 *   beta-admin@tims.local        – admin at Team Beta      (location 3)
 *
 * Seeded trust relationships (post migrate:fresh --seed):
 *   Central Supply ↔ Team Alpha  (approved, inventory browsing both ways)
 *   Central Supply ↔ Team Beta   (approved, inventory browsing both ways)
 *   Team Alpha ↔ Team Beta       (pending — NOT approved)
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

// ---------------------------------------------------------------------------
// Seeded credentials
// ---------------------------------------------------------------------------

const ALPHA_ADMIN   = { email: 'alpha-admin@tims.local',   password: 'password' };
const ALPHA_INVMGR  = { email: 'alpha-invmgr@tims.local',  password: 'password' };
const ALPHA_MEMBER  = { email: 'alpha-member@tims.local',   password: 'password' };
const BETA_ADMIN    = { email: 'beta-admin@tims.local',     password: 'password' };

// Location IDs as inserted by LocationSeeder (deterministic order)
const LOC_CENTRAL_SUPPLY = 1;
const LOC_TEAM_ALPHA     = 2;
const LOC_TEAM_BETA      = 3;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function artisan(cmd: string): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail';
    return execSync(`${bin} artisan ${cmd}`, { cwd: PROJECT_ROOT }).toString().trim();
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

// ---------------------------------------------------------------------------
// Setup — restore inventory browsing flags that earlier specs may toggle
// ---------------------------------------------------------------------------

test.beforeAll(() => {
    artisan(
        `tinker --execute="\\App\\Models\\TrustRelationship::where('status','approved')->update(['requester_allow_inventory_browsing'=>true,'requested_allow_inventory_browsing'=>true]);"`,
    );
});

// ---------------------------------------------------------------------------
// Tests — Page Structure & Content
// ---------------------------------------------------------------------------

test.describe('Trusted Inventory – Browse', () => {
    test('displays the trusted inventory page with correct heading and badges', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // Page title identifies the trusted location
        await expect(page.getByRole('heading', { name: /central supply.*inventory/i }))
            .toBeVisible();

        // Read-only indicators
        await expect(page.getByText('Trusted Partner', { exact: true })).toBeVisible();
        await expect(page.getByText('Read Only', { exact: true })).toBeVisible();
        await expect(page.getByText(/read-only view of trusted partner/i)).toBeVisible();
    });

    test('lists items from the trusted location', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // The table headers should be present
        await expect(page.getByRole('columnheader', { name: 'Item' })).toBeVisible();
        await expect(page.getByRole('columnheader', { name: 'SKU' })).toBeVisible();
        await expect(page.getByRole('columnheader', { name: 'Available' })).toBeVisible();

        // Items from the Central Supply seeder should be visible
        const table = page.getByRole('table');
        await expect(table.getByText('Falcon 500 Motor')).toBeVisible();
        await expect(table.getByText('NEO Brushless Motor')).toBeVisible();
        await expect(table.getByText('RoboRIO 2')).toBeVisible();

        // Item count should reflect seeded data
        await expect(page.getByText(/\d+ items/)).toBeVisible();
    });

    test('shows item details in table columns', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // Verify a specific item has SKU, category, price, and availability
        const table = page.getByRole('table');
        await expect(table.getByText('am-6515')).toBeVisible();       // Falcon 500 SKU
        await expect(table.getByText('Motors').first()).toBeVisible(); // Category
        await expect(table.getByText('$140.00')).toBeVisible();       // Price
    });

    test('inventory_manager role can also browse trusted inventory', async ({ page }) => {
        await loginAs(page, ALPHA_INVMGR);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        await expect(page.getByRole('heading', { name: /central supply.*inventory/i }))
            .toBeVisible();
        await expect(page.getByRole('table').getByText('Falcon 500 Motor')).toBeVisible();
    });

    test('Beta admin can browse Central Supply inventory', async ({ page }) => {
        await loginAs(page, BETA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        await expect(page.getByRole('heading', { name: /central supply.*inventory/i }))
            .toBeVisible();
        await expect(page.getByRole('table').getByText('Falcon 500 Motor')).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Search
// ---------------------------------------------------------------------------

test.describe('Trusted Inventory – Search', () => {
    test('can search items by name', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        const searchBox = page.getByPlaceholder(/search/i);
        await searchBox.fill('Falcon');
        await searchBox.press('Enter');

        // Should show filtered results
        await expect(page.getByText(/showing 1 of \d+ items/i)).toBeVisible();
        const table = page.getByRole('table');
        await expect(table.getByText('Falcon 500 Motor')).toBeVisible();

        // Other items should NOT be visible
        await expect(table.getByText('NEO Brushless Motor')).not.toBeVisible();
    });

    test('can search items by SKU', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        const searchBox = page.getByPlaceholder(/search/i);
        await searchBox.fill('REV-21-1650');
        await searchBox.press('Enter');

        const table = page.getByRole('table');
        await expect(table.getByText('NEO Brushless Motor')).toBeVisible();
        await expect(table.getByText('Falcon 500 Motor')).not.toBeVisible();
    });

    test('shows no results for non-matching search', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        const searchBox = page.getByPlaceholder(/search/i);
        await searchBox.fill('xyznonexistent12345');
        await searchBox.press('Enter');

        await expect(page.getByText(/showing 0 of \d+ items/i)).toBeVisible();
    });

    test('can clear search to restore full list', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}?search=Falcon&hide_no_available=true`);

        // Should show filtered result first
        await expect(page.getByText(/showing 1 of \d+ items/i)).toBeVisible();

        // Clear the search
        await page.getByRole('button', { name: /clear search/i }).click();

        // Full list should be restored
        const table = page.getByRole('table');
        await expect(table.getByText('Falcon 500 Motor')).toBeVisible();
        await expect(table.getByText('NEO Brushless Motor')).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Filters
// ---------------------------------------------------------------------------

test.describe('Trusted Inventory – Filters', () => {
    test('can filter by category', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // Open filters panel
        await page.getByRole('button', { name: /^filters$/i }).click();

        // Check the "Electronics" category
        await page.getByRole('checkbox', { name: /electronics/i }).check();

        // URL should update with category filter
        await page.waitForURL(/category_ids/);

        // Should show only electronics items (Motors, Controllers, Sensors)
        await expect(page.getByText(/showing \d+ of \d+ items/i)).toBeVisible();
        const table = page.getByRole('table');
        await expect(table.getByText('Falcon 500 Motor')).toBeVisible();
        await expect(table.getByText('RoboRIO 2')).toBeVisible();

        // Non-Electronics items should be hidden
        await expect(table.getByText('Aluminum Extrusion')).not.toBeVisible();
    });

    test('default filter hides items with no available quantity', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // The "Hiding items with no available quantity" filter chip should be active
        await expect(page.getByText(/hiding items with no available quantity/i)).toBeVisible();
    });

    test('can toggle hide-no-available filter', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // Open filters panel
        await page.getByRole('button', { name: /^filters$/i }).click();

        // Get initial item count text
        const initialCount = await page.getByText(/\d+ items/).textContent();

        // Uncheck "Hide items with no available quantity"
        await page.getByRole('checkbox', { name: /hide items with no available quantity/i }).uncheck();

        // URL should update
        await page.waitForURL(/hide_no_available=false|hide_no_available=0/);

        // Page should still show items (count may change)
        await expect(page.getByText(/\d+ items/)).toBeVisible();
    });

    test('can clear all filters', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}?category_ids%5B0%5D=1&hide_no_available=true`);

        // Active filters should show category badge
        await expect(page.getByText(/active filters/i)).toBeVisible();

        // Click "Clear all"
        await page.getByRole('button', { name: /clear all/i }).click();

        // Should reset to unfiltered view (but hide_no_available remains as default)
        await expect(page.getByText(/\d+ items/)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Access Control
// ---------------------------------------------------------------------------

test.describe('Trusted Inventory – Access Control', () => {
    test('member role can browse trusted inventory', async ({ page }) => {
        await loginAs(page, ALPHA_MEMBER);

        const response = await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        expect(response?.status()).toBe(200);
        await expect(page.getByRole('heading', { name: /central supply.*inventory/i })).toBeVisible();
    });

    test('cannot browse own location via trusted inventory (403)', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);

        const response = await page.goto(`/trusted-inventory/${LOC_TEAM_ALPHA}`);

        // Should return 403 — no trust relationship with self
        expect(response?.status()).toBe(403);
    });

    test('cannot browse location without approved trust (403)', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);

        // Team Alpha ↔ Team Beta has only a PENDING trust relationship
        const response = await page.goto(`/trusted-inventory/${LOC_TEAM_BETA}`);

        // Should return 403 — trust not yet approved
        expect(response?.status()).toBe(403);
    });

    test('unauthenticated user is redirected to login', async ({ page }) => {
        await page.goto(`/trusted-inventory/${LOC_CENTRAL_SUPPLY}`);

        // Should redirect to login page
        await expect(page).toHaveURL(/\/login/);
    });

    test('non-existent location returns 404', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);

        const response = await page.goto('/trusted-inventory/99999');

        expect(response?.status()).toBe(404);
    });
});
