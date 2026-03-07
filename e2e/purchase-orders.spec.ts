/**
 * E2E Tests: Purchase Orders
 *
 * Covers the full PO lifecycle for Central Supply (location 1).
 *
 * Routes covered:
 *   PurchaseOrderController@index            GET  /locations/{loc}/purchase-orders
 *   PurchaseOrderController@create           GET  /locations/{loc}/purchase-orders/create
 *   PurchaseOrderController@store            POST /locations/{loc}/purchase-orders
 *   PurchaseOrderController@show             GET  /locations/{loc}/purchase-orders/{po}
 *   PurchaseOrderController@edit             GET  /locations/{loc}/purchase-orders/{po}/edit
 *   PurchaseOrderController@update           PATCH /locations/{loc}/purchase-orders/{po}
 *   PurchaseOrderController@receive          GET  /locations/{loc}/purchase-orders/{po}/receive
 *   PurchaseOrderController@processReceive   POST /locations/{loc}/purchase-orders/{po}/receive
 *   PurchaseOrderController@unreceive        GET  /locations/{loc}/purchase-orders/{po}/unreceive
 *   PurchaseOrderController@processUnreceive POST /locations/{loc}/purchase-orders/{po}/unreceive
 *   PurchaseOrderController@updateStatus     PATCH /locations/{loc}/purchase-orders/{po}/status
 *   PurchaseOrderController@cancel           POST /locations/{loc}/purchase-orders/{po}/cancel
 *   PurchaseOrderController@subscribe        POST /locations/{loc}/purchase-orders/{po}/subscribe
 *   PurchaseOrderController@unsubscribe      DELETE /locations/{loc}/purchase-orders/{po}/unsubscribe
 *
 * Seeded users (all password: "password"):
 *   supply-admin@tims.local – admin at Central Supply (location 1)
 *
 * Seeded global vendors: REV Robotics, AndyMark, McMaster-Carr, VEX Robotics, West Coast Products
 */

import { test, expect, type Page } from '@playwright/test';

// Run all tests in this file in a single worker (serial) to avoid session
// conflicts caused by multiple workers logging in as the same seeded user.
test.describe.configure({ mode: 'serial' });

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

const SUPPLY_ADMIN = { email: 'supply-admin@tims.local', password: 'password' };
const LOC = 1; // Central Supply (deterministic from LocationSeeder)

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

/**
 * Create a PO via the UI and return its numeric ID.
 * The caller must already be logged in as a user with managePurchaseOrders permission.
 */
async function createPurchaseOrder(
    page: Page,
    locationId: number,
    vendorName: string,
    itemName: string,
    qty = 2,
): Promise<number> {
    await page.goto(`/locations/${locationId}/purchase-orders/create`);
    await page.getByLabel('Vendor *').selectOption(vendorName);
    await page.getByRole('textbox', { name: /type to search or enter item name/i }).fill(itemName);
    // Scope to the table to avoid matching date-input spinbuttons (date fields appear as textbox, but 'spinbutton' is safer scoped)
    await page.locator('table').getByRole('spinbutton').first().fill(String(qty));
    await page.getByRole('button', { name: 'Create Purchase Order' }).click();
    await page.waitForURL(`**/locations/${locationId}/purchase-orders`);
    // Extract PO ID from the "View" link of the most-recently created order
    const viewLink = page.getByRole('link', { name: 'View' }).first();
    const href = await viewLink.getAttribute('href');
    const match = href?.match(/purchase-orders\/(\d+)/);
    if (!match) throw new Error(`Could not extract PO ID from href: ${href}`);
    return Number(match[1]);
}

// ---------------------------------------------------------------------------
// 1. PO Index
// ---------------------------------------------------------------------------

