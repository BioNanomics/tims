/**
 * E2E Tests: Notifications
 *
 * Covers viewing and managing notifications.
 *
 * Routes covered:
 *   NotificationController@index          GET    /notifications
 *   NotificationController@markAsRead     PATCH  /notifications/{notification}/read
 *   NotificationController@markAllAsRead  POST   /notifications/read-all
 *
 * Note: The DELETE /notifications/{notification} route (destroy) has no UI
 * trigger in the current implementation — it is not tested here.
 *
 * Seeded data (via seed-notifications.php):
 *   2 unread: "Low Stock Alert", "Transfer Request"
 *   1 read:   "Checkout Overdue"
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Serial — tests mutate shared notification state.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TEST_USER = { email: 'e2e@example.com', password: 'Password123!' };
const SEED_SCRIPT = 'e2e/fixtures/seed-notifications.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function php(script: string, ...args: string[]): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail php';
    return `${bin} ${script} ${args.join(' ')}`;
}

function run(cmd: string): void {
    console.log(`[e2e:notifications]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

function seedNotifications(): void {
    run(php(SEED_SCRIPT, TEST_USER.email, 'seed'));
}

function clearNotifications(): void {
    run(php(SEED_SCRIPT, TEST_USER.email, 'clear'));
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

test.describe('Notifications', () => {
    let page: Page;

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await loginAs(page, TEST_USER);
    });

    test.afterAll(async () => {
        clearNotifications();
        await page.close();
    });

    // ── 1. Empty state ───────────────────────────────────────────────────
    test('shows empty state when no notifications exist', async () => {
        clearNotifications();
        await page.goto('/notifications');

        await expect(
            page.getByRole('heading', { name: 'Notifications' }),
        ).toBeVisible();
        await expect(page.getByText('No notifications')).toBeVisible();
    });

    // ── 2. Displays seeded notifications ─────────────────────────────────
    test('displays notifications with unread and read items', async () => {
        seedNotifications();
        await page.goto('/notifications');

        // All three notification titles visible (use .first() — desktop + mobile layouts duplicate text)
        await expect(page.getByText('Low Stock Alert').first()).toBeVisible();
        await expect(page.getByText('Transfer Request').first()).toBeVisible();
        await expect(page.getByText('Checkout Overdue').first()).toBeVisible();

        // Messages visible
        await expect(page.getByText('Widget is running low (Qty: 3)').first()).toBeVisible();
        await expect(page.getByText('New transfer request from Central Supply').first()).toBeVisible();
        await expect(page.getByText('Item XYZ checkout is overdue').first()).toBeVisible();

        // "Mark as Read" buttons for the 2 unread notifications (desktop only visible)
        const markButtons = page.getByRole('button', { name: 'Mark as Read' });
        await expect(markButtons.first()).toBeVisible();
    });

    // ── 3. Badge shows unread count ──────────────────────────────────────
    test('navigation badge shows unread notification count', async () => {
        // After seeding: 2 unread → badge text "2"
        const navLink = page.getByRole('link', { name: /Notifications\s+2/ });
        await expect(navLink).toBeVisible();
    });

    // ── 4. Mark individual as read ───────────────────────────────────────
    test('marks an individual notification as read', async () => {
        await page.getByRole('button', { name: 'Mark as Read' }).first().click();

        // Flash message
        await expect(page.getByText('Notification marked as read.')).toBeVisible();

        // Badge updates from 2 → 1
        await expect(
            page.getByRole('link', { name: /Notifications\s+1/ }),
        ).toBeVisible();

        // Only 1 "Mark as Read" button remaining
        await expect(
            page.getByRole('button', { name: 'Mark as Read' }),
        ).toHaveCount(1);
    });

    // ── 5. Mark all as read ──────────────────────────────────────────────
    test('marks all notifications as read', async () => {
        await page.getByRole('button', { name: 'Mark All as Read' }).click();

        // Flash message
        await expect(page.getByText('All notifications marked as read.')).toBeVisible();

        // Badge number gone — link text is just "Notifications"
        await expect(
            page.getByRole('link', { name: 'Notifications', exact: true }),
        ).toBeVisible();

        // No "Mark as Read" buttons remain
        await expect(
            page.getByRole('button', { name: 'Mark as Read' }),
        ).toHaveCount(0);
    });

    // ── 6. Click navigates to notification URL ───────────────────────────
    test('clicking a notification navigates to its URL', async () => {
        // Re-seed to get fresh notifications
        seedNotifications();
        await page.goto('/notifications');

        // Click the "Low Stock Alert" notification card (url → /dashboard)
        await page.getByText('Low Stock Alert').first().click();
        await page.waitForURL('**/dashboard');
        await expect(page).toHaveURL(/\/dashboard/);
    });
});
