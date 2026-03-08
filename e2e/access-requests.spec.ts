/**
 * E2E Tests: Access Requests
 *
 * Covers requesting and managing access to locations.
 *
 * Routes covered:
 *   AccessRequestController@index   GET   /locations/{location}/access-requests
 *   AccessRequestController@store   POST  /locations/{location}/access-requests
 *   AccessRequestController@approve PATCH /access-requests/{accessRequest}/approve
 *   AccessRequestController@reject  PATCH /access-requests/{accessRequest}/reject
 *
 * Seeded data (via seed-access-requests.php):
 *   - Location "Access Request E2E Lab" with e2e user as admin
 *   - "Alice Requester" with a pending request (with message)
 *   - "Bob Requester" with a pending request (no message)
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared access-request state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-access-requests.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:access-requests]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:access-requests]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function seedAccessRequests(): number {
    const output = run(php(SEED_SCRIPT, TEST_USER.email, 'seed'));
    // Extract the last JSON line (ignore possible Laravel startup output)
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

function clearAccessRequests(): void {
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

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test.describe('Access Requests', () => {
    let page: Page;
    let locationId: number;

    test.beforeAll(async ({ browser }) => {
        locationId = seedAccessRequests();
        page = await browser.newPage();
        await loginAs(page, TEST_USER);
    });

    test.afterAll(async () => {
        clearAccessRequests();
        await page.close();
    });

    // ── 1. Index page loads with pending requests and user details ──────
    test('access requests index shows pending requests with user details', async () => {
        await page.goto(`/locations/${locationId}/access-requests`);

        await expect(
            page.getByRole('heading', { name: /Access Requests/i }),
        ).toBeVisible();

        // Both requesters should be visible (use .first() to avoid desktop/mobile duplicate matches)
        await expect(page.getByText('Alice Requester').first()).toBeVisible();
        await expect(page.getByText('Bob Requester').first()).toBeVisible();

        // Email addresses are displayed
        await expect(page.getByText('requester-one@tims.local').first()).toBeVisible();
        await expect(page.getByText('requester-two@tims.local').first()).toBeVisible();

        // Request date is shown
        await expect(page.getByText(/Requested\s/).first()).toBeVisible();
    });

    // ── 2. Request message is displayed when present ─────────────────────
    test('request message is shown when present', async () => {
        await page.goto(`/locations/${locationId}/access-requests`);

        // Alice has a message
        await expect(
            page.getByText('Hi, I would like to join this lab for research purposes.').first(),
        ).toBeVisible();
    });

    // ── 3. Approve an access request ─────────────────────────────────────
    test('can approve an access request', async () => {
        await page.goto(`/locations/${locationId}/access-requests`);

        // Approve Alice's request (first "Approve" button)
        await page.getByRole('button', { name: 'Approve' }).first().click();

        // Flash message
        await expect(
            page.getByText('Access request approved. User has been added as a member.'),
        ).toBeVisible();

        // Alice should no longer appear
        await expect(page.getByText('Alice Requester').first()).not.toBeVisible();

        // Bob should still be visible
        await expect(page.getByText('Bob Requester').first()).toBeVisible();
    });

    // ── 4. Reject an access request ──────────────────────────────────────
    test('can reject an access request with confirmation', async () => {
        await page.goto(`/locations/${locationId}/access-requests`);

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Reject Bob's request
        await page.getByRole('button', { name: 'Reject' }).click();

        // Flash message
        await expect(
            page.getByText('Access request rejected.'),
        ).toBeVisible();

        // Bob should no longer appear
        await expect(page.getByText('Bob Requester').first()).not.toBeVisible();
    });

    // ── 5. Empty state after all requests processed ──────────────────────
    test('shows empty state when no pending requests remain', async () => {
        await page.goto(`/locations/${locationId}/access-requests`);

        await expect(
            page.getByText('No pending access requests.'),
        ).toBeVisible();
    });

    // ── 6. Reject dialog can be dismissed ────────────────────────────────
    test('reject confirmation can be cancelled', async () => {
        // Re-seed data for this test
        locationId = seedAccessRequests();
        await page.goto(`/locations/${locationId}/access-requests`);

        // Dismiss the confirm dialog
        page.once('dialog', (dialog) => dialog.dismiss());

        // Click Reject
        await page.getByRole('button', { name: 'Reject' }).first().click();

        // Requests should still be visible (nothing was rejected)
        await expect(page.getByText('Alice Requester').first()).toBeVisible();
        await expect(page.getByText('Bob Requester').first()).toBeVisible();
    });
});
