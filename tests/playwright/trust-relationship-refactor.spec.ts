import { test, expect } from '@playwright/test';

test.describe('Trust Relationship Balance Refactor', () => {
    test.beforeEach(async ({ page }) => {
        // Login as Mady (owner of FRC 3494)
        await page.goto('http://localhost:8080/login');
        await page.fill('input[name="email"]', 'mady.stricker@gmail.com');
        await page.fill('input[name="password"]', 'password');
        await page.click('button[type="submit"]');
        await page.waitForURL('**/dashboard');
    });

    test('should display trust relationships with perspective-aware balances', async ({ page }) => {
        // Navigate to FRC 3494 (Team Alpha)
        await page.goto('http://localhost:8080/locations/1');
        
        // Click on Trust Accounts tab/link
        await page.click('text=Trust Accounts');
        
        // Should see trust relationships list
        await expect(page.locator('text=Trust Relationships')).toBeVisible();
        
        // Should see Central Supply relationship
        await expect(page.locator('text=Central Supply')).toBeVisible();
        
        // Should see perspective-aware balance display
        // If balance is negative, should show "You owe them"
        // If balance is positive, should show "They owe you"
        const balanceText = page.locator('text=/You owe them|They owe you|Balance is even/');
        await expect(balanceText).toBeVisible();
    });

    test('should add credit to trust relationship with required description', async ({ page }) => {
        // Navigate to trust account detail page
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Try to add credit without description (should fail)
        await page.fill('input[name="amount"]', '50.00');
        await page.click('button:has-text("Add Credit")');
        
        // Should see validation error
        await expect(page.locator('text=/description.*required/i')).toBeVisible();
        
        // Now add credit with valid description
        await page.fill('input[name="description"]', 'Test credit for supplies');
        await page.click('button:has-text("Add Credit")');
        
        // Should redirect back and show success
        await page.waitForURL('**/locations/1/trust-accounts/2');
        await expect(page.locator('text=/success|updated/i')).toBeVisible();
        
        // Should see the transaction in the list
        await expect(page.locator('text=Test credit for supplies')).toBeVisible();
    });

    test('should require description to be at least 3 characters', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Try with 2-character description
        await page.fill('input[name="amount"]', '25.00');
        await page.fill('input[name="description"]', 'ab');
        await page.click('button:has-text("Add Credit")');
        
        // Should see validation error
        await expect(page.locator('text=/description.*at least 3/i')).toBeVisible();
    });

    test('should debit trust relationship with required description', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Add debit with valid description
        await page.fill('input[name="amount"]', '30.00');
        await page.fill('input[name="description"]', 'Debit for equipment rental');
        await page.click('button:has-text("Remove Credit")');
        
        // Should redirect back and show success
        await page.waitForURL('**/locations/1/trust-accounts/2');
        await expect(page.locator('text=/success|updated/i')).toBeVisible();
        
        // Should see the transaction in the list
        await expect(page.locator('text=Debit for equipment rental')).toBeVisible();
    });

    test('should update charge settings for trust relationship', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Click on settings/edit button
        await page.click('text=Settings');
        
        // Change charge setting to "always"
        await page.click('input[value="always"]');
        
        // Add notes
        await page.fill('textarea[name="notes"]', 'Updated charge setting for testing');
        
        // Save settings
        await page.click('button:has-text("Save Settings")');
        
        // Should redirect back and show success
        await page.waitForURL('**/locations/1/trust-accounts/2');
        await expect(page.locator('text=/success|updated/i')).toBeVisible();
        
        // Should see updated charge setting
        await expect(page.locator('text=Always charge')).toBeVisible();
    });

    test('should filter transactions by type', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Select "credit" filter
        await page.selectOption('select[name="type"]', 'credit');
        
        // Should only show credit transactions
        await expect(page.locator('text=Credit')).toBeVisible();
        
        // Select "debit" filter
        await page.selectOption('select[name="type"]', 'debit');
        
        // Should only show debit transactions
        await expect(page.locator('text=Debit')).toBeVisible();
    });

    test('should display balance_after for each transaction', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Should see "Balance After" column or text
        await expect(page.locator('text=Balance After')).toBeVisible();
        
        // Should see balance values (formatted as currency)
        await expect(page.locator('text=/\\$[0-9,]+\\.[0-9]{2}/')).toBeVisible();
    });

    test('should show transfer link for transfer_charge transactions', async ({ page }) => {
        await page.goto('http://localhost:8080/locations/1/trust-accounts/2');
        
        // Look for transfer charge transactions
        const transferChargeRow = page.locator('text=Transfer Charge').first();
        
        if (await transferChargeRow.isVisible()) {
            // Should have a link to the transfer
            await expect(page.locator('a:has-text("View Transfer")')).toBeVisible();
        }
    });
});

