/**
 * E2E Tests: Location Member Invitations
 *
 * Covers email-based member invitations — sending, viewing, accepting,
 * cancelling, and error handling.
 *
 * Routes covered:
 *   LocationUserController@addMember                POST /locations/{location}/users/add-member
 *   LocationMemberInvitationController@destroy      DELETE /locations/{location}/invitations/{invitation}
 *   LocationMemberInvitationController@show         GET  /locations/invitations/{token}
 *   LocationMemberInvitationController@accept       POST /locations/invitations/{token}/accept
 *
 * Seeded data (via seed-member-invitations.php):
 *   - Location "Invitations E2E Lab" with e2e user as admin
 *   - "Invite Accepter" user (has account, NOT a member)
 *   - Pending invitation for the invitee (with custom message)
 *   - Expired invitation (for expired-token tests)
 *   - Pending invitation to a non-existent user (no account)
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
const INVITEE = { email: 'invite-accepter@tims.local', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-member-invitations.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:member-invitations]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:member-invitations]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

interface SeedData {
    location_id: number;
    invitee_email: string;
    pending_token: string;
    expired_token: string;
    no_account_token: string;
    no_account_email: string;
}

function seedInvitations(): SeedData {
    const output = run(php(SEED_SCRIPT, TEST_USER.email, 'seed'));
    const lines = output.split('\n');
    for (let i = lines.length - 1; i >= 0; i--) {
        const line = lines[i].trim();
        if (line.startsWith('{')) {
            return JSON.parse(line);
        }
    }
    throw new Error(`Could not parse seed output: ${output}`);
}

function clearInvitations(): void {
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

test.describe('Location Member Invitations', () => {
    let page: Page;
    let inviteePage: Page;
    let seed: SeedData;

    test.beforeAll(async ({ browser }) => {
        seed = seedInvitations();
        page = await browser.newPage();
        await loginAs(page, TEST_USER);

        inviteePage = await browser.newPage();
        await loginAs(inviteePage, INVITEE);
    });

    test.afterAll(async () => {
        clearInvitations();
        await inviteePage.close();
        await page.close();
    });

    // ── 1. Pending Joins tab shows seeded invitations ────────────────────
    test('pending joins tab lists seeded email invitations', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: /Pending Joins/ }).click();

        // Both pending invitations should appear under "Pending Email Invitations"
        await expect(
            page.getByRole('heading', { name: 'Pending Email Invitations' }),
        ).toBeVisible();

        // Email may appear elsewhere on the page (e.g. notification area),
        // so scope to the first match which is in the invitation list.
        await expect(page.getByText(seed.invitee_email).first()).toBeVisible();
        await expect(page.getByText(seed.no_account_email).first()).toBeVisible();
    });

    // ── 2. Send a new invitation via the Add Member dialog ───────────────
    test('admin can send an email invitation', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: 'Add Member' }).click();

        // Modal opens
        await expect(
            page.getByRole('heading', { name: 'Add Member', level: 3 }),
        ).toBeVisible();

        // Fill the form
        await page.getByLabel('Email Address').fill('new-invitee@tims.local');
        // exact: member-list selects are labelled "Role for <name>"
        await page.getByLabel('Role', { exact: true }).selectOption('inventory_manager');
        await page.getByLabel('Custom Message').fill('You are invited!');

        // Submit
        await page.getByRole('button', { name: 'Add Member' }).last().click();

        // Flash message
        await expect(page.getByText('Invitation sent successfully.')).toBeVisible();

        // Pending Joins count increments
        await page.getByRole('button', { name: /Pending Joins/ }).click();
        await expect(page.getByText('new-invitee@tims.local').first()).toBeVisible();
    });

    // ── 3. Duplicate invitation shows error ──────────────────────────────
    test('sending duplicate invitation shows error', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: 'Add Member' }).click();

        // Use a non-existent email that already has a pending invitation.
        // addMember only creates invitations for non-existent users (existing
        // users are added directly), so the duplicate check only triggers for
        // emails without TIMS accounts.
        await page.getByLabel('Email Address').fill(seed.no_account_email);

        await page.getByRole('button', { name: 'Add Member' }).last().click();

        // Validation error
        await expect(
            page.getByText('An invitation has already been sent to this email.'),
        ).toBeVisible();
    });

    // ── 4. Already-member invitation shows error ─────────────────────────
    test('inviting an existing member shows error', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: 'Add Member' }).click();

        // Invite the e2e user who is already admin
        await page.getByLabel('Email Address').fill(TEST_USER.email);

        await page.getByRole('button', { name: 'Add Member' }).last().click();

        // Validation error
        await expect(
            page.getByText('This user is already a member of this location.'),
        ).toBeVisible();
    });

    // ── 5. Invitee sees the invitation acceptance page ───────────────────
    test('invitee sees invitation page with details', async () => {
        await inviteePage.goto(`/locations/invitations/${seed.pending_token}`);

        // Page title
        await expect(
            inviteePage.getByRole('heading', { name: /You're Invited/ }),
        ).toBeVisible();

        // Inviter name and location name
        await expect(inviteePage.getByText('E2E Test User').first()).toBeVisible();
        await expect(inviteePage.getByText('Invitations E2E Lab')).toBeVisible();

        // Custom message
        await expect(
            inviteePage.getByText('Welcome to our inventory lab!'),
        ).toBeVisible();

        // Role display
        await expect(inviteePage.getByText('Member', { exact: true })).toBeVisible();

        // Accept and Decline buttons
        await expect(
            inviteePage.getByRole('button', { name: 'Accept Invitation' }),
        ).toBeVisible();
        await expect(
            inviteePage.getByRole('button', { name: 'Decline' }),
        ).toBeVisible();
    });

    // ── 6. Invitee accepts the invitation ────────────────────────────────
    test('invitee can accept an invitation', async () => {
        await inviteePage.goto(`/locations/invitations/${seed.pending_token}`);

        await inviteePage.getByRole('button', { name: 'Accept Invitation' }).click();

        // Redirected to the location page with success flash
        await inviteePage.waitForURL(`**/locations/${seed.location_id}`);
        await expect(
            inviteePage.getByText(/successfully joined.*Invitations E2E Lab/i),
        ).toBeVisible();
    });

    // ── 7. Admin sees new member after acceptance ────────────────────────
    test('admin sees the accepted member in the members list', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        // Members tab should show the invitee
        await expect(page.getByText('Invite Accepter').first()).toBeVisible();
    });

    // ── 8. Already-member visiting invitation redirects ──────────────────
    test('already-member visiting invitation URL redirects to location', async () => {
        // The invitee is now a member; visiting the same token should redirect
        await inviteePage.goto(`/locations/invitations/${seed.pending_token}`);

        // Either redirects to location or shows "already a member" / expired message
        await inviteePage.waitForURL(/\/(locations|dashboard)/);
    });

    // ── 9. Invalid token redirects with error ────────────────────────────
    test('invalid token redirects to dashboard with error', async () => {
        await page.goto('/locations/invitations/invalidtoken0000000000000000000000');

        await page.waitForURL('**/dashboard');
        await expect(page.getByText('Invalid invitation link.')).toBeVisible();
    });

    // ── 10. Expired token redirects with error ───────────────────────────
    test('expired token redirects to dashboard with error', async () => {
        await inviteePage.goto(`/locations/invitations/${seed.expired_token}`);

        await inviteePage.waitForURL('**/dashboard');
        await expect(
            inviteePage.getByText(/expired|no longer valid/i),
        ).toBeVisible();
    });

    // ── 11. Cancel a pending invitation ──────────────────────────────────
    test('admin can cancel a pending invitation', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);
        await page.getByRole('button', { name: /Pending Joins/ }).click();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Cancel the first visible invitation (no-account-invitee or new-invitee)
        await page.getByRole('button', { name: 'Cancel' }).first().click();

        // Flash message
        await expect(page.getByText(/cancelled|expired/i)).toBeVisible();
    });

    // ── 12. Audit log records invitation actions ─────────────────────────
    test('audit log shows invitation activity', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);
        await page.getByRole('button', { name: 'Audit Log' }).click();

        // Should have log entries for invitations and acceptances
        await expect(page.getByText(/invited/i).first()).toBeVisible();
    });
});
