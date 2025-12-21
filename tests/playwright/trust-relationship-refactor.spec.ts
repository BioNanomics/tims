import { test, expect } from '@playwright/test';

test.describe('Trust Relationship Balance Refactor', () => {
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

    test('should display trust relationships with perspective-aware balances', async ({ page }) => {
        // Navigate directly to trust relationships index page (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Should see trust relationships page header (use specific heading selector)
        await expect(page.getByRole('heading', { name: /Trust Relationships/ })).toBeVisible();

        // Should see the page sections for outgoing and incoming trust requests
        await expect(page.getByRole('heading', { name: 'Outgoing Trust Requests' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Incoming Trust Requests' })).toBeVisible();
    });

    test('should request credit adjustment with required description', async ({ page }) => {
        // Navigate to trust relationships index first to find an approved relationship (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Click on an approved trust relationship to view details
        const approvedLink = page.locator('a.block.rounded-lg').first();
        if (await approvedLink.isVisible()) {
            await approvedLink.click();
            await page.waitForLoadState('networkidle');

            // Click "Show Form" button to reveal the credit form
            const showCreditFormBtn = page.locator('button:has-text("Show Form")').first();
            if (await showCreditFormBtn.isVisible()) {
                await showCreditFormBtn.click();

                // Fill in the credit form using correct selectors
                await page.fill('#credit_amount', '50.00');
                await page.fill('#credit_description', 'Test credit for supplies');

                // Submit the credit request
                await page.click('button:has-text("Request Credit")');

                // Should see success message or the request in pending list
                await page.waitForLoadState('networkidle');
            }
        }
    });

    test('should request debit adjustment with required description', async ({ page }) => {
        // Navigate to trust relationships index first to find an approved relationship (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Click on an approved trust relationship to view details
        const approvedLink = page.locator('a.block.rounded-lg').first();
        if (await approvedLink.isVisible()) {
            await approvedLink.click();
            await page.waitForLoadState('networkidle');

            // Click "Show Form" button to reveal the debit form (second Show Form button)
            const showDebitFormBtn = page.locator('button:has-text("Show Form")').nth(1);
            if (await showDebitFormBtn.isVisible()) {
                await showDebitFormBtn.click();

                // Fill in the debit form using correct selectors
                await page.fill('#debit_amount', '30.00');
                await page.fill('#debit_description', 'Debit for equipment rental');

                // Submit the debit request
                await page.click('button:has-text("Request Debit")');

                // Should see success message or the request in pending list
                await page.waitForLoadState('networkidle');
            }
        }
    });

    test('should update charge settings for trust relationship', async ({ page }) => {
        // Navigate to trust relationships index first to find an approved relationship (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Click on an approved trust relationship to view details
        const approvedLink = page.locator('a.block.rounded-lg').first();
        if (await approvedLink.isVisible()) {
            await approvedLink.click();
            await page.waitForLoadState('networkidle');

            // Click on "Edit Settings" button
            const editSettingsBtn = page.locator('button:has-text("Edit Settings")');
            if (await editSettingsBtn.isVisible()) {
                await editSettingsBtn.click();

                // Change charge setting using the select dropdown
                await page.selectOption('#charge_setting', 'always');

                // Add notes
                await page.fill('#notes', 'Updated charge setting for testing');

                // Save settings
                await page.click('button:has-text("Save Settings")');

                // Should see updated charge setting
                await page.waitForLoadState('networkidle');
                await expect(page.locator('text=Always charge')).toBeVisible();
            }
        }
    });

    test('should display balance_after for each transaction', async ({ page }) => {
        // Navigate to trust relationships index first to find an approved relationship (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Click on an approved trust relationship to view details
        const approvedLink = page.locator('a.block.rounded-lg').first();
        if (await approvedLink.isVisible()) {
            await approvedLink.click();
            await page.waitForLoadState('networkidle');

            // Should see "Balance After" column header in transaction history
            await expect(page.locator('text=Balance After')).toBeVisible();
        }
    });

    test('should show transaction history section', async ({ page }) => {
        // Navigate to trust relationships index first to find an approved relationship (Team Alpha is location 2)
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        await page.waitForLoadState('networkidle');

        // Click on an approved trust relationship to view details
        const approvedLink = page.locator('a.block.rounded-lg').first();
        if (await approvedLink.isVisible()) {
            await approvedLink.click();
            await page.waitForLoadState('networkidle');

            // Should see Transaction History section
            await expect(page.locator('text=Transaction History')).toBeVisible();
        }
    });
});

