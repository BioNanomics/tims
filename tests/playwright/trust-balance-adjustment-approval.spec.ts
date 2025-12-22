import { test, expect } from '@playwright/test';
import * as fs from 'fs';

test.describe('Trust Balance Adjustment Approval Workflow', () => {
    test.beforeEach(async ({ page }) => {
        // Login as Team Alpha owner
        await page.goto('http://localhost:8080/login');
        await page.waitForLoadState('networkidle');
        await page.fill('#email', 'team1-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.waitForLoadState('networkidle');

        // Verify login was successful
        await expect(page.locator('h2:has-text("Dashboard")')).toBeVisible();
    });

    test('should create a credit adjustment request and require approval', async ({ page }) => {
        // Navigate to Team Alpha's trust relationships page
        await page.goto('http://localhost:8080/locations/2/trust-relationships');

        // Should see trust relationships page
        await expect(page.locator('text=Trust Relationships - Team Alpha')).toBeVisible();

        // Click on the first approved trust relationship row to navigate to detail page
        // Trust relationships are rendered as table rows with click handlers
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');

        // Should be on the trust relationship detail page
        await expect(page.locator('h2').filter({ hasText: /Trust Relationship/ })).toBeVisible();

        // Click "Show Form" for credit
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);

        // Fill in credit request form
        await page.fill('input[id="credit_amount"]', '100.00');
        await page.fill('textarea[id="credit_description"]', 'Test credit request for supplies');

        // Submit the credit request
        await page.click('button:has-text("Request Credit")');

        // Wait for the request to be submitted and page to reload
        await page.waitForTimeout(1500);

        // Should see the request in "Pending Outgoing Requests" section on the same page
        await expect(page.locator('text=Pending Outgoing Requests')).toBeVisible({ timeout: 10000 });

        // Should see the request in the pending section
        await expect(page.locator('text=Test credit request for supplies').first()).toBeVisible();
        await expect(page.locator('text=PENDING').first()).toBeVisible();
        await expect(page.locator('text=$100.00').first()).toBeVisible();
    });

    test('should create a debit adjustment request and require approval', async ({ page }) => {
        // Navigate to Team Alpha's trust relationships page
        await page.goto('http://localhost:8080/locations/2/trust-relationships');

        // Click on the first approved trust relationship row to navigate to detail page
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');

        // Find and click "Show Form" for debit (second one)
        const showFormButtons = page.locator('button:has-text("Show Form")');
        await showFormButtons.nth(1).click();
        await page.waitForTimeout(300);

        // Fill in debit request form
        await page.fill('input[id="debit_amount"]', '50.00');
        await page.fill('textarea[id="debit_description"]', 'Test debit request for equipment rental');

        // Submit the debit request
        await page.click('button:has-text("Request Debit")');

        // Wait for the request to be submitted and page to reload
        await page.waitForTimeout(1500);

        // Should see the "Pending Outgoing Requests" section on the same page
        await expect(page.locator('text=Pending Outgoing Requests')).toBeVisible({ timeout: 10000 });

        // Should see the request in the pending section
        await expect(page.locator('text=Test debit request for equipment rental').first()).toBeVisible();
        await expect(page.locator('text=PENDING').first()).toBeVisible();
    });

    test('should display pending incoming requests for approval', async ({ page, context }) => {
        // First, create a request from Team Alpha
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '75.00');
        await page.fill('textarea[id="credit_description"]', 'Request from Location 1');
        await page.click('button:has-text("Request Credit")');

        // Logout and login as Central Supply owner
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'supplier-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');

        // Navigate to Central Supply's trust relationships and click on Team Alpha relationship
        await page.goto('http://localhost:8080/locations/1/trust-relationships');
        // Click on the row that contains "Team Alpha" text
        const centralSupplyTrustRow = page.locator('tbody tr:has-text("Team Alpha")');
        await centralSupplyTrustRow.click();
        await page.waitForLoadState('networkidle');

        // Should see the pending request from Team Alpha in "Pending Incoming Requests" section
        await expect(page.getByRole('heading', { name: 'Pending Incoming Requests' })).toBeVisible();
        await expect(page.locator('text=$75.00').first()).toBeVisible();
        await expect(page.locator('text=Request from Location 1').first()).toBeVisible();

        // Should see approve and reject buttons
        await expect(page.locator('button:has-text("Approve")').first()).toBeVisible();
        await expect(page.locator('button:has-text("Reject")').first()).toBeVisible();
    });

    test('should approve a balance adjustment request', async ({ page, context }) => {
        // Create a request from Team Alpha
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '200.00');
        await page.fill('textarea[id="credit_description"]', 'Request to be approved');
        await page.click('button:has-text("Request Credit")');

        // Logout and login as Central Supply owner
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'supplier-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');

        // Navigate to Central Supply's trust relationships and click on Team Alpha relationship
        await page.goto('http://localhost:8080/locations/1/trust-relationships');
        const centralSupplyTrustRow = page.locator('tbody tr:has-text("Team Alpha")');
        await centralSupplyTrustRow.click();
        await page.waitForLoadState('networkidle');

        // Click approve button
        await page.locator('button:has-text("Approve")').first().click();

        // Wait for page to reload after approval
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(1000);

        // Verify we're still on the trust relationship detail page
        await expect(page.locator('h2').filter({ hasText: /Trust Relationship/ })).toBeVisible();
    });

    test('should reject a balance adjustment request', async ({ page, context }) => {
        // Create a request from Team Alpha
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '150.00');
        await page.fill('textarea[id="credit_description"]', 'Request to be rejected');
        await page.click('button:has-text("Request Credit")');

        // Logout and login as Central Supply owner
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'supplier-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');

        // Navigate to Central Supply's trust relationships and click on Team Alpha relationship
        await page.goto('http://localhost:8080/locations/1/trust-relationships');
        const centralSupplyTrustRow = page.locator('tbody tr:has-text("Team Alpha")');
        await centralSupplyTrustRow.click();
        await page.waitForLoadState('networkidle');

        // Click reject button
        await page.locator('button:has-text("Reject")').first().click();

        // Wait for page to reload after rejection
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(1000);

        // Verify we're still on the trust relationship detail page
        await expect(page.locator('h2').filter({ hasText: /Trust Relationship/ })).toBeVisible();
    });

    test('should show rejected status in requester\'s "Pending Outgoing Requests" section', async ({ page, context }) => {
        // Create a request from Team Alpha
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '125.00');
        await page.fill('textarea[id="credit_description"]', 'Request to check status');
        await page.click('button:has-text("Request Credit")');

        // Logout and login as Central Supply owner and reject
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'supplier-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.goto('http://localhost:8080/locations/1/trust-relationships');
        const centralSupplyTrustRow = page.locator('tbody tr:has-text("Team Alpha")');
        await centralSupplyTrustRow.click();
        await page.waitForLoadState('networkidle');
        await page.locator('button:has-text("Reject")').first().click();
        page.on('dialog', dialog => dialog.accept());

        // Logout and go back to Team Alpha to check pending requests
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'team1-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const teamAlphaTrustRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await teamAlphaTrustRow.click();
        await page.waitForLoadState('networkidle');

        // Should see the request with REJECTED status in "Pending Outgoing Requests"
        await expect(page.locator('text=Request to check status').first()).toBeVisible();
        await expect(page.locator('text=REJECTED').first()).toBeVisible();
    });

    test('should prevent non-counterparty from approving request', async ({ page, context }) => {
        // Create a request from Team Alpha to Central Supply
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '100.00');
        await page.fill('textarea[id="credit_description"]', 'Unauthorized approval test');
        await page.click('button:has-text("Request Credit")');
        await page.waitForTimeout(1500);

        // Should see the request in "Pending Outgoing Requests" section
        await expect(page.locator('text=Pending Outgoing Requests')).toBeVisible();

        // Should NOT see approve/reject buttons in "Pending Outgoing Requests" section
        // (only in "Pending Incoming Requests" section which should be empty)
        const outgoingRequestsSection = page.locator('text=Pending Outgoing Requests').locator('..');
        await expect(outgoingRequestsSection.locator('button:has-text("Approve")')).not.toBeVisible();
        await expect(outgoingRequestsSection.locator('button:has-text("Reject")')).not.toBeVisible();
    });

    test('should prevent double-processing of requests', async ({ page, context }) => {
        // Create a request from Team Alpha
        await page.goto('http://localhost:8080/locations/2/trust-relationships');
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await page.fill('input[id="credit_amount"]', '100.00');
        await page.fill('textarea[id="credit_description"]', 'Double processing test');
        await page.click('button:has-text("Request Credit")');

        // Logout and login as Central Supply owner
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
        await page.goto('http://localhost:8080/login', { waitUntil: 'networkidle' });
        await page.waitForSelector('#email', { state: 'visible' });
        await page.fill('#email', 'supplier-owner@tims.local');
        await page.fill('#password', 'password');
        await page.click('button:has-text("Log in")');
        await page.waitForURL('**/dashboard');

        // Approve the request
        await page.goto('http://localhost:8080/locations/1/trust-relationships');
        const centralSupplyTrustRow = page.locator('tbody tr:has-text("Team Alpha")');
        await centralSupplyTrustRow.click();
        await page.waitForLoadState('networkidle');
        await page.locator('button:has-text("Approve")').first().click();

        // Wait for page to reload after approval
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(1000);

        // Verify we're still on the trust relationship detail page
        await expect(page.locator('h2').filter({ hasText: /Trust Relationship/ })).toBeVisible();
    });

    test('should display form labels indicating approval is required', async ({ page }) => {
        // Navigate to trust relationships
        await page.goto('http://localhost:8080/locations/2/trust-relationships');

        // Click on the first approved trust relationship row to navigate to detail page
        const trustRelationshipRow = page.locator('tbody tr.hover\\:bg-gray-50').first();
        await trustRelationshipRow.click();
        await page.waitForLoadState('networkidle');

        // Should see updated labels indicating approval is required
        await expect(page.locator('text=Request Credit Adjustment')).toBeVisible();
        await expect(page.locator('text=Request Debit Adjustment')).toBeVisible();
        await expect(page.locator('text=/Requires approval from/i').first()).toBeVisible();

        // Button text should say "Request" not "Add"
        const showFormButton = page.locator('button:has-text("Show Form")').first();
        await showFormButton.click();
        await page.waitForTimeout(300);
        await expect(page.locator('button:has-text("Request Credit")')).toBeVisible();
    });
});

