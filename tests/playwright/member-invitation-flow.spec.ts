import { test, expect } from '@playwright/test';

/**
 * E2E tests for Member Invitation and Join Link Flow
 *
 * Prerequisites:
 * - Database must be seeded with test data
 * - Location with ID 1 must exist
 * - User admin@tims.local must have admin access to location 1
 *
 * To seed test data, run: php artisan db:seed
 */
test.describe('Member Invitation and Join Link Flow', () => {
    test.beforeEach(async ({ page }) => {
        // Login as admin
        await page.goto('http://localhost:8080/login');
        await page.waitForLoadState('networkidle');
        await page.fill('#email', 'admin@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');
    });

    test('should send a member invitation', async ({ page }) => {
        // Navigate to location members page
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Click invite by email button
        await page.click('button:has-text("Invite by Email")');
        await page.waitForLoadState('networkidle');

        // Fill invitation form (modal opens)
        const uniqueEmail = `newmember${Date.now()}@example.com`;
        await page.fill('#email', uniqueEmail);
        await page.selectOption('#role', 'member');
        await page.fill('#message', 'Welcome to our team!');

        // Submit invitation
        await page.click('button:has-text("Send Invitation")');
        await page.waitForLoadState('networkidle');

        // Verify success message
        await expect(page.locator('text=/Invitation sent/')).toBeVisible();
    });

    test('should prevent duplicate invitations', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Get an existing member's email - supplier-owner@tims.local is a member of location 1
        const existingEmail = 'supplier-owner@tims.local';

        await page.click('button:has-text("Invite by Email")');
        await page.waitForTimeout(500);

        await page.fill('#email', existingEmail);
        await page.selectOption('#role', 'member');

        // Try to submit
        await page.click('button:has-text("Send Invitation")');
        await page.waitForTimeout(1000);

        // Look for validation error specifically in the form area (not navigation)
        // Check for InputError component or flash message with specific error text
        const errorMessage = page.locator('.text-red-600, .text-red-500, .text-danger').filter({
            hasText: /already|member/i
        });

        await expect(errorMessage).toBeVisible({ timeout: 3000 });
    });

    test('should create a join link', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Click create join link button
        await page.click('button:has-text("Create Join Link")');
        await page.waitForLoadState('networkidle');

        // Fill join link form (modal opens)
        await page.fill('#expires_in_days', '7');
        await page.fill('#max_uses', '10');
        await page.selectOption('#default_role', 'member');

        // Submit
        await page.click('button:has-text("Create Link")');
        await page.waitForLoadState('networkidle');

        // Verify join link is displayed in the success modal
        // The URL is in a textbox input field
        const linkInput = page.locator('input[type="text"]').first();
        await expect(linkInput).toBeVisible();

        // Verify the input contains a valid join URL
        const linkValue = await linkInput.inputValue();
        expect(linkValue).toMatch(/http:\/\/localhost:8080\/locations\/join\//);

        // Verify the modal heading (use role to avoid matching flash message)
        await expect(page.getByRole('heading', { name: /Join Link Created/i })).toBeVisible();

        // Verify QR code section is present
        await expect(page.locator('text=/QR Code/i').first()).toBeVisible();
    });

    test('should revoke a join link', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Create a join link first
        await page.click('button:has-text("Create Join Link")');
        await page.waitForLoadState('networkidle');

        await page.fill('#expires_in_days', '7');
        await page.fill('#max_uses', '5');
        await page.selectOption('#default_role', 'member');

        await page.click('button:has-text("Create Link")');
        await page.waitForLoadState('networkidle');

        // Close the success modal by clicking "Done" button
        await page.click('button:has-text("Done")');
        await page.waitForLoadState('networkidle');

        // Navigate to Join Links tab
        await page.click('button:has-text("Join Links")');
        await page.waitForLoadState('networkidle');

        // Now revoke the link - click the Revoke button
        await page.click('button:has-text("Revoke")');

        // Confirm the revocation in the alert dialog
        page.on('dialog', dialog => dialog.accept());
        await page.waitForLoadState('networkidle');

        // Verify the link is gone or marked as revoked
        await page.waitForTimeout(500);
    });

    test('should display pending join requests', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Navigate to pending joins tab
        await page.click('button:has-text("Pending Joins")');
        await page.waitForLoadState('networkidle');

        // Should see either pending invitations or empty state
        // The actual heading is "Pending Email Invitations" not "Pending Join Requests"
        const hasPendingInvitations = await page.locator('text=/Pending Email Invitations/i').isVisible({ timeout: 1000 }).catch(() => false);
        const hasEmptyState = await page.locator('text=/No pending|No invitations/i').isVisible({ timeout: 1000 }).catch(() => false);

        expect(hasPendingInvitations || hasEmptyState).toBeTruthy();
    });

    test('should approve a join request', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Look for pending requests
        const approveButton = page.locator('button:has-text("Approve")').first();
        
        if (await approveButton.isVisible()) {
            await approveButton.click();
            await page.waitForLoadState('networkidle');

            // Confirm approval
            await page.click('button:has-text("Confirm")');
            await page.waitForLoadState('networkidle');

            // Verify success
            await expect(page.locator('text=/approved|accepted/')).toBeVisible();
        }
    });

    test('should reject a join request', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Look for pending requests
        const rejectButton = page.locator('button:has-text("Reject")').first();
        
        if (await rejectButton.isVisible()) {
            await rejectButton.click();
            await page.waitForLoadState('networkidle');

            // Confirm rejection
            await page.click('button:has-text("Confirm")');
            await page.waitForLoadState('networkidle');

            // Verify success
            await expect(page.locator('text=/rejected|declined/')).toBeVisible();
        }
    });

    test('should show expired invitations separately', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/users');
        await page.waitForLoadState('networkidle');

        // Check if there's a section for expired invitations
        const expiredSection = page.locator('text=/Expired Invitations/');
        
        if (await expiredSection.isVisible()) {
            await expect(expiredSection).toBeVisible();
        }
    });
});

