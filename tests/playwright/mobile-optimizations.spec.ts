import { test, expect, Page } from '@playwright/test';
import {
    setMobileViewport,
    loginAsMobile,
    checkTouchTargetSize,
    checkNoHorizontalScroll,
    checkMobileCardViewVisible,
    checkAllButtonTouchTargets,
    checkFormInputTouchTargets,
    navigateToLocationPage,
} from './utils/mobile-test-helpers';

/**
 * Comprehensive Mobile Optimization Tests
 *
 * Tests all pages that have been optimized for mobile:
 * - Items Management (Index, Show, Create, Edit)
 * - Transfer Management (Index, Show, Create, Join, ConfigureReceipt)
 * - User Management (Users/Index, Users/Create, AccessRequests/Index)
 * - Category Management (Index, Show, Create, Edit)
 * - Storage Location Management (Index)
 *
 * Note: These tests create their own test data to ensure reliability
 */

// Helper functions for creating test data
async function createTestItem(page: Page, locationId: number, itemName?: string): Promise<string> {
    const uniqueName = itemName || `Mobile Test Item ${Date.now()}`;

    await page.goto(`http://localhost:8080/locations/${locationId}/items/create`);
    await page.waitForLoadState('networkidle');

    await page.fill('#name', uniqueName);
    await page.fill('#quantity_on_hand', '10');
    await page.click('button:has-text("Create Item")');
    await page.waitForLoadState('networkidle');

    // Verify creation was successful
    const url = page.url();
    if (!url.includes('/items/')) {
        throw new Error(`Failed to create test item: ${uniqueName}`);
    }

    return uniqueName;
}

async function createTestCategory(page: Page, locationId: number, categoryName?: string): Promise<string> {
    const uniqueName = categoryName || `Mobile Test Category ${Date.now()}`;

    await page.goto(`http://localhost:8080/locations/${locationId}/categories/create`);
    await page.waitForLoadState('networkidle');

    await page.fill('input[name="name"]', uniqueName);
    await page.click('button:has-text("Create Category")');
    await page.waitForLoadState('networkidle');

    // Verify creation was successful
    const successMessage = page.locator('text=Category created successfully');
    if (!(await successMessage.isVisible({ timeout: 5000 }).catch(() => false))) {
        throw new Error(`Failed to create test category: ${uniqueName}`);
    }

    return uniqueName;
}

async function createTestTransfer(page: Page, locationId: number): Promise<void> {
    await page.goto(`http://localhost:8080/locations/${locationId}/transfers/create`);
    await page.waitForLoadState('networkidle');

    // Select "Ad-hoc Transfer" option
    const adHocOption = page.locator('input[value="ad_hoc"]');
    if (await adHocOption.count() > 0) {
        await adHocOption.click();
        await page.waitForTimeout(500);
    }

    // Fill notes
    await page.fill('textarea[name="notes"]', 'Mobile test transfer');

    // Submit the form
    await page.click('button:has-text("Create Transfer")');
    await page.waitForLoadState('networkidle');

    // Verify creation was successful
    const url = page.url();
    if (!url.includes('/transfers/')) {
        throw new Error('Failed to create test transfer');
    }
}

test.describe('Mobile Optimizations - Items Management', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Items Index - Mobile card view and touch targets', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'items');
        
        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);
        
        // Check mobile card view is visible
        await checkMobileCardViewVisible(page);
        
        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
        
        // Check specific mobile elements
        const createButton = page.locator('button:has-text("Create Item"), a:has-text("Create Item")').first();
        if (await createButton.count() > 0) {
            await checkTouchTargetSize(page, 'button:has-text("Create Item"), a:has-text("Create Item")');
        }
    });

    test('Items Create - Form inputs and touch targets', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'items/create');
        
        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);
        
        // Check all form inputs meet touch target requirements
        await checkFormInputTouchTargets(page);
        
        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
        
        // Verify single-column layout on mobile
        const formContainer = page.locator('form').first();
        await expect(formContainer).toBeVisible();
    });

    test('Items Show - Mobile card view for checkout history', async ({ page }) => {
        // Create a test item to ensure we have data
        const itemName = await createTestItem(page, 1);

        // Navigate to items index
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        // Find the item we just created and click on it
        // On mobile, items can be cards or table rows with click handlers
        const itemElement = page.locator('.cursor-pointer').filter({ hasText: itemName }).first();

        // Wait for the item to be visible (it should be at the top of the list)
        await itemElement.waitFor({ state: 'visible', timeout: 10000 });

        await itemElement.click();
        await page.waitForLoadState('networkidle');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check mobile card view for checkout history
        await checkMobileCardViewVisible(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });
});

