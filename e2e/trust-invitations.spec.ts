/**
 * E2E Tests: Trust Invitations
 *
 * Covers generating and accepting trust invitation tokens.
 *
 * Routes covered:
 *   TrustInvitationTokenController@index   GET    /locations/{location}/trust-invitation-tokens
 *   TrustInvitationTokenController@store   POST   /locations/{location}/trust-invitation-tokens
 *   TrustInvitationTokenController@destroy DELETE /locations/{location}/trust-invitation-tokens/{token}
 *   TrustInvitationController@show         GET    /trust-invitations/{token}
 *   TrustInvitationController@request      POST   /trust-invitations/{token}/request
 *
 * Seeded data (via seed-trust-invitations.php):
 *   - Central Supply (location 1) — seeded by DatabaseSeeder
 *   - "Trust Invitation E2E Lab" — created for e2e user as admin
 *   - E2E user attached as admin to Central Supply for token generation
 *
 * Seeded users (from DatabaseSeeder):
 *   supply-admin@tims.local — admin at Central Supply (location 1)
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared invitation state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const SUPPLY_ADMIN = { email: 'supply-admin@tims.local', password: 'password' };
const SEED_SCRIPT = 'e2e/fixtures/seed-trust-invitations.php';

const LOC_CENTRAL_SUPPLY = 1;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:trust-invitations]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:trust-invitations]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function seedData(): number {
    const output = run(php(SEED_SCRIPT, TEST_USER.email, 'seed'));
    const lines = output.split('\n');
    for (let i = lines.length - 1; i >= 0; i--) {
        const line = lines[i].trim();
        if (line.startsWith('{')) {
            const parsed = JSON.parse(line);
            return parsed.location_id;
        }
    }
    throw new Error(`Could not parse seed output: ${output}`);
}

function clearData(): void {
    runInherit(php(SEED_SCRIPT, TEST_USER.email, 'clear'));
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

async function getXsrfToken(page: Page): Promise<string> {
    const cookies = await page.context().cookies();
    const xsrf = cookies.find((c) => c.name === 'XSRF-TOKEN');
    return decodeURIComponent(xsrf?.value ?? '');
}

// ---------------------------------------------------------------------------
// State shared across serial tests
// ---------------------------------------------------------------------------

let e2eLocationId: number;
let generatedTokenUrl: string;

// ---------------------------------------------------------------------------
// Setup & teardown
// ---------------------------------------------------------------------------

test.beforeAll(() => {
    clearData();
    e2eLocationId = seedData();
    console.log(`[e2e:trust-invitations] Seeded lab location ID: ${e2eLocationId}`);
});

test.afterAll(() => {
    clearData();
});

// ===========================================================================
// Tests
// ===========================================================================

test.describe('Trust Invitations', () => {

    test('trust relationships index shows invitation section for admin', async ({ page }) => {
        await loginAs(page, TEST_USER);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // The "Invite Locations to Trust" section should be visible for admin
        await expect(page.getByRole('heading', { name: 'Invite Locations to Trust' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Generate Invitation Link' })).toBeVisible();
    });

    test('generate a new trust invitation token', async ({ page }) => {
        await loginAs(page, TEST_USER);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // Click "Generate Invitation Link" to open the modal
        await page.getByRole('button', { name: 'Generate Invitation Link' }).click();

        // The creation modal should appear
        await expect(page.getByRole('heading', { name: 'Create Invitation Link' })).toBeVisible();
        await expect(page.getByLabel('Expires In (days)')).toHaveValue('7');
        await expect(page.getByLabel(/maximum uses/i)).toHaveValue('1');

        // Submit with defaults
        await page.getByRole('button', { name: 'Create Link' }).click();

        // Success message should appear
        await expect(page.getByText('Trust invitation link created successfully.')).toBeVisible();

        // Generated link modal should show with URL and QR code
        await expect(page.getByRole('heading', { name: 'Trust Invitation Link' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Copy Link' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Copy QR Code' })).toBeVisible();

        // Capture the generated URL for later tests
        const urlInput = page.locator('input[type="text"], input[readonly]').first();
        generatedTokenUrl = await urlInput.inputValue();
        expect(generatedTokenUrl).toContain('/trust-invitations/');

        // Close the generated link modal
        await page.getByRole('button', { name: 'Done' }).click();

        // The Active Invitation Links table should now exist
        await expect(page.getByRole('heading', { name: 'Active Invitation Links' })).toBeVisible();
        await expect(page.getByRole('cell', { name: '0 / 1' })).toBeVisible();
    });

    test('view existing invitation link/QR', async ({ page }) => {
        await loginAs(page, TEST_USER);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // Click "View Link/QR" on the existing token
        await page.getByRole('button', { name: 'View Link/QR' }).first().click();

        // QR modal should appear
        await expect(page.getByRole('heading', { name: 'Trust Invitation Link' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Copy Link' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Copy QR Code' })).toBeVisible();

        // Close the modal
        await page.getByRole('button', { name: 'Done' }).click();
    });

    test('view trust invitation page (valid token)', async ({ page }) => {
        // Visit the invitation URL as the e2e user (who has a different location)
        await loginAs(page, TEST_USER);

        // Extract the token from the URL
        const token = generatedTokenUrl.split('/trust-invitations/')[1];
        await page.goto(`/trust-invitations/${token}`);

        // Should see the invitation page
        await expect(page.getByRole('heading', { name: 'Trust Relationship Invitation' })).toBeVisible();
        await expect(page.getByText('Central Supply invites you to establish a trust relationship')).toBeVisible();

        // Should show location details
        await expect(page.getByText('About Central Supply')).toBeVisible();

        // Should show expiration
        await expect(page.getByText(/This invitation expires on/)).toBeVisible();

        // The e2e user's lab should be shown as an eligible location.
        // If it's the only eligible one, it shows as "Requesting as: <strong>name</strong>".
        // If other specs have created additional locations for this user, a <select> dropdown appears instead.
        const strongLabel = page.getByRole('strong').filter({ hasText: 'Trust Invitation E2E Lab' });
        const selectOption = page.locator('select option').filter({ hasText: 'Trust Invitation E2E Lab' });
        const hasStrongLabel = await strongLabel.isVisible().catch(() => false);
        const hasSelectOption = (await selectOption.count()) > 0;
        expect(hasStrongLabel || hasSelectOption).toBe(true);
    });

    test('request trust via invitation', async ({ page }) => {
        await loginAs(page, TEST_USER);

        const token = generatedTokenUrl.split('/trust-invitations/')[1];
        await page.goto(`/trust-invitations/${token}`);

        // If there are multiple eligible locations, select the e2e lab from the dropdown first
        const locationSelect = page.locator('select#requesting_location_id');
        if (await locationSelect.isVisible().catch(() => false)) {
            await locationSelect.selectOption({ label: 'Trust Invitation E2E Lab' });
        }

        // Click "Request Trust Relationship" button
        await page.getByRole('button', { name: 'Request Trust Relationship' }).click();

        // Settings modal should appear
        await expect(page.getByText('Configure Trust Relationship Settings')).toBeVisible();

        // Verify default charge setting is "Ask each time"
        await expect(page.getByLabel('Ask each time')).toBeChecked();

        // Select "Never charge" and enable inventory browsing
        await page.getByLabel('Never charge').check();
        await page.getByLabel('Allow Inventory Browsing').check();

        // Submit
        await page.getByRole('button', { name: 'Submit Request' }).click();

        // Should redirect to dashboard with success message
        await page.waitForURL('**/dashboard');
        await expect(page.getByText(/Trust relationship request sent to Central Supply/)).toBeVisible();
    });

    test('fully used token disappears from active invitation links', async ({ page }) => {
        await loginAs(page, TEST_USER);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // The token was single-use (max 1) and has been used, so it should
        // no longer appear in the "Active Invitation Links" section.
        // If there are no other active tokens, the section heading won't appear.
        const activeLinksHeading = page.getByRole('heading', { name: 'Active Invitation Links' });
        const tokenCell = page.getByRole('cell', { name: /\/ 1/ });
        // Either the heading is gone (no active tokens) or the specific token row is gone
        const headingVisible = await activeLinksHeading.isVisible().catch(() => false);
        if (headingVisible) {
            // If heading is visible, check that our used token row is not there
            await expect(tokenCell).not.toBeVisible();
        }
        // Either way, the fully-used token is not in the active list — pass
    });

    test('used token shows error on invitation page', async ({ page }) => {
        await loginAs(page, TEST_USER);

        const token = generatedTokenUrl.split('/trust-invitations/')[1];
        await page.goto(`/trust-invitations/${token}`);

        // Should show error state since token is fully used
        await expect(page.getByText('Invitation Not Available')).toBeVisible();
        await expect(page.getByText('This invitation has already been used.')).toBeVisible();
    });

    test('invalid token redirects to dashboard with error', async ({ page }) => {
        await loginAs(page, TEST_USER);

        await page.goto('/trust-invitations/invalidtoken123456');

        // Should redirect to dashboard with error
        await page.waitForURL('**/dashboard');
        await expect(page.getByText('Invalid invitation link.')).toBeVisible();
    });

    test('revoke an invitation token', async ({ page }) => {
        await loginAs(page, TEST_USER);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // First, generate a new token to revoke
        await page.getByRole('button', { name: 'Generate Invitation Link' }).click();
        await expect(page.getByRole('heading', { name: 'Create Invitation Link' })).toBeVisible();

        // Set to unlimited uses and 3-day expiry for variety
        await page.getByLabel('Expires In (days)').fill('3');
        await page.getByLabel(/maximum uses/i).fill('0');
        await page.getByRole('button', { name: 'Create Link' }).click();

        await expect(page.getByText('Trust invitation link created successfully.')).toBeVisible();

        // Capture the new token URL before closing the modal
        const urlInput = page.locator('input[type="text"], input[readonly]').first();
        const revokeTokenUrl = await urlInput.inputValue();
        await page.getByRole('button', { name: 'Done' }).click();

        // Handle the dialog confirmation
        page.on('dialog', (dialog) => dialog.accept());

        // Click "Revoke" on the newest token (first row, since ordered by latest)
        await page.getByRole('button', { name: 'Revoke' }).first().click();

        // Should show success message
        await expect(page.getByText('Trust invitation link revoked successfully.')).toBeVisible();

        // Verify the revoked token no longer appears in the active list
        // (after revocation, refresh the page to confirm)
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // The revoked token should not be in the active list
        // Check by visiting the revoked token URL — it should show as revoked
        const revokeToken = revokeTokenUrl.split('/trust-invitations/')[1];
        await page.goto(`/trust-invitations/${revokeToken}`);

        await expect(page.getByText('Invitation Not Available')).toBeVisible();
        await expect(page.getByText('This invitation has been revoked.')).toBeVisible();
    });

    test('pending trust request appears on Central Supply index', async ({ page }) => {
        // Log in as supply-admin to verify the pending request shows up
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/trust-relationships`);

        // Should see the pending trust relationship from Trust Invitation E2E Lab
        await expect(page.getByRole('table').getByText('Trust Invitation E2E Lab')).toBeVisible();
        // As the receiving location admin, should see Approve/Reject buttons (not "Pending" text)
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust Invitation E2E Lab' });
        await expect(trustRow.getByRole('button', { name: 'Approve' })).toBeVisible();
        await expect(trustRow.getByRole('button', { name: 'Reject' })).toBeVisible();
    });
});
