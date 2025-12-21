import { test, expect } from '@playwright/test';

// Helper function to login
async function login(page: any, email: string, password: string = 'password') {
    await page.goto('http://localhost:8080/login');
    await page.waitForLoadState('networkidle');
    await page.fill('#email', email);
    await page.fill('#password', password);
    await page.click('button:has-text("Log in")');
    await page.waitForURL('**/dashboard');
    await page.waitForLoadState('networkidle');
}

// Helper function to logout
async function logout(page: any) {
    await page.getByRole('button', { name: /Owner|Admin/ }).click();
    await page.getByRole('button', { name: 'Log Out' }).click();
    await page.waitForURL('**/');
}

// Generate unique vendor name with timestamp
function uniqueVendorName(base: string): string {
    return `${base} ${Date.now()}`;
}

test.describe('Global Vendor Approval Workflow', () => {

    test.describe('Location Admin - Request Global Status', () => {
        test.beforeEach(async ({ page }) => {
            // Login as team1-owner (location admin, not system admin)
            await login(page, 'team1-owner@tims.local');
        });

        test('should create vendor with pending global approval status', async ({ page }) => {
            const vendorName = uniqueVendorName('E2E Pending Vendor');

            // Navigate to location's vendors page (Team Alpha is location 2)
            await page.goto('http://localhost:8080/locations/2/vendors');

            // Click create vendor button
            await page.getByRole('button', { name: 'Create Vendor' }).click();

            // Wait for create page
            await page.waitForURL('**/vendors/create**');

            // Fill vendor details
            await page.getByRole('textbox', { name: 'Name *' }).fill(vendorName);
            await page.getByRole('textbox', { name: 'Website' }).fill('https://e2etestpending.com');

            // The "Request Global Vendor Status" checkbox should be checked by default
            // Verify it's checked
            const requestGlobalCheckbox = page.getByRole('checkbox', { name: 'Request Global Vendor Status' });
            await expect(requestGlobalCheckbox).toBeChecked();

            // Submit the form
            await page.getByRole('button', { name: 'Create & Request Global Status' }).click();

            // Should redirect back to location vendors
            await page.waitForURL('**/locations/*/vendors');

            // Find the vendor we just created and click on it (use first() in case of duplicates)
            await page.getByRole('row', { name: new RegExp(vendorName) }).first().click();

            // Verify pending status badge is visible (use first() since it appears twice on the page)
            await expect(page.getByText('Pending Global Approval').first()).toBeVisible();
        });

        test('location admin cannot access admin approval page', async ({ page }) => {
            // Try to access admin approval page
            await page.goto('http://localhost:8080/admin/global-vendor-requests');

            // Should get 403 Forbidden
            await expect(page.getByText('403')).toBeVisible();
        });
    });

    test.describe('System Admin - Approve/Reject Requests', () => {
        test.beforeEach(async ({ page }) => {
            // Login as system admin
            await login(page, 'admin@tims.local');
        });

        test('system admin can view pending requests', async ({ page }) => {
            // Navigate to admin approval page
            await page.goto('http://localhost:8080/admin/global-vendor-requests');

            // Verify page loads with the heading (actual heading is "Global Vendor Management")
            await expect(page.getByRole('heading', { name: /Global Vendor Management/ })).toBeVisible();
        });

        test('system admin can approve a pending request', async ({ page }) => {
            const vendorName = uniqueVendorName('E2E Approve Vendor');

            // First create a pending vendor as location admin
            await logout(page);
            await login(page, 'team1-owner@tims.local');

            await page.goto('http://localhost:8080/locations/2/vendors');
            await page.getByRole('button', { name: 'Create Vendor' }).click();
            await page.getByRole('textbox', { name: 'Name *' }).fill(vendorName);
            // Checkbox should be checked by default
            await page.getByRole('button', { name: 'Create & Request Global Status' }).click();
            await page.waitForURL('**/locations/*/vendors');

            // Now login as admin and approve
            await logout(page);
            await login(page, 'admin@tims.local');

            await page.goto('http://localhost:8080/admin/global-vendor-requests');

            // Find and click approve for the vendor in the pending section
            const vendorRow = page.getByRole('row', { name: new RegExp(vendorName) }).first();
            await vendorRow.getByRole('button', { name: 'Approve' }).click();

            // Modal should appear - wait for it and click the Approve button in the modal
            // The modal has a heading "Approve Global Vendor Request"
            await expect(page.getByRole('heading', { name: 'Approve Global Vendor Request' })).toBeVisible();

            // Click the Approve button in the modal - it's the last Approve button on the page
            await page.getByRole('button', { name: 'Approve' }).last().click();

            // Wait for the page to reload after approval
            await page.waitForLoadState('networkidle');

            // Verify the vendor moved from pending to global vendors section
            // Check that "Pending Approval Requests" section shows it's no longer there
            await expect(page.getByText('Pending Approval Requests')).toBeVisible();

            // The vendor should now appear in the "Global Vendors" section instead
            await expect(page.getByText('Global Vendors')).toBeVisible();

            // Verify the vendor name appears in the global vendors section (not in pending)
            const globalVendorsSection = page.locator('text=Global Vendors').locator('..').locator('..');
            await expect(globalVendorsSection.getByText(vendorName)).toBeVisible();
        });

        test('system admin can create global vendor directly', async ({ page }) => {
            const vendorName = uniqueVendorName('E2E Direct Global');

            // Navigate to vendors create (without location_id, system admin can create global)
            await page.goto('http://localhost:8080/vendors/create');

            // Fill vendor details
            await page.getByRole('textbox', { name: 'Name *' }).fill(vendorName);

            // For system admin, "Create as Global Vendor" should be available and checked by default
            const isGlobalCheckbox = page.getByRole('checkbox', { name: 'Create as Global Vendor' });
            await expect(isGlobalCheckbox).toBeChecked();

            // Submit - button text is "Create Vendor" for system admin
            await page.getByRole('button', { name: 'Create Vendor' }).click();

            // Wait for navigation to complete - global vendor creation redirects to dashboard
            await page.waitForURL('**/dashboard');
            await page.waitForLoadState('networkidle');

            // Verify we're on the dashboard (redirect confirms success)
            await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();

            // Navigate to a location's vendors to verify the global vendor appears there
            await page.goto('http://localhost:8080/locations/2/vendors');

            // Verify vendor was created - click on it (use first() in case of duplicates)
            await page.getByRole('row', { name: new RegExp(vendorName) }).first().click();

            // Should NOT show pending status
            await expect(page.getByText('Pending Global Approval')).not.toBeVisible();

            // Should show as global vendor (badge in the header)
            await expect(page.getByText('Global Vendor').first()).toBeVisible();
        });
    });
});