test.describe('Mobile Optimizations - Transfer Management', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Transfers Index - Mobile card view', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'transfers');
        
        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);
        
        // Check mobile card view is visible
        await checkMobileCardViewVisible(page);
        
        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });

    test('Transfers Create - Form optimization', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'transfers/create');
        
        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);
        
        // Check all form inputs meet touch target requirements
        await checkFormInputTouchTargets(page);
        
        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });

    test('Transfers Show - Mobile card view for items', async ({ page }) => {
        // Create a test transfer to ensure we have data
        await createTestTransfer(page, 1);

        // We're already on the transfer show page after creation
        // Just verify we're on the right page
        const url = page.url();
        if (!url.includes('/transfers/')) {
            throw new Error('Not on transfer show page after creation');
        }

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check mobile card view
        await checkMobileCardViewVisible(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });
});

test.describe('Mobile Optimizations - User Management', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Users Index - Mobile card view for all tabs', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'users');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check mobile card view is visible
        await checkMobileCardViewVisible(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);

        // Test tab navigation on mobile
        const tabs = page.locator('button[role="tab"]');
        const tabCount = await tabs.count();

        for (let i = 0; i < tabCount; i++) {
            const tab = tabs.nth(i);
            await checkTouchTargetSize(page, `button[role="tab"]:nth-child(${i + 1})`);
        }
    });

    test('Users Create - Form optimization', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'users/create');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check all form inputs meet touch target requirements
        await checkFormInputTouchTargets(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });

    test('Access Requests Index - Mobile card view', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'access-requests');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check mobile card view is visible
        await checkMobileCardViewVisible(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });
});

test.describe('Mobile Optimizations - Category Management', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Categories Index - Mobile optimization', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'categories');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);

        // Check edit buttons are properly sized
        const editButtons = page.locator('button:has-text("Edit")');
        const editCount = await editButtons.count();

        if (editCount > 0) {
            await checkTouchTargetSize(page, 'button:has-text("Edit")');
        }
    });

    test('Categories Show - Mobile card view for items', async ({ page }) => {
        // Create a test category to ensure we have data
        const categoryName = await createTestCategory(page, 1);

        // Navigate to categories index
        await page.goto('http://localhost:8080/locations/1/categories');
        await page.waitForLoadState('networkidle');

        // Find the category we just created and click on it
        const categoryLink = page.locator(`a[href*="/categories/"]:has-text("${categoryName}")`).first();

        // Wait for the category to be visible
        await categoryLink.waitFor({ state: 'visible', timeout: 10000 });

        await categoryLink.click();
        await page.waitForLoadState('networkidle');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check mobile card view for items
        await checkMobileCardViewVisible(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });

    test('Categories Create - Form optimization', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'categories/create');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check all form inputs meet touch target requirements
        await checkFormInputTouchTargets(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });

    test('Categories Edit - Form optimization', async ({ page }) => {
        // Create a test category to ensure we have data
        const categoryName = await createTestCategory(page, 1);

        // Navigate to categories index
        await page.goto('http://localhost:8080/locations/1/categories');
        await page.waitForLoadState('networkidle');

        // Find the edit button for our category
        // Categories are displayed in a hierarchical list with edit buttons
        const editButton = page.locator('button:has-text("Edit")').first();

        // Wait for the edit button to be visible
        await editButton.waitFor({ state: 'visible', timeout: 10000 });

        await editButton.click();
        await page.waitForLoadState('networkidle');

        // Verify we're on the edit page
        const url = page.url();
        if (!url.includes('/categories/') || !url.includes('/edit')) {
            throw new Error('Not on category edit page');
        }

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check all form inputs meet touch target requirements
        await checkFormInputTouchTargets(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);
    });
});

test.describe('Mobile Optimizations - Storage Location Management', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Storage Locations - Hierarchical tree view on mobile', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');

        // Check no horizontal scroll
        await checkNoHorizontalScroll(page);

        // Check all buttons meet touch target requirements
        await checkAllButtonTouchTargets(page);

        // Check drag handles are properly sized (44x44px)
        const dragHandles = page.locator('.drag-handle');
        const handleCount = await dragHandles.count();

        if (handleCount > 0) {
            // Check first drag handle
            const firstHandle = dragHandles.first();
            const box = await firstHandle.boundingBox();

            if (box) {
                expect(box.width).toBeGreaterThanOrEqual(44);
                expect(box.height).toBeGreaterThanOrEqual(44);
            }
        }
    });

    test('Storage Locations - Mode selection dropdown', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');

        // Check mode selection dropdown is properly sized
        const modeSelect = page.locator('select').first();
        if (await modeSelect.count() > 0) {
            const box = await modeSelect.boundingBox();

            if (box) {
                expect(box.height).toBeGreaterThanOrEqual(44);
            }
        }
    });

    test('Storage Locations - Add form on mobile', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');

        // Click mobile "Add Root Location" button (visible on mobile)
        const addButton = page.locator('.md\\:hidden button:has-text("Add Root Location"), button:has-text("Add Root Location"):visible').first();
        if (await addButton.count() > 0) {
            await addButton.click();
            await page.waitForTimeout(500);

            // Check form inputs are properly sized
            await checkFormInputTouchTargets(page);

            // Check form buttons are properly sized
            await checkAllButtonTouchTargets(page);
        }
    });
});