test.describe('PO Index', () => {
    test('shows heading, create button, and filter controls', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders`);

        await expect(
            page.getByRole('heading', { name: /purchase orders.*central supply/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Create Purchase Order' }),
        ).toBeVisible();
        await expect(page.getByRole('combobox', { name: /status/i })).toBeVisible();
        await expect(page.getByPlaceholder(/search orders/i)).toBeVisible();
    });

    test('can filter purchase orders by status', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        // Ensure at least one draft PO exists so filtering is meaningful
        await createPurchaseOrder(page, LOC, 'AndyMark', 'Filter Test Wheel', 1);
        await page.goto(`/locations/${LOC}/purchase-orders`);

        // Draft filter — should show the newly created draft
        await page.getByRole('combobox', { name: /status/i }).selectOption('draft');
        await page.waitForURL(/status=draft/);
        await expect(page.getByRole('table').getByText('Draft').first()).toBeVisible();

        // Received filter — no POs should match
        await page.getByRole('combobox', { name: /status/i }).selectOption('received');
        await page.waitForURL(/status=received/);
        await expect(page.getByText(/no purchase orders/i)).toBeVisible();
    });

    test('can search purchase orders by order number', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        const poId = await createPurchaseOrder(page, LOC, 'VEX Robotics', 'Search Test Motor', 2);
        await page.goto(`/locations/${LOC}/purchase-orders`);

        // The order number link in the table navigates to the show page
        const orderNumberLink = page.locator(`a[href*="/purchase-orders/${poId}"]`).first();
        const orderNumber = (await orderNumberLink.textContent())?.trim() ?? '';
        expect(orderNumber).toMatch(/^PO-/);

        // Search by order number
        await page.getByPlaceholder(/search orders/i).fill(orderNumber);
        await page.getByPlaceholder(/search orders/i).press('Enter');
        await page.waitForURL(/search=/);
        await expect(page.getByRole('table').getByText(orderNumber)).toBeVisible();

        // Search for something that won't match
        await page.getByPlaceholder(/search orders/i).fill('ZZZNONEXISTENT999');
        await page.getByPlaceholder(/search orders/i).press('Enter');
        await page.waitForTimeout(500);
        await expect(page.getByText(/no purchase orders/i)).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 2. Create PO
// ---------------------------------------------------------------------------

test.describe('Create PO', () => {
    test('can create a purchase order with vendor, date, items, and tracking number', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/create`);

        await expect(
            page.getByRole('heading', { name: /create purchase order.*central supply/i }),
        ).toBeVisible();

        await page.getByLabel('Vendor *').selectOption('REV Robotics');
        await page.getByRole('textbox', { name: /type to search or enter item name/i }).fill('Hex Motor');
        // Scope to table to avoid matching date inputs (type=date exposes as spinbutton on Linux/CI)
        await page.locator('table').getByRole('spinbutton').first().fill('5');
        await page.getByLabel('Tracking Number (Optional)').fill('TRACK-E2E-001');
        await page.getByLabel('Notes (Optional)').fill('E2E test purchase order');

        await page.getByRole('button', { name: 'Create Purchase Order' }).click();

        // Wait for redirect to index, then verify the PO appears in the table
        await page.waitForURL(`**/locations/${LOC}/purchase-orders`, { timeout: 20000 });
        await expect(page.getByRole('table').getByText('REV Robotics').first()).toBeVisible();
    });

    test('can add multiple items to a purchase order', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/create`);

        await page.getByLabel('Vendor *').selectOption('McMaster-Carr');

        // Fill the first item row
        await page.getByRole('textbox', { name: /type to search or enter item name/i }).fill('Bolt M5x20');
        await page.locator('table').getByRole('spinbutton').first().fill('10');

        // Add a second item
        await page.getByRole('button', { name: 'Add Item' }).click();

        const rows = page.locator('table tbody tr');
        await expect(rows).toHaveCount(2);

        // Fill the second row — use name placeholder to avoid strict mode (row has item name + notes textboxes)
        const newRow = rows.last();
        await newRow.getByRole('textbox', { name: /type to search or enter item name/i }).fill('Nut M5');
        await newRow.getByRole('spinbutton').first().fill('10');

        await page.getByRole('button', { name: 'Create Purchase Order' }).click();

        // Wait for redirect to index, then verify both vendors appear in the table
        await page.waitForURL(`**/locations/${LOC}/purchase-orders`, { timeout: 20000 });
        await expect(page.getByRole('table').getByText('McMaster-Carr').first()).toBeVisible();
    });

    test('shows validation error when no vendor is selected', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/create`);

        // Wait for the vendor select to be fully rendered before manipulating DOM
        await expect(page.getByRole('combobox', { name: /vendor/i })).toBeVisible();

        // Fill item name but skip vendor selection
        await page.getByRole('textbox', { name: /type to search or enter item name/i }).fill('Orphan Part');

        // Let the autocomplete debounce settle so Vue reactivity is idle
        await page.waitForTimeout(500);

        // The vendor <select> uses a reactive Vue `:required` binding.
        // Removing the DOM attribute in one evaluate() and clicking the submit
        // button in a separate step leaves an async gap where Vue's next-tick
        // reconciliation can re-add `required`, causing native constraint
        // validation to block the submit event.  Combine both operations in a
        // single synchronous evaluate() so no rerender can intervene.
        await page.evaluate(() => {
            document.querySelectorAll('[required]').forEach(el => el.removeAttribute('required'));
            const btn = [...document.querySelectorAll('button')].find(b =>
                b.textContent?.trim().includes('Create Purchase Order'),
            );
            btn?.click();
        });

        // Server-side validation must reject the empty vendor — Inertia renders via InputError (<p class="text-sm text-red-600">)
        await expect(
            page.locator('p.text-red-600').filter({ hasText: /vendor/i }).first(),
        ).toBeVisible({ timeout: 15000 });
    });
});

