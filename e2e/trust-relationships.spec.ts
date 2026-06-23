/**
 * E2E Tests: Trust Relationships
 *
 * Covers the full trust-relationship lifecycle — send, view, approve,
 * reject, detail, and revoke.
 *
 * Routes covered:
 *   TrustRelationshipController@index    GET    /locations/{location}/trust-relationships
 *   TrustRelationshipController@show     GET    /locations/{location}/trust-relationships/{trust}
 *   TrustRelationshipController@pending  GET    /locations/{location}/trust-requests/pending
 *   TrustRelationshipController@store    POST   /locations/{location}/trust-requests
 *   TrustRelationshipController@approve  PATCH  /trust-relationships/{trust}/approve
 *   TrustRelationshipController@reject   PATCH  /trust-relationships/{trust}/reject
 *   TrustRelationshipController@destroy  DELETE /locations/{location}/trust-relationships/{trust}
 *
 * Seeded data (via seed-trust-relationships.php):
 *   - "Trust E2E Lab Alpha" — location owned by trust-e2e-alpha@tims.local
 *   - "Trust E2E Lab Beta"  — location owned by trust-e2e-beta@tims.local
 *
 * The tests run serially because each test builds on the state left by the
 * previous one (send → reject → re-send → approve → view → revoke).
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared trust-relationship state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const SEED_SCRIPT  = 'e2e/fixtures/seed-trust-relationships.php';

const USER_A = { email: 'trust-e2e-alpha@tims.local', password: 'password' };
const USER_B = { email: 'trust-e2e-beta@tims.local',  password: 'password' };

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:trust-relationships]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:trust-relationships]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function artisan(cmd: string): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail';
    return execSync(`${bin} artisan ${cmd}`, { cwd: PROJECT_ROOT }).toString().trim();
}

function seedData(): { locationAId: number; locationBId: number } {
    const output = run(php(SEED_SCRIPT, 'seed'));
    const lines = output.split('\n');
    for (let i = lines.length - 1; i >= 0; i--) {
        const line = lines[i].trim();
        if (line.startsWith('{')) {
            const parsed = JSON.parse(line);
            return {
                locationAId: parsed.location_a_id,
                locationBId: parsed.location_b_id,
            };
        }
    }
    throw new Error(`Could not parse seed output: ${output}`);
}

function clearData(): void {
    runInherit(php(SEED_SCRIPT, 'clear'));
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

let locA: number;
let locB: number;

// ---------------------------------------------------------------------------
// Setup & teardown
// ---------------------------------------------------------------------------

test.beforeAll(() => {
    clearData();
    const data = seedData();
    locA = data.locationAId;
    locB = data.locationBId;
    console.log(`[e2e:trust-relationships] Seeded locations — A: ${locA}, B: ${locB}`);
});

test.afterAll(() => {
    clearData();
});

// ===========================================================================
// Tests
// ===========================================================================

test.describe('Trust Relationships', () => {

    // -----------------------------------------------------------------------
    // Index — empty state
    // -----------------------------------------------------------------------

    test('index page shows empty state when no trust relationships exist', async ({ page }) => {
        await loginAs(page, USER_A);
        await page.goto(`/locations/${locA}/trust-relationships`);

        await expect(page.getByRole('heading', { name: /trust relationships -/i }))
            .toBeVisible();
        await expect(page.getByText('No trust relationships yet.')).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Store — send a trust request (API, no dedicated UI)
    // -----------------------------------------------------------------------

    test('can send a trust request via POST route', async ({ page }) => {
        await loginAs(page, USER_A);

        // Visit the index page first to get a valid session
        await page.goto(`/locations/${locA}/trust-relationships`);
        const xsrfToken = await getXsrfToken(page);

        const response = await page.request.post(
            `/locations/${locA}/trust-requests`,
            {
                headers: {
                    'X-XSRF-TOKEN': xsrfToken,
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'text/html, application/xhtml+xml',
                },
                form: {
                    requested_location_id: String(locB),
                },
            },
        );

        // Success = 302 redirect back with success
        expect(response.status()).not.toBe(403);
        expect(response.status()).not.toBe(404);
        expect(response.status()).not.toBe(422);
        expect(response.status()).toBeLessThan(500);
    });

    // -----------------------------------------------------------------------
    // Index — pending state visible to both sides
    // -----------------------------------------------------------------------

    test('requester sees pending trust request on index', async ({ page }) => {
        await loginAs(page, USER_A);
        await page.goto(`/locations/${locA}/trust-relationships`);

        // Should see the partner location name in the table
        await expect(page.getByRole('table').getByText('Trust E2E Lab Beta')).toBeVisible();

        // As the requester, should see "Pending" badge (not Approve/Reject)
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Beta' });
        await expect(trustRow.getByText('Pending')).toBeVisible();
    });

    test('receiver sees pending request with Approve/Reject actions', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        // Should see the partner location name
        await expect(page.getByRole('table').getByText('Trust E2E Lab Alpha')).toBeVisible();

        // As the receiver, should see Approve and Reject buttons
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await expect(trustRow.getByRole('button', { name: 'Approve' })).toBeVisible();
        await expect(trustRow.getByRole('button', { name: 'Reject' })).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Pending — dedicated pending requests page
    // -----------------------------------------------------------------------

    test('pending trust requests page shows incoming request', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-requests/pending`);

        await expect(page.getByRole('heading', { name: /pending trust requests/i }))
            .toBeVisible();
        await expect(page.getByText('Trust E2E Lab Alpha')).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Reject — reject the pending request
    // -----------------------------------------------------------------------

    test('can reject a trust request', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });

        // Click Reject
        await trustRow.getByRole('button', { name: 'Reject' }).click();

        // Should show success message
        await expect(page.getByText(/trust request rejected/i)).toBeVisible();

        // The row should now show "Rejected" status badge in the table
        await expect(page.getByRole('table').getByText('rejected')).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Clean up rejected relationship and re-send for approve flow
    // -----------------------------------------------------------------------

    test('can send a new trust request after clearing rejected one', async ({ page }) => {
        // Delete the rejected relationship so we can create a fresh one
        artisan(
            `tinker --execute="\\App\\Models\\TrustRelationship::where('requester_location_id',${locA})->where('requested_location_id',${locB})->delete();"`,
        );

        await loginAs(page, USER_A);
        await page.goto(`/locations/${locA}/trust-relationships`);
        const xsrfToken = await getXsrfToken(page);

        const response = await page.request.post(
            `/locations/${locA}/trust-requests`,
            {
                headers: {
                    'X-XSRF-TOKEN': xsrfToken,
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'text/html, application/xhtml+xml',
                },
                form: {
                    requested_location_id: String(locB),
                },
            },
        );

        expect(response.status()).toBeLessThan(500);

        // Verify it's pending on the index
        await page.goto(`/locations/${locA}/trust-relationships`);
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Beta' });
        await expect(trustRow.getByText('Pending')).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Approve — approve with settings from the index page
    // -----------------------------------------------------------------------

    test('can approve a trust request with settings', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });

        // Click Approve — opens the approval settings modal
        await trustRow.getByRole('button', { name: 'Approve' }).click();

        // Approval modal should appear
        await expect(page.getByText('Configure Trust Relationship Settings')).toBeVisible();

        // Default charge setting is "Ask each time"
        await expect(page.getByLabel('Ask each time')).toBeChecked();

        // Select "Never charge" and enable inventory browsing
        await page.getByLabel('Never charge').check();
        await page.getByLabel('Allow Inventory Browsing').check();

        // Submit
        await page.getByRole('button', { name: 'Approve Trust Relationship' }).click();

        // Should show success
        await expect(page.getByText(/trust request approved/i)).toBeVisible();

        // Row should now show "Approved" status
        const updatedRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await expect(updatedRow.getByText('Approved')).toBeVisible();
    });

    // -----------------------------------------------------------------------
    // Show — view trust relationship details
    // -----------------------------------------------------------------------

    test('can view trust relationship details', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        // Click the approved relationship row to navigate to detail
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await trustRow.click();
        await page.waitForURL(/\/trust-relationships\/\d+/);

        // Should show the trust relationship header
        await expect(page.getByRole('heading', { name: /trust relationship.*trust e2e lab beta.*trust e2e lab alpha/i }))
            .toBeVisible();

        // Should show balance section
        await expect(page.getByRole('heading', { name: /current balance/i }))
            .toBeVisible();
        // New relationship, balance is even
        await expect(page.getByText(/= Balance is even/i)).toBeVisible();
    });

    test('trust relationship detail shows revoke button for admin', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        // Navigate to the detail page
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await trustRow.click();
        await page.waitForURL(/\/trust-relationships\/\d+/);

        // Should show Revoke button
        await expect(page.getByRole('button', { name: /revoke trust relationship/i }))
            .toBeVisible();
    });

    // -----------------------------------------------------------------------
    // CSV Export
    // -----------------------------------------------------------------------

    test('export CSV button is visible on trust relationship detail page', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await trustRow.click();
        await page.waitForURL(/\/trust-relationships\/\d+/);

        await expect(page.getByRole('link', { name: /export csv/i })).toBeVisible();
    });

    test('clicking export CSV triggers a file download', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await trustRow.click();
        await page.waitForURL(/\/trust-relationships\/\d+/);

        const downloadPromise = page.waitForEvent('download');
        await page.getByRole('link', { name: /export csv/i }).click();
        const download = await downloadPromise;

        expect(download.suggestedFilename()).toMatch(/^trust-transactions-.*\.csv$/);
    });

    // -----------------------------------------------------------------------
    // Destroy — revoke the trust relationship
    // -----------------------------------------------------------------------

    test('can revoke a trust relationship', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        // Navigate to detail page
        const trustRow = page.getByRole('row').filter({ hasText: 'Trust E2E Lab Alpha' });
        await trustRow.click();
        await page.waitForURL(/\/trust-relationships\/\d+/);

        // Handle the confirmation dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Click Revoke
        await page.getByRole('button', { name: /revoke trust relationship/i }).click();

        // Should redirect back to the index with success message
        await expect(page.getByText('Trust relationship revoked successfully.')).toBeVisible();
    });

    test('revoked trust relationship shows revoked status on index', async ({ page }) => {
        await loginAs(page, USER_B);
        await page.goto(`/locations/${locB}/trust-relationships`);

        // Should show "Revoked" status badge in the table
        await expect(page.getByRole('table').getByText('revoked')).toBeVisible();
    });
});
