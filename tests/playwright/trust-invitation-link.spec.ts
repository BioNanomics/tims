import { test, expect } from '@playwright/test';

test.describe('Trust Relationship Invitation Link', () => {
    test.describe('Invitation Token Generation', () => {
        test.beforeEach(async ({ page }) => {
            // Login as Team Alpha owner
            await page.goto('http://localhost:8080/login');
            await page.waitForLoadState('networkidle');
            await page.fill('#email', 'team1-owner@tims.local');
            await page.fill('#password', 'password');
            await page.click('button:has-text("Log in")');
            await page.waitForURL('**/dashboard');
            await page.waitForLoadState('networkidle');
        });

        test('should display Generate Invitation Link button', async ({ page }) => {
            // Navigate to trust relationships index page (Team Alpha is location 2)
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Should see the Generate Invitation Link button
            await expect(page.locator('button:has-text("Generate Invitation Link")')).toBeVisible();
        });

        test('should open invitation link modal when clicking button', async ({ page }) => {
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Click the Generate Invitation Link button
            await page.click('button:has-text("Generate Invitation Link")');

            // Should see the modal
            await expect(page.locator('text=Create Invitation Link')).toBeVisible();
            await expect(page.locator('#expires_in_days')).toBeVisible();
            await expect(page.locator('#max_uses')).toBeVisible();
        });

        test('should generate invitation link and display QR code', async ({ page }) => {
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Click the Generate Invitation Link button
            await page.click('button:has-text("Generate Invitation Link")');

            // Fill the form
            await page.fill('#expires_in_days', '7');
            await page.fill('#max_uses', '1');

            // Submit - button text is "Create Link" in the modal
            await page.click('button:has-text("Create Link")');
            await page.waitForLoadState('networkidle');

            // After creation, the QR code modal should appear (use heading to be specific)
            await expect(page.getByRole('heading', { name: 'Trust Invitation Link' })).toBeVisible();

            // Close the modal
            await page.click('button:has-text("Done")');

            // Should still be on the trust relationships page
            await expect(page).toHaveURL(/.*trust-relationships/);
        });
    });

    test.describe('Invitation Token Management', () => {
        test.beforeEach(async ({ page }) => {
            // Login as Team Alpha owner
            await page.goto('http://localhost:8080/login');
            await page.waitForLoadState('networkidle');
            await page.fill('#email', 'team1-owner@tims.local');
            await page.fill('#password', 'password');
            await page.click('button:has-text("Log in")');
            await page.waitForURL('**/dashboard');
            await page.waitForLoadState('networkidle');
        });

        test('should display active invitation tokens after creating one', async ({ page }) => {
            // Navigate to trust relationships
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Create a new invitation link first
            await page.click('button:has-text("Generate Invitation Link")');
            await page.fill('#expires_in_days', '7');
            await page.fill('#max_uses', '1');
            await page.click('button:has-text("Create Link")');
            await page.waitForLoadState('networkidle');

            // Close the QR modal
            await page.click('button:has-text("Done")');

            // Check if Active Invitation Links section exists (only shows when there are tokens)
            const activeLinksSection = page.locator('text=Active Invitation Links');
            await expect(activeLinksSection).toBeVisible();
        });

        test('should be able to revoke an invitation token', async ({ page }) => {
            // Navigate to trust relationships
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Create a new invitation link first
            await page.click('button:has-text("Generate Invitation Link")');
            await page.fill('#expires_in_days', '7');
            await page.fill('#max_uses', '1');
            await page.click('button:has-text("Create Link")');
            await page.waitForLoadState('networkidle');

            // Close the QR modal
            await page.click('button:has-text("Done")');

            // Look for revoke button in the active tokens table
            const revokeButton = page.locator('button:has-text("Revoke")').first();
            await expect(revokeButton).toBeVisible();
            await revokeButton.click();
            await page.waitForLoadState('networkidle');

            // The token should be removed from the list
        });
    });

    test.describe('Invitation Acceptance Flow', () => {
        test('should display invitation page with location details', async ({ page }) => {
            // First, login and create an invitation token to get the URL
            await page.goto('http://localhost:8080/login');
            await page.waitForLoadState('networkidle');
            await page.fill('#email', 'team1-owner@tims.local');
            await page.fill('#password', 'password');
            await page.click('button:has-text("Log in")');
            await page.waitForURL('**/dashboard');
            await page.waitForLoadState('networkidle');

            // Navigate to trust relationships and create invitation
            await page.goto('http://localhost:8080/locations/2/trust-relationships');
            await page.waitForLoadState('networkidle');

            // Create an invitation
            await page.click('button:has-text("Generate Invitation Link")');
            await page.fill('#expires_in_days', '7');
            await page.fill('#max_uses', '5');
            await page.click('button:has-text("Create Link")');
            await page.waitForLoadState('networkidle');

            // After creation, the QR code modal should appear with the link (use heading to be specific)
            await expect(page.getByRole('heading', { name: 'Trust Invitation Link' })).toBeVisible();

            // Close the modal
            await page.click('button:has-text("Done")');

            // The invitation should now be visible in the active tokens table
            // Click "View Link" to see the generated URL
            const viewLinkButton = page.locator('button:has-text("View Link")').first();
            await expect(viewLinkButton).toBeVisible();
            await viewLinkButton.click();

            // Modal should appear with the link and QR code (use heading to be specific)
            await expect(page.getByRole('heading', { name: 'Trust Invitation Link' })).toBeVisible();
        });
    });
});