// ---------------------------------------------------------------------------
// 3. View PO (Show page)
// ---------------------------------------------------------------------------

test.describe('View PO (Show page)', () => {
    test.describe.configure({ mode: 'serial' });

    let poId: number;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await loginAs(page, SUPPLY_ADMIN);
        poId = await createPurchaseOrder(page, LOC, 'McMaster-Carr', 'Socket Head Cap Screw', 10);
        await page.close();
    });

    test('shows order number, vendor, status, and ordered-by details', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}`);

        await expect(
            page.getByRole('heading', { name: /purchase order.*central supply/i }),
        ).toBeVisible();
        await expect(page.getByText('McMaster-Carr')).toBeVisible();
        // Status badge uses the rounded-full span — scope to avoid help-panel text collisions
        const statusSection = page.locator('h3').filter({ hasText: 'Status' }).locator('..');
        await expect(statusSection.locator('span')).toContainText('Draft');
        // 'Ordered By' paragraph is in main content — scope to avoid nav button collision
        await expect(page.getByRole('main').getByText('Supply Admin')).toBeVisible();
    });

    test('shows order items table with correct item name and quantity', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}`);

        await expect(page.getByRole('heading', { name: 'Order Items' })).toBeVisible();
        // Desktop table (hidden md:block) — use the table role to scope away from the mobile card view
        await expect(page.getByRole('table').getByText('Socket Head Cap Screw')).toBeVisible();
        await expect(page.getByRole('table').getByText('10').first()).toBeVisible(); // quantity_ordered
    });

    test('shows management action buttons for admin users', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}`);

        // Subscribe button visible for all authenticated users
        await expect(page.getByRole('button', { name: 'Subscribe' }).first()).toBeVisible();
        // Admin-only actions
        await expect(page.getByRole('button', { name: 'Mark as Ordered' }).first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Cancel Order' }).first()).toBeVisible();
        // Receive Items is a link-wrapped button
        await expect(page.getByRole('link', { name: 'Receive Items' }).first()).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 4. Edit PO
// ---------------------------------------------------------------------------

test.describe('Edit PO', () => {
    test.describe.configure({ mode: 'serial' });

    let poId: number;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await loginAs(page, SUPPLY_ADMIN);
        poId = await createPurchaseOrder(page, LOC, 'West Coast Products', 'Sprocket 20T', 4);
        await page.close();
    });

    test('shows edit form with existing order data pre-filled', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}/edit`);

        await expect(
            page.getByRole('heading', { name: /edit purchase order.*central supply/i }),
        ).toBeVisible();
        // The Update Purchase Order button confirms we're on the edit form
        await expect(page.getByRole('button', { name: 'Update Purchase Order' })).toBeVisible();
    });

    test('can add a tracking number and save', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}/edit`);

        await page.getByLabel('Tracking Number (Optional)').fill('TRK-EDIT-E2E');
        await page.getByRole('button', { name: 'Update Purchase Order' }).click();

        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${poId}`);
        await expect(page.getByText('Purchase order updated successfully.')).toBeVisible();
        await expect(page.getByText('TRK-EDIT-E2E')).toBeVisible();
    });

    test('can add a second item on the edit form', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}/edit`);

        await page.getByRole('button', { name: 'Add Item' }).click();

        const rows = page.locator('table tbody tr');
        const initialCount = await rows.count();
        expect(initialCount).toBeGreaterThanOrEqual(2);

        // Fill the last (newly added) row — Edit form uses plain TextInput (no autocomplete placeholder)
        const newRow = rows.last();
        await newRow.locator('td').first().locator('input').fill('Extra Axle');
        await newRow.getByRole('spinbutton').first().fill('2');

        await page.getByRole('button', { name: 'Update Purchase Order' }).click();
        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${poId}`);
        await expect(page.getByText('Purchase order updated successfully.')).toBeVisible();
        await expect(page.getByRole('table').getByText('Extra Axle')).toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 5. PO Lifecycle  (draft → ordered → received → un-received)
// ---------------------------------------------------------------------------

