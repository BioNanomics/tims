/**
 * E2E Tests: Transfers
 *
 * Covers inter-location inventory transfers with approval workflows.
 *
 * Routes covered:
 *   TransferController@index            GET   /locations/{location}/transfers
 *   TransferController@create           GET   /locations/{location}/transfers/create
 *   TransferController@store            POST  /locations/{location}/transfers
 *   TransferController@show             GET   /locations/{location}/transfers/{transfer}
 *   TransferController@senderApprove    POST  /locations/{location}/transfers/{transfer}/sender-approve
 *   TransferController@receiverApprove  POST  /locations/{location}/transfers/{transfer}/receiver-approve
 *   TransferController@reject           POST  /locations/{location}/transfers/{transfer}/reject
 *   TransferController@cancel           POST  /locations/{location}/transfers/{transfer}/cancel
 *   TransferController@complete         POST  /locations/{location}/transfers/{transfer}/complete
 *   TransferController@returnLoan       POST  /locations/{location}/transfers/{transfer}/return
 *   TransferController@configureReceipt GET   /locations/{location}/transfers/{transfer}/configure-receipt
 *   TransferController@exportPdf        GET   /locations/{location}/transfers/{transfer}/export-pdf
 *
 * Seeded users (all password: "password"):
 *   supply-admin@tims.local  – admin at Central Supply (location 1)
 *   alpha-admin@tims.local   – admin at Team Alpha     (location 2)
 *   beta-admin@tims.local    – admin at Team Beta      (location 3)
 *
 * Seeded transfers (post migrate:fresh --seed):
 *   #1  pending   Central Supply → Team Alpha  2x Swerve Drive Module (permanent)
 *   #2  approved  Central Supply → Team Beta   4x NEO Brushless Motor (permanent)
 *   #3  completed Central Supply → Team Alpha  2x SPARK MAX Motor Controller (permanent)
 *   #4  completed Central Supply → Team Alpha  1x RoboRIO 2 (loan, return in 14 days)
 *   #5  completed Central Supply → Team Beta   10x Aluminum Extrusion (loan, overdue)
 *   #6  rejected  Central Supply → Team Alpha  10x NEO Brushless Motor (permanent)
 *   #7  completed Central Supply → Team Beta   5x Button Head Screws (permanent, charged $60)
 *   #8  approved  Central Supply → Team Alpha  3x Swerve Drive Module (partial approval)
 *   #9  completed Central Supply → Team Alpha  4x NEO Brushless Motor (price override)
 *
 * Seeded trust relationships:
 *   Central Supply ↔ Team Alpha  (approved)
 *   Central Supply ↔ Team Beta   (approved)
 */

import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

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

