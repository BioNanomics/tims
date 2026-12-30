/**
 * E2E Tests: Location Join Links
 *
 * Covers token-based location joining — creating, sharing, using, and revoking
 * join links.
 *
 * Routes covered:
 *   LocationJoinController@store   POST   /locations/{location}/join-links
 *   LocationJoinController@destroy DELETE /locations/{location}/join-links/{token}
 *   LocationJoinController@show    GET    /locations/join/{token}
 *   LocationJoinController@join    POST   /locations/join/{token}
 *
 * Seeded data (via seed-join-links.php):
 *   - Location "Join Links E2E Lab" with e2e user as admin
 *   - An active join token (7-day expiry, unlimited uses, "member" role)
 *   - An expired join token (for invalid/expired-token tests)
 *   - "Join Joiner" user who is NOT a member (for join-via-link tests)
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared join-link state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const JOINER = { email: 'join-joiner@tims.local', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-join-links.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): string {
    console.log(`[e2e:join-links]  $ ${cmd}`);
    return execSync(cmd, { cwd: PROJECT_ROOT }).toString().trim();
}

function runInherit(cmd: string): void {
    console.log(`[e2e:join-links]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

interface SeedData {
    location_id: number;
    active_token: string;
    expired_token: string;
    joiner_email: string;
}

function seedJoinLinks(): SeedData {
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

function clearJoinLinks(): void {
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

test.describe('Location Join Links', () => {
    let page: Page;
    let joinerPage: Page;
    let seed: SeedData;

    test.beforeAll(async ({ browser }) => {
        seed = seedJoinLinks();
        page = await browser.newPage();
        await loginAs(page, TEST_USER);

        joinerPage = await browser.newPage();
        await loginAs(joinerPage, JOINER);
    });

    test.afterAll(async () => {
        clearJoinLinks();
        await joinerPage.close();
        await page.close();
    });

    // ── 1. Join Links tab shows seeded link ──────────────────────────────
    test('join links tab lists the seeded active link', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: /Join Links/ }).click();

        // The readonly input contains the full join URL with the active token
        const linkInput = page.locator(`input[readonly][value*="${seed.active_token}"]`).first();
        await expect(linkInput).toBeVisible();
    });

    // ── 2. Create a new join link via modal ──────────────────────────────
    test('admin can create a join link', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: 'Create Join Link' }).click();

        // Modal opens with form
        await expect(
            page.getByRole('heading', { name: 'Create Join Link', level: 3 }),
        ).toBeVisible();

        // Defaults are pre-filled: 7 days, empty max uses, member role
        await expect(page.getByLabel('Expires In (days)')).toHaveValue('7');
        await expect(page.getByLabel('Default Role')).toHaveValue('member');

        // Submit with defaults
        await page.getByRole('button', { name: 'Create Link' }).click();

        // Flash message
        await expect(page.getByText('Join link created successfully.')).toBeVisible();

        // Generated link modal appears
        await expect(
            page.getByRole('heading', { name: 'Join Link Created!' }),
        ).toBeVisible();

        // URL is shown in the generated link modal (readonly input)
        const generatedInput = page.locator('input[readonly][value*="locations/join/"]').first();
        await expect(generatedInput).toBeVisible();

        // Close the generated link modal
        await page.getByRole('button', { name: 'Done' }).click();
    });

    // ── 3. Non-member sees the join confirmation page ────────────────────
    test('non-member sees join confirmation page for valid token', async () => {
        await joinerPage.goto(`/locations/join/${seed.active_token}`);

        // The confirmation page renders
        await expect(
            joinerPage.getByRole('heading', { name: /Join Join Links E2E Lab/ }),
        ).toBeVisible();

        // Shows the role
        await expect(joinerPage.getByText('Member')).toBeVisible();

        // Has Join Location and Cancel buttons
        await expect(
            joinerPage.getByRole('button', { name: 'Join Location' }),
        ).toBeVisible();
        await expect(
            joinerPage.getByRole('button', { name: 'Cancel' }),
        ).toBeVisible();
    });

    // ── 4. Non-member joins location via link ────────────────────────────
    test('non-member can submit a join request via link', async () => {
        await joinerPage.goto(`/locations/join/${seed.active_token}`);

        await joinerPage.getByRole('button', { name: 'Join Location' }).click();

        // Redirected to dashboard with success message
        await joinerPage.waitForURL('**/dashboard');
        await expect(
            joinerPage.getByText(/request to join.*has been submitted/i),
        ).toBeVisible();
    });

    // ── 5. Admin sees pending join request ───────────────────────────────
    test('admin sees the pending join request from the joiner', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);

        await page.getByRole('button', { name: /Pending Joins/ }).click();

        await expect(page.getByText('Join Joiner').first()).toBeVisible();
    });

    // ── 6. Duplicate join request is handled gracefully ──────────────────
    test('duplicate join request redirects to dashboard', async () => {
        await joinerPage.goto(`/locations/join/${seed.active_token}`);

        // The join confirmation page renders again (show() doesn't check pending)
        await joinerPage.getByRole('button', { name: 'Join Location' }).click();

        // The POST handler detects the existing pending request and redirects
        await joinerPage.waitForURL('**/dashboard');
    });

    // ── 7. Already-member is redirected to location ──────────────────────
    test('already-member visiting join link is redirected to location', async () => {
        await page.goto(`/locations/join/${seed.active_token}`);

        // Admin is already a member — should redirect to location show page
        await page.waitForURL(`**/locations/${seed.location_id}`);
    });

    // ── 8. Invalid token shows error ─────────────────────────────────────
    test('invalid token redirects to dashboard with error', async () => {
        await page.goto('/locations/join/invalidtoken00000000000000000000');

        await page.waitForURL('**/dashboard');
        await expect(page.getByText('Invalid join link.')).toBeVisible();
    });

    // ── 9. Expired token shows error ─────────────────────────────────────
    test('expired token redirects to dashboard with error', async () => {
        await page.goto(`/locations/join/${seed.expired_token}`);

        await page.waitForURL('**/dashboard');
        await expect(
            page.getByText(/expired|no longer valid/i),
        ).toBeVisible();
    });

    // ── 10. Brand-new user registers from the join link ─────────────────
    test('brand-new user can register from a join link and sends a request', async ({ browser }) => {
        const freshPage = await browser.newPage();

        await freshPage.goto(`/locations/join/${seed.active_token}`);
        await expect(freshPage.getByRole('heading', { name: 'Join Join Links E2E Lab' })).toBeVisible();
        await freshPage.getByRole('link', { name: 'Create account' }).click();

        const register = async (email: string, confirmation: string) => {
            await freshPage.getByLabel('Name').fill('Join Newcomer');
            await freshPage.getByLabel('Email').fill(email);
            await freshPage.getByLabel('Password', { exact: true }).fill('Password123!');
            await freshPage.getByLabel('Confirm Password').fill(confirmation);
            await freshPage.getByRole('button', { name: 'Register' }).click();
        };
        const email = `join-newcomer-${Date.now()}@e2e.local`;

        await register(TEST_USER.email, 'Password123!');
        await expect(freshPage.getByText('already been taken')).toBeVisible();
        await register(email, 'DifferentPassword1!');
        await expect(freshPage.getByText(/confirmation does not match/)).toBeVisible();

        await register(email, 'Password123!');
        await freshPage.waitForURL('**/verify-email');
        await expect(freshPage.getByText('Your request to join Join Links E2E Lab was sent')).toBeVisible();

        await freshPage.close();
    });

    test('someone with an account can log in from a join link', async ({ browser }) => {
        const guestPage = await browser.newPage();

        await guestPage.goto(`/locations/join/${seed.active_token}`);
        await guestPage.getByRole('link', { name: 'I already have an account' }).click();
        await guestPage.waitForURL('**/login');

        await guestPage.close();
    });

    // ── 11. Revoke a join link ───────────────────────────────────────────
    test('admin can revoke a join link', async () => {
        await page.goto(`/locations/${seed.location_id}/users`);
        await page.getByRole('button', { name: /Join Links/ }).click();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());

        // Click the first Revoke button
        await page.getByRole('button', { name: 'Revoke' }).first().click();

        // Flash message
        await expect(page.getByText('Join link revoked successfully.')).toBeVisible();
    });
});
