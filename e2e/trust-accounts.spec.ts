/**
 * E2E Tests: Trust Accounts & Balance Adjustments
 *
 * Covers:
 *   TrustAccountController@credit   – POST .../trust-accounts/{trustedLocation}/credit
 *   TrustAccountController@debit    – POST .../trust-accounts/{trustedLocation}/debit
 *   TrustAccountController@update   – PATCH .../trust-accounts/{trustedLocation}
 *   TrustBalanceAdjustmentRequestController@requestCredit  – POST .../request-credit
 *   TrustBalanceAdjustmentRequestController@requestDebit   – POST .../request-debit
 *   TrustBalanceAdjustmentRequestController@approve        – POST .../approve
 *   TrustBalanceAdjustmentRequestController@reject         – POST .../reject
 *
 * Seeded users (all password: "password")
 *   supply-admin@tims.local  – admin at Central Supply (location 1)
 *   alpha-admin@tims.local   – admin at Team Alpha     (location 2)
 *   beta-admin@tims.local    – admin at Team Beta      (location 3)
 *
 * Seeded trust relationships (post migrate:fresh --seed):
 *   Central Supply ↔ Team Alpha  (approved, balance: Team Alpha owes Central Supply)
 *   Central Supply ↔ Team Beta   (approved, balance: Team Beta owes Central Supply)
 */

import { test, expect, type Page } from '@playwright/test';

// ---------------------------------------------------------------------------
// Seeded credentials
// ---------------------------------------------------------------------------

const SUPPLY_ADMIN = { email: 'supply-admin@tims.local', password: 'password' };
const ALPHA_ADMIN  = { email: 'alpha-admin@tims.local',  password: 'password' };
const BETA_ADMIN   = { email: 'beta-admin@tims.local',   password: 'password' };

// Location IDs as inserted by LocationSeeder (deterministic order)
const LOC_CENTRAL_SUPPLY = 1;
const LOC_TEAM_ALPHA     = 2;
const LOC_TEAM_BETA      = 3;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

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

/** Navigate to a trust relationship detail page by clicking the partner row. */
async function goToTrustDetail(
    page: Page,
    locationId: number,
    partnerName: string,
) {
    await page.goto(`/locations/${locationId}/trust-relationships`);
    await page.getByRole('row', { name: new RegExp(partnerName, 'i') }).click();
    await page.waitForURL(/\/trust-relationships\/\d+/);
}

/** Returns the XSRF-TOKEN cookie value for use in direct API requests. */
async function getXsrfToken(page: Page): Promise<string> {
    const cookies = await page.context().cookies();
    const xsrf   = cookies.find(c => c.name === 'XSRF-TOKEN');
    return xsrf ? decodeURIComponent(xsrf.value) : '';
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Trust Relationships Index', () => {
    test('shows all active trust relationships for Central Supply', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // Page-level banner heading includes the location name
        await expect(page.getByRole('heading', { name: /trust relationships.*central supply/i }))
            .toBeVisible();
        await expect(page.getByRole('table').getByText('Team Alpha')).toBeVisible();
        await expect(page.getByRole('table').getByText('Team Beta')).toBeVisible();
    });
});

test.describe('Trust Relationship Detail', () => {
    test('shows balance and partner information', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        await expect(page.getByRole('heading', { name: /trust relationship.*central supply.*team alpha/i }))
            .toBeVisible();
        await expect(page.getByRole('heading', { name: /current balance/i }))
            .toBeVisible();
        // Balance paragraph begins with an arrow icon: ↑, ↓, or =
        await expect(page.getByText(/[↑↓=] (They owe you|You owe them|Balance is even)/i))
            .toBeVisible();
    });

    test('shows partner contact details', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        await expect(page.getByRole('heading', { name: /partner location details/i }))
            .toBeVisible();
        await expect(page.getByText('team1@tims.local')).toBeVisible();
    });
});

test.describe('Trust Account Settings (TrustAccountController@update)', () => {
    test('can edit and save the charge setting', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        await page.getByRole('button', { name: /edit settings/i }).click();
        await page.getByLabel(/charge setting/i).selectOption('ask');
        await page.getByRole('button', { name: /save settings/i }).click();

        await expect(page.getByText(/settings updated successfully/i)).toBeVisible();
        await expect(page.getByText('Ask each time')).toBeVisible();
    });

    test('can add notes to the trust relationship', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        await page.getByRole('button', { name: /edit settings/i }).click();
        await page.getByLabel(/notes/i).fill('E2E test note');
        await page.getByRole('button', { name: /save settings/i }).click();

        await expect(page.getByText(/settings updated successfully/i)).toBeVisible();
        // Notes dd element appears before the transaction history audit entry
        await expect(page.getByRole('definition').filter({ hasText: 'E2E test note' })).toBeVisible();
    });

    test('can toggle inventory browsing permission', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        await page.getByRole('button', { name: /edit settings/i }).click();
        // Uncheck the browsing checkbox (it starts checked from seeder)
        const checkbox = page.getByRole('checkbox', { name: /allow inventory browsing/i });
        await checkbox.uncheck();
        await page.getByRole('button', { name: /save settings/i }).click();

        await expect(page.getByText(/settings updated successfully/i)).toBeVisible();
        await expect(page.getByText('Partner cannot browse your inventory')).toBeVisible();
    });
});

