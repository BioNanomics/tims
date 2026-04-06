/**
 * E2E Tests: Location Members
 *
 * Covers managing users within a location.
 *
 * Routes covered:
 *   LocationUserController@index              GET   /locations/{location}/users
 *   LocationUserController@addMember          POST  /locations/{location}/users/add-member
 *   LocationUserController@update             PATCH /locations/{location}/users/{user}
 *   LocationUserController@destroy            DELETE /locations/{location}/users/{user}
 *   LocationUserController@suspend            POST  /locations/{location}/users/{user}/suspend
 *   LocationUserController@unsuspend          POST  /locations/{location}/users/{user}/unsuspend
 *   LocationUserController@approveJoinRequest POST  /locations/{location}/pending-joins/{pendingJoin}/approve
 *   LocationUserController@rejectJoinRequest  POST  /locations/{location}/pending-joins/{pendingJoin}/reject
 *
 * Seeded data (via seed-location-members.php):
 *   - Location "Members E2E Lab" with e2e user as admin
 *   - "Alice Member" attached as member
 *   - "Charlie Addable" exists but is NOT a member
 *   - "Bob Requester" with a pending join-link request
 *   - "Dana Requester" with a pending join-link request
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared member state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-location-members.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:location-members]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:location-members]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function seedLocationMembers(): number {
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

function clearLocationMembers(): void {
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

test.describe('Location Members', () => {
    let page: Page;
    let locationId: number;

    test.beforeAll(async ({ browser }) => {
        locationId = seedLocationMembers();
        page = await browser.newPage();
        await loginAs(page, TEST_USER);
    });

    test.afterAll(async () => {
        clearLocationMembers();
        await page.close();
    });

    // ── 1. Index page lists members ──────────────────────────────────────
    test('members index shows active members with roles', async () => {
        await page.goto(`/locations/${locationId}/users`);

        await expect(
            page.getByRole('heading', { name: /Members E2E Lab - Members/i }),
        ).toBeVisible();

        // Tabs show correct counts
        await expect(page.getByRole('button', { name: 'Members (2)' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Pending Joins (2)' })).toBeVisible();

        // Both members visible
        await expect(page.getByText('E2E Test User').first()).toBeVisible();
        await expect(page.getByText('Alice Member').first()).toBeVisible();
        await expect(page.getByText('member-alice@tims.local').first()).toBeVisible();
    });

    // ── 2. Add a new member via modal ────────────────────────────────────
    test('can add an existing user as a member', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Open modal
        await page.getByRole('button', { name: 'Add Member' }).click();
        await expect(page.getByRole('heading', { name: 'Add Member', level: 3 })).toBeVisible();

        // Fill in Charlie's email
        await page.getByLabel('Email Address').fill('member-charlie@tims.local');

        // Submit
        await page.locator('form').getByRole('button', { name: 'Add Member' }).click();

        // Flash message
        await expect(page.getByText('User added successfully.')).toBeVisible();

        // Members count updated
        await expect(page.getByRole('button', { name: 'Members (3)' })).toBeVisible();

        // Charlie is now listed
        await expect(page.getByText('Charlie Addable').first()).toBeVisible();
    });

    // ── 3. Change member role ────────────────────────────────────────────
    test('can change a member role via dropdown', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Change Alice's role to Inventory Manager
        const aliceRow = page.getByRole('listitem').filter({ hasText: 'Alice Member' });
        await aliceRow.getByRole('combobox').selectOption('inventory_manager');

        // Flash message
        await expect(page.getByText('User role updated successfully.')).toBeVisible();

        // Dropdown reflects new value
        await expect(aliceRow.getByRole('combobox')).toHaveValue('inventory_manager');
    });

    // ── 4. Suspend a member ──────────────────────────────────────────────
    test('can suspend a member with confirmation', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Click Suspend on Alice (second suspend button — first is for e2e user)
        const aliceRow = page.getByRole('listitem').filter({ hasText: 'Alice Member' });
        await aliceRow.getByRole('button', { name: 'Suspend' }).click();

        // Flash message
        await expect(page.getByText('User suspended successfully.')).toBeVisible();

        // Suspended Members section appears
        await expect(page.getByRole('heading', { name: 'Suspended Members' })).toBeVisible();

        // Unsuspend button is available
        await expect(page.getByRole('button', { name: 'Unsuspend' })).toBeVisible();
    });

    // ── 5. Unsuspend a member ────────────────────────────────────────────
    test('can unsuspend a suspended member', async () => {
        await page.goto(`/locations/${locationId}/users`);

        await page.getByRole('button', { name: 'Unsuspend' }).click();

        // Flash message
        await expect(page.getByText('User unsuspended successfully.')).toBeVisible();

        // Suspended Members section should be gone
        await expect(page.getByRole('heading', { name: 'Suspended Members' })).not.toBeVisible();

        // Alice is back in active members with role dropdown
        const aliceRow = page.getByRole('listitem').filter({ hasText: 'Alice Member' });
        await expect(aliceRow.getByRole('combobox')).toBeVisible();
    });

    // ── 6. Remove a member ───────────────────────────────────────────────
    test('can remove a member with confirmation', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Remove Charlie (last Remove button)
        const charlieRow = page.getByRole('listitem').filter({ hasText: 'Charlie Addable' });
        await charlieRow.getByRole('button', { name: 'Remove' }).click();

        // Flash message
        await expect(page.getByText('User removed successfully.')).toBeVisible();

        // Charlie no longer visible
        await expect(page.getByText('Charlie Addable')).not.toBeVisible();
    });

    // ── 7. Approve a join request ────────────────────────────────────────
    test('can approve a pending join request', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Switch to Pending Joins tab
        await page.getByRole('button', { name: /Pending Joins/ }).click();

        // Both requesters should be visible
        await expect(page.getByText('Bob Requester').first()).toBeVisible();
        await expect(page.getByText('Dana Requester').first()).toBeVisible();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Approve Bob's request (first Approve button)
        await page.getByRole('button', { name: 'Approve' }).first().click();

        // Flash message
        await expect(
            page.getByText('Join request approved. User has been added to the location.'),
        ).toBeVisible();

        // Bob should no longer be in pending
        await expect(page.getByText('Bob Requester').first()).not.toBeVisible();
    });

    // ── 8. Reject a join request ─────────────────────────────────────────
    test('can reject a pending join request', async () => {
        await page.goto(`/locations/${locationId}/users`);

        // Switch to Pending Joins tab
        await page.getByRole('button', { name: /Pending Joins/ }).click();

        // Dana should still be visible
        await expect(page.getByText('Dana Requester').first()).toBeVisible();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Reject Dana's request
        await page.getByRole('button', { name: 'Reject' }).click();

        // Flash message
        await expect(page.getByText('Join request rejected.')).toBeVisible();

        // Dana should no longer be in pending
        await expect(page.getByText('Dana Requester').first()).not.toBeVisible();
    });

    // ── 9. Pending joins empty state ─────────────────────────────────────
    test('shows empty state when no pending joins remain', async () => {
        await page.goto(`/locations/${locationId}/users`);

        await page.getByRole('button', { name: /Pending Joins/ }).click();

        await expect(page.getByText('No pending joins or invitations.')).toBeVisible();
    });

    // ── 10. Audit log records all actions ────────────────────────────────
    test('audit log shows member management actions', async () => {
        await page.goto(`/locations/${locationId}/users`);

        await page.getByRole('button', { name: 'Audit Log' }).click();

        // We performed: add Charlie, role change Alice, suspend, unsuspend,
        // remove Charlie, approve Bob, reject Dana — audit log should have entries
        await expect(page.getByText(/added as member/).first()).toBeVisible();
        await expect(page.getByText(/changed role/).first()).toBeVisible();
        await expect(page.getByText(/suspended/).first()).toBeVisible();
        await expect(page.getByText(/unsuspended/).first()).toBeVisible();
    });
});