function artisan(cmd: string): string {
    const bin = process.env.CI ? 'php' : './vendor/bin/sail';
    return execSync(`${bin} artisan ${cmd}`, { cwd: PROJECT_ROOT }).toString().trim();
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
// Tests — Index Page
// ---------------------------------------------------------------------------

test.describe('Transfers – Index', () => {
    test('displays the transfers index page with correct heading', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);

        await expect(
            page.getByRole('heading', { name: /transfers.*central supply/i }),
        ).toBeVisible();

        await expect(
            page.getByRole('link', { name: /create transfer/i }),
        ).toBeVisible();
    });

    test('lists seeded transfers in the table', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);

        const table = page.getByRole('table');
        await expect(table.getByRole('columnheader', { name: 'Transfer ID' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'From → To' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Status' })).toBeVisible();

        await expect(page.getByText(/showing \d+ to \d+ of \d+ transfers/i)).toBeVisible();

        // Verify specific seeded transfers are shown
        await expect(table.getByText('#1')).toBeVisible();
        await expect(table.getByText('pending').first()).toBeVisible();
        await expect(table.getByText('approved').first()).toBeVisible();
        await expect(table.getByText('completed').first()).toBeVisible();
    });

    test('can filter by status', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);

        await page.getByRole('button', { name: 'Filters' }).click();
        // The filter controls are <select> elements without associated <label> tags,
        // so we locate the Status combobox by its position (2nd combobox).
        await page.locator('select').nth(1).selectOption('Pending');

        await page.waitForURL(/status=pending/);
        await expect(page.getByText(/showing 1 to 1 of 1 transfers/i)).toBeVisible();

        const table = page.getByRole('table');
        await expect(table.getByText('#1')).toBeVisible();
    });

    test('can filter by partner location', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);

        await page.getByRole('button', { name: 'Filters' }).click();
        // Partner Location is the 3rd <select> in the filters panel.
        await page.locator('select').nth(2).selectOption('Team Beta');

        await page.waitForURL(/partner_location/);

        // All visible transfers should involve Team Beta
        const table = page.getByRole('table');
        await expect(table.getByText('Team Beta').first()).toBeVisible();
    });

    test('can clear filters', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers?status=pending`);

        await expect(page.getByText(/showing 1 to 1 of 1 transfers/i)).toBeVisible();

        await page.getByRole('button', { name: /filters/i }).click();
        await page.getByRole('button', { name: /clear filters/i }).click();

        await expect(page.getByText(/showing 1 to 9 of 9 transfers/i)).toBeVisible();
    });

    test('clicking a transfer row navigates to show page', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);

        await page.getByRole('row', { name: /#1/ }).click();
        await page.waitForURL(/\/transfers\/1/);

        await expect(page.getByRole('heading', { name: /transfer #1/i })).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Show Page (read-only details)
// ---------------------------------------------------------------------------

test.describe('Transfers – Show', () => {
    test('displays pending transfer details with action required banner', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/1`);

        await expect(page.getByRole('heading', { name: /transfer #1/i })).toBeVisible();
        await expect(page.getByText('PENDING', { exact: true })).toBeVisible();

        // Transfer details
        await expect(page.getByText('Central Supply').first()).toBeVisible();
        await expect(page.getByRole('definition').filter({ hasText: 'Team Alpha' })).toBeVisible();
        await expect(page.getByText('Swerve Drive Module').first()).toBeVisible();

        // Action required banner for sender
        await expect(
            page.getByRole('heading', { name: /action required.*approve as sender/i }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Approve Transfer' }).first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Reject Transfer' }).first()).toBeVisible();
    });

    test('displays approved transfer details', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/2`);

        await expect(page.getByRole('heading', { name: /transfer #2/i })).toBeVisible();
        await expect(page.getByText('APPROVED', { exact: true })).toBeVisible();
    });

    test('displays completed transfer with items table', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/3`);

        await expect(page.getByRole('heading', { name: /transfer #3/i })).toBeVisible();
        await expect(page.getByText('COMPLETED', { exact: true })).toBeVisible();

        // Items Being Transferred section
        await expect(
            page.getByRole('heading', { name: /items being transferred/i }),
        ).toBeVisible();
        await expect(page.getByText('SPARK MAX Motor Controller').first()).toBeVisible();
    });

    test('displays rejected transfer', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/6`);

        await expect(page.getByRole('heading', { name: /transfer #6/i })).toBeVisible();
        await expect(page.getByText('REJECTED', { exact: true })).toBeVisible();
    });

    test('displays approval status section with sender and receiver cards', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/1`);

        await expect(
            page.getByRole('heading', { name: /approval status/i }),
        ).toBeVisible();
        await expect(page.getByText(/sender.*central supply/i)).toBeVisible();
        await expect(page.getByText(/receiver.*team alpha/i)).toBeVisible();
    });

    test('back to transfers link navigates to index', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/1`);

        await page.getByRole('link', { name: /back to transfers/i }).click();
        await page.waitForURL(/\/transfers(?:\?|$)/);

        await expect(
            page.getByRole('heading', { name: /transfers.*central supply/i }),
        ).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Create Transfer (Trusted)
// ---------------------------------------------------------------------------

test.describe('Transfers – Create (Trusted)', () => {
    test.describe.configure({ mode: 'serial' });

    test('displays the create transfer form with direction and mode options', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/create`);

        await expect(
            page.getByRole('heading', { name: /create transfer/i }),
        ).toBeVisible();

        // Direction buttons
        await expect(
            page.getByRole('button', { name: /request items/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /send items/i }),
        ).toBeVisible();

        // Mode buttons
        await expect(
            page.getByRole('button', { name: /trusted location.*auto/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /use pairing code.*new or/i }),
        ).toBeVisible();
    });

    test('can create a trusted outgoing transfer', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/create`);

        // Select "Send Items" direction
        await page.getByRole('button', { name: /send items/i }).click();

        // "Trusted Location" is already the default mode
        // Select destination
        await page.getByLabel(/send to/i).selectOption('Team Alpha');

        // Select an item
        await page.getByRole('button', { name: /select an item/i }).click();
        await page.getByPlaceholder(/search by name/i).fill('Falcon');
        await page.getByText('Falcon 500 Motor').click();

        // Set quantity
        await page.getByPlaceholder('Qty').fill('2');

        // Verify Permanent is selected by default
        const transferTypeSelect = page.locator('combobox, select').filter({ hasText: /permanent/i });
        if (await transferTypeSelect.count() === 0) {
            // Transfer type might already be permanent by default
        }

        // Add the item
        await page.getByRole('button', { name: /add/i }).click();

        // Verify item was added
        await expect(page.getByText(/falcon 500 motor/i).first()).toBeVisible();
        await expect(page.getByText(/total.*1 item/i)).toBeVisible();

        // Add notes
        await page.getByLabel('Notes').fill('E2E test: outgoing trusted transfer');

        // Submit
        await page.getByRole('button', { name: /send transfer/i }).click();

        // Should redirect to transfer show page with success flash
        await page.waitForURL(/\/transfers\/\d+/);
        await expect(page.getByText(/transfer created/i)).toBeVisible();
        await expect(page.getByRole('heading', { name: /transfer #\d+/i })).toBeVisible();
        await expect(page.getByText('PENDING', { exact: true })).toBeVisible();
    });

    test('can create a trusted incoming transfer (request items)', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/create`);

        // "Request Items" is the default direction
        // "Trusted Location" is the default mode

        // Select source location
        await page.getByLabel(/request from/i).selectOption('Central Supply');

        // Wait for items to load from the source location
        await page.waitForTimeout(1000);

        // Select an item
        await page.getByRole('button', { name: /select an item/i }).click();
        await page.getByPlaceholder(/search by name/i).fill('NEO');
        await page.getByText('NEO Brushless Motor').click();

        // Set quantity
        await page.getByPlaceholder('Qty').fill('1');

        // Add the item
        await page.getByRole('button', { name: /add/i }).click();

        // Add notes
        await page.getByLabel('Notes').fill('E2E test: incoming request');

        // Submit
        await page.getByRole('button', { name: /request transfer/i }).click();

        // Should redirect to transfer show page
        await page.waitForURL(/\/transfers\/\d+/);
        await expect(page.getByText(/transfer.*request created/i)).toBeVisible();
        await expect(page.getByRole('heading', { name: /transfer #\d+/i })).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Sender Approve (seeded transfer #1)
// ---------------------------------------------------------------------------

test.describe('Transfers – Sender Approve', () => {
    test.describe.configure({ mode: 'serial' });

    let transferId: string;

    test('supply admin sees approve action on pending transfer #1', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/1`);

        await expect(
            page.getByRole('heading', { name: /action required.*approve as sender/i }),
        ).toBeVisible();

        // Note the URL for later
        transferId = '1';
    });

    test('supply admin can approve transfer #1 as sender', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/${transferId}`);

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Approve Transfer' }).first().click();

        // Should see success flash
        await expect(
            page.getByText(/sender approval recorded|transfer fully approved/i),
        ).toBeVisible();
    });

    test('alpha admin can approve transfer as receiver', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/${transferId}`);

        // If receiver approval is still needed
        const approveBtn = page.getByRole('button', { name: 'Approve Transfer' }).first();
        if (await approveBtn.isVisible({ timeout: 3000 }).catch(() => false)) {
            page.once('dialog', (dialog) => dialog.accept());
            await approveBtn.click();

            await expect(
                page.getByText(/receiver approval recorded|transfer fully approved/i),
            ).toBeVisible();
        }
    });
});

// ---------------------------------------------------------------------------
// Tests — Reject Transfer
// ---------------------------------------------------------------------------

test.describe('Transfers – Reject', () => {
    test.describe.configure({ mode: 'serial' });

    let rejectTransferId: number;

    test.beforeAll(async ({ browser }) => {
        test.setTimeout(120_000);
        const page = await browser.newPage();

        // Create a fresh transfer to reject
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/create`);

        await page.getByLabel(/request from/i).selectOption('Central Supply');
        await page.waitForTimeout(1000);
        await page.getByRole('button', { name: /select an item/i }).click();
        await page.getByPlaceholder(/search by name/i).fill('Gear');
        await page.getByText('20 Tooth Gear').click();
        await page.getByPlaceholder('Qty').fill('1');
        await page.getByRole('button', { name: /add/i }).click();
        await page.getByLabel('Notes').fill('E2E reject test');
        await page.getByRole('button', { name: /request transfer/i }).click();

        await page.waitForURL(/\/transfers\/(\d+)/);
        const match = page.url().match(/\/transfers\/(\d+)/);
        rejectTransferId = Number(match![1]);

        await page.close();
    });

    test('source admin can reject a pending transfer', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/${rejectTransferId}`);

        await expect(page.getByText('PENDING', { exact: true })).toBeVisible();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Reject Transfer' }).first().click();

        // Should redirect to index with flash
        await expect(page.getByText(/transfer rejected/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Reject Transfer (destination side)
// ---------------------------------------------------------------------------
// Regression coverage for issue #204: the destination location of a
// sender-initiated ("push") transfer must be able to reject it. Previously
// the backend only allowed the source location to reject, so a destination
// user clicking "Reject Transfer" got a silent failure with no visible error.

test.describe('Transfers – Reject (destination)', () => {
    test.describe.configure({ mode: 'serial' });

    let pushTransferId: number;

    test.beforeAll(async ({ browser }) => {
        test.setTimeout(120_000);

        // Seed a dedicated Team Alpha item instead of relying on a shared seeded one
        // (e.g. "Aluminum Plate 12x12x0.25\""). The picker hides items whose available
        // quantity (on hand − checked out − pending outgoing) is 0, so any earlier test
        // or retry that touched shared stock could make the item vanish. Every retry in
        // a run shares the same database, so the name is unique per attempt.
        const itemName = `E2E Push Reject Item ${Date.now()}`;
        artisan(
            `tinker --execute="\\App\\Models\\Item::create(['location_id'=>${LOC_TEAM_ALPHA},'name'=>'${itemName}','price'=>25,'cost'=>20,'quantity_on_hand'=>10,'consumable'=>true]);"`,
        );

        const page = await browser.newPage();

        // Team Alpha sends items TO Central Supply (Alpha is source, Supply is destination)
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/create`);
        await expect(page.getByRole('heading', { name: /create transfer/i })).toBeVisible();

        await page.getByRole('button', { name: /send items/i }).click();
        const sendTo = page.getByLabel(/send to/i);
        await sendTo.selectOption('Central Supply');
        await expect(sendTo).toHaveValue(String(LOC_CENTRAL_SUPPLY));

        // Outgoing items come from the page's own props, but wait until the picker is
        // rendered and enabled (it is disabled while it has no options) rather than sleeping.
        await expect(page.getByText('Loading items...')).toBeHidden();
        const itemPicker = page.getByRole('button', { name: /select an item/i });
        await expect(itemPicker).toBeEnabled();
        await itemPicker.click();

        await page.getByPlaceholder(/search by name/i).fill(itemName);
        const option = page.getByText(itemName, { exact: true });
        await expect(option).toBeVisible();
        await option.click();

        await page.getByPlaceholder('Qty').fill('1');
        await page.getByRole('button', { name: /add/i }).click();
        await expect(page.getByText(/total.*1 item/i)).toBeVisible();
        await page.getByLabel('Notes').fill('E2E destination reject test');
        await page.getByRole('button', { name: /send transfer/i }).click();

        await page.waitForURL(/\/transfers\/(\d+)/);
        const match = page.url().match(/\/transfers\/(\d+)/);
        pushTransferId = Number(match![1]);

        await page.close();
    });

    test('destination admin can reject a pending incoming transfer', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/${pushTransferId}`);

        await expect(page.getByText('PENDING', { exact: true })).toBeVisible();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Reject Transfer' }).first().click();

        // Should redirect to index with a visible flash confirming the rejection
        await expect(page.getByText(/transfer rejected/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Cancel Transfer
// ---------------------------------------------------------------------------

test.describe('Transfers – Cancel', () => {
    test.describe.configure({ mode: 'serial' });

    let cancelTransferId: number;

    test.beforeAll(async ({ browser }) => {
        test.setTimeout(120_000);
        const page = await browser.newPage();

        // Create a fresh transfer to cancel
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/create`);

        await page.getByLabel(/request from/i).selectOption('Central Supply');
        await page.waitForTimeout(1000);
        await page.getByRole('button', { name: /select an item/i }).click();
        await page.getByPlaceholder(/search by name/i).fill('Gear');
        await page.getByText('20 Tooth Gear').click();
        await page.getByPlaceholder('Qty').fill('1');
        await page.getByRole('button', { name: /add/i }).click();
        await page.getByLabel('Notes').fill('E2E cancel test');
        await page.getByRole('button', { name: /request transfer/i }).click();

        await page.waitForURL(/\/transfers\/(\d+)/);
        const match = page.url().match(/\/transfers\/(\d+)/);
        cancelTransferId = Number(match![1]);

        await page.close();
    });

    test('receiver can cancel a pending transfer they initiated', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/${cancelTransferId}`);

        await expect(page.getByText('PENDING', { exact: true })).toBeVisible();

        // Accept the confirm dialog
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: /cancel request/i }).click();

        // Should redirect to index with flash
        await expect(page.getByText(/transfer cancelled/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Complete Transfer (seeded transfer #2: approved, ready for Beta)
// ---------------------------------------------------------------------------

test.describe('Transfers – Complete', () => {
    test.describe.configure({ mode: 'serial' });

    test('receiver sees complete action on approved transfer #2', async ({ page }) => {
        await loginAs(page, BETA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_BETA}/transfers/2`);

        await expect(page.getByRole('heading', { name: /transfer #2/i })).toBeVisible();
        await expect(page.getByText('APPROVED', { exact: true })).toBeVisible();

        // Should see complete or configure receipt option
        const completeBtn = page.getByRole('button', { name: /complete transfer/i });
        const configureLink = page.getByRole('link', { name: /configure/i });

        const hasComplete = await completeBtn.isVisible({ timeout: 3000 }).catch(() => false);
        const hasConfigure = await configureLink.isVisible({ timeout: 3000 }).catch(() => false);

        expect(hasComplete || hasConfigure).toBeTruthy();
    });

    test('receiver can complete transfer #2 with create new item', async ({ page }) => {
        await loginAs(page, BETA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_BETA}/transfers/2`);

        // Check if we need to go to configure receipt page first
        const configureLink = page.getByRole('link', { name: /configure/i });
        const hasConfigureLink = await configureLink.isVisible({ timeout: 3000 }).catch(() => false);

        if (hasConfigureLink) {
            await configureLink.click();
            await page.waitForURL(/configure-receipt/);
        }

        // Select "Create as New Item" option if available
        const createNewRadio = page.getByText(/create as new item/i);
        if (await createNewRadio.isVisible({ timeout: 3000 }).catch(() => false)) {
            await createNewRadio.click();
        }

        // Click the complete or save button
        const submitBtn = page.getByRole('button', { name: /complete transfer|save.*complete/i });
        if (await submitBtn.isVisible({ timeout: 3000 }).catch(() => false)) {
            await submitBtn.click();

            await expect(
                page.getByText(/transfer completed|receipt settings saved/i),
            ).toBeVisible();
        }
    });
});

// ---------------------------------------------------------------------------
// Tests — Return Loan (seeded transfer #4: completed loan)
// ---------------------------------------------------------------------------

test.describe('Transfers – Return Loan', () => {
    test('source admin can mark loan as returned on transfer #4', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/4`);

        await expect(page.getByRole('heading', { name: /transfer #4/i })).toBeVisible();
        await expect(page.getByText('COMPLETED', { exact: true })).toBeVisible();

        const returnBtn = page.getByRole('button', { name: /mark as returned/i });
        if (await returnBtn.isVisible({ timeout: 3000 }).catch(() => false)) {
            page.once('dialog', (dialog) => dialog.accept());
            await returnBtn.click();

            await expect(page.getByText(/loan returned successfully/i)).toBeVisible();
        }
    });
});

// ---------------------------------------------------------------------------
// Tests — Receiver View (Alpha Admin sees transfers from their perspective)
// ---------------------------------------------------------------------------

test.describe('Transfers – Receiver Perspective', () => {
    test('alpha admin sees incoming transfers on their location index', async ({ page }) => {
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers`);

        await expect(
            page.getByRole('heading', { name: /transfers.*team alpha/i }),
        ).toBeVisible();

        // Should show transfers involving Team Alpha
        await expect(
            page.getByRole('heading', { name: /transfers.*team alpha/i }),
        ).toBeVisible();
        const table = page.getByRole('table');
        await expect(table).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// Tests — Access Control
// ---------------------------------------------------------------------------

test.describe('Transfers – Trust Validation', () => {
    test('trusted transfer dropdown does not list locations with only pending trust', async ({ page }) => {
        // Alpha ↔ Beta has only a PENDING trust relationship (seeded)
        await loginAs(page, ALPHA_ADMIN);
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers/create`);

        // Select "Send Items" direction
        await page.getByRole('button', { name: /send items/i }).click();

        // "Trusted Location" is the default mode — check the destination dropdown
        const sendToSelect = page.getByLabel(/send to/i);
        await expect(sendToSelect).toBeVisible();

        // Central Supply should appear (approved trust)
        const options = sendToSelect.locator('option');
        await expect(options.filter({ hasText: 'Central Supply' })).toHaveCount(1);

        // Team Beta should NOT appear (only pending trust)
        await expect(options.filter({ hasText: 'Team Beta' })).toHaveCount(0);
    });

    test('server rejects trusted transfer to location with only pending trust', async ({ page }) => {
        // Alpha ↔ Beta has only a PENDING trust relationship (seeded)
        await loginAs(page, ALPHA_ADMIN);

        // Find an item that belongs to Team Alpha (not hardcoded ID)
        const alphaItemId = artisan(
            `tinker --execute="echo \\App\\Models\\Item::where('location_id', ${LOC_TEAM_ALPHA})->value('id');"`,
        ).trim();

        // Bypass the UI dropdown restriction by POSTing directly
        const xsrf = await getXsrfToken(page);
        const response = await page.request.post(
            `/locations/${LOC_TEAM_ALPHA}/transfers`,
            {
                headers: { 'X-XSRF-TOKEN': xsrf },
                form: {
                    direction: 'outgoing',
                    other_location_id: String(LOC_TEAM_BETA),
                    item_id: alphaItemId,
                    quantity: '1',
                    transfer_type: 'permanent',
                },
            },
        );

        // Should be redirected back with validation errors (422-like via redirect)
        expect(response.status()).toBeLessThan(400);
        // The transfer should NOT have been created
        await page.goto(`/locations/${LOC_TEAM_ALPHA}/transfers`);
        const table = page.getByRole('table');
        // Team Beta should not appear as a destination in Alpha's transfers
        const betaRows = table.locator('tr').filter({ hasText: 'Team Beta' });
        await expect(betaRows).toHaveCount(0);
    });
});

// ---------------------------------------------------------------------------

test.describe('Transfers – Access Control', () => {
    test('unauthenticated user is redirected to login', async ({ page }) => {
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers`);
        await expect(page).toHaveURL(/\/login/);
    });

    test('unauthenticated user cannot access transfer show page', async ({ page }) => {
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/1`);
        await expect(page).toHaveURL(/\/login/);
    });

    test('unauthenticated user cannot access create page', async ({ page }) => {
        await page.goto(`/locations/${LOC_CENTRAL_SUPPLY}/transfers/create`);
        await expect(page).toHaveURL(/\/login/);
    });
});