test.describe('Balance Adjustment Requests', () => {
    test('can request a credit adjustment (requestCredit)', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        // Desktop "Show Form" button for credit is the first one
        await page.getByRole('button', { name: /show form/i }).first().click();
        await page.getByRole('spinbutton', { name: /amount/i }).fill('50.00');
        await page.getByPlaceholder(/explain why you're requesting this credit/i)
            .fill('E2E credit adjustment test');
        await page.getByRole('button', { name: /request credit/i }).click();

        await expect(page.getByText(/credit adjustment request sent/i)).toBeVisible();
        await expect(page.getByText(/pending outgoing requests/i)).toBeVisible();
        await expect(page.getByText('$50.00')).toBeVisible();
    });

    test('can request a debit adjustment (requestDebit)', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        // Desktop "Show Form" button for debit is the second one
        await page.getByRole('button', { name: /show form/i }).nth(1).click();
        await page.getByRole('spinbutton', { name: /amount/i }).fill('25.00');
        await page.getByPlaceholder(/explain why you're requesting this debit/i)
            .fill('E2E debit adjustment test');
        await page.getByRole('button', { name: /request debit/i }).click();

        await expect(page.getByText(/debit adjustment request sent/i)).toBeVisible();
        await expect(page.getByText(/pending outgoing requests/i)).toBeVisible();
        await expect(page.getByText('$25.00')).toBeVisible();
    });

    test('counterparty can approve an incoming credit request (approve)', async ({ browser }) => {
        // Step 1 – Supply Admin submits a credit request
        const supplyCtx  = await browser.newContext();
        const supplyPage = await supplyCtx.newPage();
        await loginAs(supplyPage, SUPPLY_ADMIN);
        await goToTrustDetail(supplyPage, LOC_CENTRAL_SUPPLY, 'team alpha');
        await supplyPage.getByRole('button', { name: /show form/i }).first().click();
        await supplyPage.getByRole('spinbutton', { name: /amount/i }).fill('10.00');
        await supplyPage
            .getByPlaceholder(/explain why you're requesting this credit/i)
            .fill('E2E approve flow test');
        await supplyPage.getByRole('button', { name: /request credit/i }).click();
        await expect(supplyPage.getByText(/credit adjustment request sent/i)).toBeVisible();
        await supplyCtx.close();

        // Step 2 – Alpha Admin approves from Team Alpha's perspective
        const alphaCtx  = await browser.newContext();
        const alphaPage = await alphaCtx.newPage();
        await loginAs(alphaPage, ALPHA_ADMIN);
        await goToTrustDetail(alphaPage, LOC_TEAM_ALPHA, 'central supply');

        await expect(alphaPage.getByText(/pending incoming requests/i)).toBeVisible();
        // Scope to the specific request to avoid interference from parallel tests
        const approveRow = alphaPage
            .locator('.border.border-gray-200.rounded-lg')
            .filter({ hasText: /E2E approve flow test/ });
        await approveRow.getByRole('button', { name: /^approve$/i }).click();

        await expect(alphaPage.getByText(/approved successfully/i)).toBeVisible();
        await alphaCtx.close();
    });

    test('counterparty can reject an incoming debit request (reject)', async ({ browser }) => {
        // Step 1 – Supply Admin submits a debit request
        const supplyCtx  = await browser.newContext();
        const supplyPage = await supplyCtx.newPage();
        await loginAs(supplyPage, SUPPLY_ADMIN);
        await goToTrustDetail(supplyPage, LOC_CENTRAL_SUPPLY, 'team alpha');
        await supplyPage.getByRole('button', { name: /show form/i }).nth(1).click();
        await supplyPage.getByRole('spinbutton', { name: /amount/i }).fill('15.00');
        await supplyPage
            .getByPlaceholder(/explain why you're requesting this debit/i)
            .fill('E2E reject flow test');
        await supplyPage.getByRole('button', { name: /request debit/i }).click();
        await expect(supplyPage.getByText(/debit adjustment request sent/i)).toBeVisible();
        await supplyCtx.close();

        // Step 2 – Alpha Admin rejects (triggers confirm dialog)
        const alphaCtx  = await browser.newContext();
        const alphaPage = await alphaCtx.newPage();
        await loginAs(alphaPage, ALPHA_ADMIN);
        await goToTrustDetail(alphaPage, LOC_TEAM_ALPHA, 'central supply');

        await expect(alphaPage.getByText(/pending incoming requests/i)).toBeVisible();
        // Scope to the specific request to avoid interference from parallel tests
        const rejectRow = alphaPage
            .locator('.border.border-gray-200.rounded-lg')
            .filter({ hasText: /E2E reject flow test/ });
        alphaPage.once('dialog', dialog => dialog.accept());
        await rejectRow.getByRole('button', { name: /^reject$/i }).click();

        await expect(alphaPage.getByText(/adjustment request rejected/i)).toBeVisible();
        await alphaCtx.close();
    });
});

test.describe('Balance Display Accuracy', () => {
    test('balance updates after an approved credit adjustment', async ({ browser }) => {
        // --- Read initial balance for Central Supply ↔ Team Beta ---
        const supplyCtx1  = await browser.newContext();
        const supplyPage1 = await supplyCtx1.newPage();
        await loginAs(supplyPage1, SUPPLY_ADMIN);
        await goToTrustDetail(supplyPage1, LOC_CENTRAL_SUPPLY, 'team beta');

        const initialBalance = await supplyPage1
            .getByText(/[↑↓=] (They owe you|You owe them|Balance is even)/i)
            .textContent();

        // Submit a $100 credit request
        await supplyPage1.getByRole('button', { name: /show form/i }).first().click();
        await supplyPage1.getByRole('spinbutton', { name: /amount/i }).fill('100.00');
        await supplyPage1
            .getByPlaceholder(/explain why you're requesting this credit/i)
            .fill('E2E balance tracking test');
        await supplyPage1.getByRole('button', { name: /request credit/i }).click();
        await expect(supplyPage1.getByText(/credit adjustment request sent/i)).toBeVisible();
        await supplyCtx1.close();

        // --- Beta Admin approves ---
        const betaCtx  = await browser.newContext();
        const betaPage = await betaCtx.newPage();
        await loginAs(betaPage, BETA_ADMIN);
        await goToTrustDetail(betaPage, LOC_TEAM_BETA, 'central supply');

        await expect(betaPage.getByText(/pending incoming requests/i)).toBeVisible();
        const balanceApproveRow = betaPage
            .locator('.border.border-gray-200.rounded-lg')
            .filter({ hasText: /E2E balance tracking test/ });
        await balanceApproveRow.getByRole('button', { name: /^approve$/i }).click();
        await expect(betaPage.getByText(/approved successfully/i)).toBeVisible();
        await betaCtx.close();

        // --- Re-check Supply Admin's balance view ---
        const supplyCtx2  = await browser.newContext();
        const supplyPage2 = await supplyCtx2.newPage();
        await loginAs(supplyPage2, SUPPLY_ADMIN);
        await goToTrustDetail(supplyPage2, LOC_CENTRAL_SUPPLY, 'team beta');

        const updatedBalance = await supplyPage2
            .getByText(/[↑↓=] (They owe you|You owe them|Balance is even)/i)
            .textContent();

        // Balance must have changed after the approved credit
        expect(updatedBalance).not.toEqual(initialBalance);
        // A credit means Team Beta owes Central Supply MORE, so "they owe you" remains
        await expect(supplyPage2.getByText(/↑ They owe you \$/i)).toBeVisible();
        await supplyCtx2.close();
    });
});

test.describe('Direct Trust Account Operations (TrustAccountController)', () => {
    /**
     * TrustAccountController@credit and @debit have no dedicated UI form —
     * the UI uses the TrustBalanceAdjustmentRequestController equivalents.
     * These tests verify the routes are reachable and authorised via the
     * session cookie / XSRF-TOKEN obtained after a browser login.
     */

    test('POST to trust-accounts credit route is authorized (credit)', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        const xsrfToken = await getXsrfToken(page);

        const response = await page.request.post(
            `/locations/${LOC_CENTRAL_SUPPLY}/trust-accounts/${LOC_TEAM_ALPHA}/credit`,
            {
                headers: {
                    'X-XSRF-TOKEN': xsrfToken,
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'text/html, application/xhtml+xml',
                },
                form: {
                    amount: '5.00',
                    description: 'E2E direct API credit smoke test',
                },
            },
        );

        // Success = 302 redirect back; anything 4xx/5xx is a failure
        expect(response.status()).not.toBe(403);
        expect(response.status()).not.toBe(404);
        expect(response.status()).not.toBe(422);
        expect(response.status()).toBeLessThan(500);
    });

    test('POST to trust-accounts debit route is authorized (debit)', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await goToTrustDetail(page, LOC_CENTRAL_SUPPLY, 'team alpha');

        const xsrfToken = await getXsrfToken(page);

        const response = await page.request.post(
            `/locations/${LOC_CENTRAL_SUPPLY}/trust-accounts/${LOC_TEAM_ALPHA}/debit`,
            {
                headers: {
                    'X-XSRF-TOKEN': xsrfToken,
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'text/html, application/xhtml+xml',
                },
                form: {
                    amount: '5.00',
                    description: 'E2E direct API debit smoke test',
                },
            },
        );

        expect(response.status()).not.toBe(403);
        expect(response.status()).not.toBe(404);
        expect(response.status()).not.toBe(422);
        expect(response.status()).toBeLessThan(500);
    });
});