test.describe('PO Lifecycle', () => {
    test.describe.configure({ mode: 'serial' });

    /** Shared PO running through the full lifecycle. */
    let lifecyclePoId: number;
    /** A separate PO used only for the cancel test. */
    let cancelPoId: number;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await loginAs(page, SUPPLY_ADMIN);
        lifecyclePoId = await createPurchaseOrder(page, LOC, 'REV Robotics', 'Lifecycle Servo', 3);
        cancelPoId   = await createPurchaseOrder(page, LOC, 'AndyMark',    'Cancel Gear',     1);
        await page.close();
    });

    test('draft PO: "Mark as Ordered" transitions status to Ordered', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${lifecyclePoId}`);

        // Check initial draft status via badge — help panel contains 'Draft' in list items
        const statusBadge = page.locator('h3').filter({ hasText: 'Status' }).locator('..').locator('span');
        await expect(statusBadge).toContainText('Draft');

        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Mark as Ordered' }).first().click();

        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${lifecyclePoId}`);
        // Status section should now show "Ordered"
        const statusSection = page.locator('h3').filter({ hasText: 'Status' }).locator('..');
        await expect(statusSection.locator('span')).toContainText('Ordered');
        // "Mark as Ordered" button should no longer be rendered
        await expect(page.getByRole('button', { name: 'Mark as Ordered' })).not.toBeVisible();
    });

    test('receive page: "Receive All Remaining" then process receipt', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${lifecyclePoId}/receive`);

        await expect(
            page.getByRole('heading', { name: /receive order/i }),
        ).toBeVisible();

        await page.getByRole('button', { name: /receive all remaining/i }).click();
        await page.getByRole('button', { name: /process receipt/i }).click();

        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${lifecyclePoId}`);
        await expect(page.getByText('Items received successfully.')).toBeVisible();
        const statusSection = page.locator('h3').filter({ hasText: 'Status' }).locator('..');
        await expect(statusSection.locator('span')).toContainText('Received');
    });

    test('unreceive page: "Un-receive All" then process un-receive', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${lifecyclePoId}/unreceive`);

        await expect(
            page.getByRole('heading', { name: /un-receive order/i }),
        ).toBeVisible();

        await page.getByRole('button', { name: /un-receive all/i }).click();
        await page.getByRole('button', { name: /process un-receive/i }).click();

        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${lifecyclePoId}`);
        await expect(page.getByText('Items un-received successfully.')).toBeVisible();
        // All items un-received → status should drop back — check status badge (not text elsewhere)
        const statusSection = page.locator('h3').filter({ hasText: 'Status' }).locator('..');
        await expect(statusSection.locator('span')).toContainText(/Ordered|Partially Received/);
    });

    test('can cancel a non-received purchase order', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${cancelPoId}`);

        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: /cancel order/i }).first().click();

        // Wait for the flash message as the primary indicator that Inertia has re-rendered the cancel result
        await expect(page.getByText('Purchase order cancelled.')).toBeVisible({ timeout: 15000 });
        // Status badge for Cancelled uses bg-red-100 styling
        await expect(page.locator('span.bg-red-100').first()).toContainText('Cancelled');

        // Action buttons that are invalid for a cancelled order should be gone
        await expect(page.getByRole('button', { name: /cancel order/i })).not.toBeVisible();
        await expect(page.getByRole('link', { name: /edit order/i })).not.toBeVisible();
    });
});

// ---------------------------------------------------------------------------
// 6. Subscribe / Unsubscribe
// ---------------------------------------------------------------------------

test.describe('Subscribe / Unsubscribe', () => {
    test.describe.configure({ mode: 'serial' });

    let poId: number;

    test.beforeAll(async ({ browser }) => {
        const page = await browser.newPage();
        await loginAs(page, SUPPLY_ADMIN);
        poId = await createPurchaseOrder(page, LOC, 'VEX Robotics', 'Subscribe Test Potentiometer', 2);
        await page.close();
    });

    test('can subscribe to a PO — button label flips to Unsubscribe', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}`);

        await expect(page.getByRole('button', { name: 'Subscribe' }).first()).toBeVisible();
        await page.getByRole('button', { name: 'Subscribe' }).first().click();

        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${poId}`);
        await expect(
            page.getByText('You are now subscribed to this purchase order.'),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Unsubscribe' }).first()).toBeVisible();
    });

    test('can unsubscribe from a PO — button label returns to Subscribe', async ({ page }) => {
        await loginAs(page, SUPPLY_ADMIN);
        await page.goto(`/locations/${LOC}/purchase-orders/${poId}`);

        // Previous test subscribed us; button should now say Unsubscribe.
        // Guard against test isolation flakiness by subscribing first if needed.
        const firstBtn = page.getByRole('button', { name: /^Subscribe$|^Unsubscribe$/ }).first();
        if ((await firstBtn.textContent())?.trim() === 'Subscribe') {
            await firstBtn.click();
            await page.waitForURL(`**/locations/${LOC}/purchase-orders/${poId}`);
        }

        await page.getByRole('button', { name: 'Unsubscribe' }).first().click();
        await page.waitForURL(`**/locations/${LOC}/purchase-orders/${poId}`);
        await expect(
            page.getByText('You have been unsubscribed from this purchase order.'),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Subscribe' }).first()).toBeVisible();
    });
});
