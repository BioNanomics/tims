/**
 * E2E Tests: Admin Vendor Approval
 *
 * Covers the admin dashboard for managing global vendor requests.
 *
 * Routes covered:
 *   GlobalVendorApprovalController@index     GET    /admin/global-vendor-requests
 *   GlobalVendorApprovalController@approve   POST   /admin/global-vendor-requests/{vendor}/approve
 *   GlobalVendorApprovalController@reject    POST   /admin/global-vendor-requests/{vendor}/reject
 *   GlobalVendorApprovalController@update    PATCH  /admin/global-vendors/{vendor}
 *
 * Setup: Seeds the test user as a system admin with two pending vendor requests
 * via a fixture script. Cleans up in afterAll.
 */

import { test, expect } from './fixtures/auth';
import { test as base } from '@playwright/test';
import { TEST_USER } from './fixtures/auth';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

function php(script: string): string {
    if (process.env.CI) {
        return `php ${script}`;
    }
    return `./vendor/bin/sail php ${script}`;
}

function run(cmd: string): void {
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

// Serial — tests mutate shared pending-request state.
test.describe.configure({ mode: 'serial' });

test.describe('Admin Vendor Approval', () => {
    test.beforeAll(async () => {
        run(php(`e2e/fixtures/seed-admin-vendor-approval.php ${TEST_USER.email} seed`));
    });

    test.afterAll(async () => {
        run(php(`e2e/fixtures/seed-admin-vendor-approval.php ${TEST_USER.email} clear`));
    });

    // -------------------------------------------------------------------
    // Index — list pending requests & global vendors
    // -------------------------------------------------------------------

    test('admin page lists pending vendor requests', async ({
        authenticatedPage: page,
    }) => {
        await page.goto('/admin/global-vendor-requests');

        // Page header
        await expect(
            page.getByRole('heading', { name: 'Global Vendor Management' }),
        ).toBeVisible();

        // Pending section shows both seeded vendors
        await expect(
            page.getByRole('heading', { name: /Pending Approval Requests \(2\)/ }),
        ).toBeVisible();

        const pendingTable = page.locator('table').first();
        await expect(pendingTable.getByText('Pending Approve Vendor E2E')).toBeVisible();
        await expect(pendingTable.getByText('Pending Reject Vendor E2E')).toBeVisible();

        // Location column shows the fixture location
        await expect(
            pendingTable.getByText('Admin Vendor Approval E2E Location').first(),
        ).toBeVisible();

        // Requested By column shows the test user
        await expect(pendingTable.getByText(TEST_USER.name).first()).toBeVisible();

        // Global vendors section shows seeded globals
        await expect(
            page.getByRole('heading', { name: /Global Vendors \(\d+\)/ }),
        ).toBeVisible();
    });

    // -------------------------------------------------------------------
    // Approve a vendor request
    // -------------------------------------------------------------------

    test('approve a vendor request', async ({ authenticatedPage: page }) => {
        await page.goto('/admin/global-vendor-requests');

        // Click Approve on the first pending vendor
        const pendingTable = page.locator('table').first();
        const approveRow = pendingTable
            .getByRole('row')
            .filter({ hasText: 'Pending Approve Vendor E2E' });
        await approveRow.getByRole('button', { name: 'Approve' }).click();

        // Modal appears
        const modal = page.locator('.fixed.inset-0');
        await expect(
            modal.getByRole('heading', { name: 'Approve Global Vendor Request' }),
        ).toBeVisible();
        await expect(modal.getByRole('strong')).toHaveText(
            'Pending Approve Vendor E2E',
        );

        // Fill optional notes and submit
        await modal
            .getByPlaceholder('Add any notes for the requester...')
            .fill('Approved — meets quality standards.');
        await modal.getByRole('button', { name: 'Approve' }).click();

        // Success flash
        await expect(
            page.getByText('Vendor "Pending Approve Vendor E2E" has been approved as a global vendor.'),
        ).toBeVisible();

        // Pending count decreased
        await expect(
            page.getByRole('heading', { name: /Pending Approval Requests \(1\)/ }),
        ).toBeVisible();

        // Approved vendor now appears in global vendors table
        const globalTable = page.locator('table').last();
        await expect(
            globalTable.getByText('Pending Approve Vendor E2E'),
        ).toBeVisible();
    });

    // -------------------------------------------------------------------
    // Reject a vendor request
    // -------------------------------------------------------------------

    test('reject a vendor request', async ({ authenticatedPage: page }) => {
        await page.goto('/admin/global-vendor-requests');

        // Click Reject on the remaining pending vendor
        const pendingTable = page.locator('table').first();
        const rejectRow = pendingTable
            .getByRole('row')
            .filter({ hasText: 'Pending Reject Vendor E2E' });
        await rejectRow.getByRole('button', { name: 'Reject' }).click();

        // Modal appears
        const modal = page.locator('.fixed.inset-0');
        await expect(
            modal.getByRole('heading', { name: 'Reject Global Vendor Request' }),
        ).toBeVisible();
        await expect(modal.getByRole('strong')).toHaveText(
            'Pending Reject Vendor E2E',
        );

        // Fill rejection reason and submit
        await modal
            .getByPlaceholder('Explain why this request is being rejected...')
            .fill('Does not meet minimum quality standards.');
        await modal.getByRole('button', { name: 'Reject' }).click();

        // Success flash
        await expect(
            page.getByText('Global vendor request for "Pending Reject Vendor E2E" has been rejected.'),
        ).toBeVisible();

        // Pending section now empty
        await expect(
            page.getByRole('heading', { name: /Pending Approval Requests \(0\)/ }),
        ).toBeVisible();
        await expect(
            page.getByText('No pending global vendor requests.'),
        ).toBeVisible();

        // Rejected vendor does NOT appear in global vendors table
        const globalTable = page.locator('table').last();
        await expect(
            globalTable.getByText('Pending Reject Vendor E2E'),
        ).not.toBeVisible();
    });

    // -------------------------------------------------------------------
    // Edit a global vendor
    // -------------------------------------------------------------------

    test('edit a global vendor', async ({ authenticatedPage: page }) => {
        await page.goto('/admin/global-vendor-requests');

        // Click Edit on a seeded global vendor (AndyMark)
        const andyMarkRow = page
            .getByRole('row')
            .filter({ hasText: 'AndyMark' });
        await andyMarkRow.getByRole('button', { name: 'Edit' }).click();

        // Edit modal appears — scope to the open <dialog> (Modal.vue uses showModal())
        const modal = page.getByRole('dialog').filter({
            has: page.getByRole('heading', { name: 'Edit Global Vendor' }),
        });
        await expect(
            modal.getByRole('heading', { name: 'Edit Global Vendor' }),
        ).toBeVisible();

        // Verify pre-filled vendor name (first textbox in modal)
        const nameInput = modal.getByRole('textbox').first();
        await expect(nameInput).toHaveValue('AndyMark');

        // Update customer service email — first of two email inputs
        const csEmailInput = modal.locator('input[type="email"]').first();
        await csEmailInput.fill('support@andymark.com');

        // Save
        await modal.getByRole('button', { name: 'Save Changes' }).click();

        // Success flash
        await expect(
            page.getByText('Global vendor "AndyMark" has been updated.'),
        ).toBeVisible();

        // Modal closed
        await expect(
            page.getByRole('heading', { name: 'Edit Global Vendor' }),
        ).not.toBeVisible();
    });
});

// =========================================================================
// Non-admin access
// =========================================================================

test.describe('Admin Vendor Approval — Non-admin access', () => {
    /**
     * Use a separate non-admin user (the default e2e user without admin flag)
     * to verify that admin routes are protected. We use the `base` test
     * (without authenticatedPage) to log in as a non-admin user directly.
     *
     * Note: The beforeAll in the admin suite seeds is_admin=true on the e2e
     * user, and afterAll reverts it. This describe block runs independently,
     * so we create a second non-admin user to test with.
     */

    const NON_ADMIN_USER = {
        name: 'E2E Non-Admin User',
        email: 'e2e-nonadmin@example.com',
        password: 'Password123!',
    };

    test.beforeAll(async () => {
        // Create a non-admin user via artisan tinker (two-step to bypass $fillable)
        const artisanCmd = process.env.CI ? 'php artisan' : './vendor/bin/sail artisan';
        execSync(
            `${artisanCmd} tinker --execute="`
            + `\\App\\Models\\User::firstOrCreate(`
            + `['email'=>'${NON_ADMIN_USER.email}'],`
            + `['name'=>'${NON_ADMIN_USER.name}','password'=>bcrypt('${NON_ADMIN_USER.password}')]`
            + `);"`,
            { stdio: 'inherit', cwd: PROJECT_ROOT },
        );
        // Set email_verified_at via query builder (bypasses $fillable)
        execSync(
            `${artisanCmd} tinker --execute="`
            + `\\App\\Models\\User::where('email','${NON_ADMIN_USER.email}')->update(['email_verified_at'=>now()]);"`,
            { stdio: 'inherit', cwd: PROJECT_ROOT },
        );
    });

    base('non-admin cannot access admin routes', async ({ page }) => {
        // Log in as non-admin user
        await page.goto('/login');
        await page.getByLabel('Email').fill(NON_ADMIN_USER.email);
        await page.getByLabel('Password').fill(NON_ADMIN_USER.password);
        await page.getByRole('button', { name: /log in/i }).click();
        await page.waitForURL(/\/(dashboard|verify-email)/);
        if (page.url().includes('/verify-email')) {
            await page.goto('/dashboard');
        }
        await page.waitForURL('**/dashboard');

        // Attempt to access admin page — should get 403
        const response = await page.goto('/admin/global-vendor-requests');
        expect(response?.status()).toBe(403);
    });
});
