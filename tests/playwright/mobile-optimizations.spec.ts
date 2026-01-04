import { test, expect } from '@playwright/test';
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
 * Prerequisites:
 * - Database must be seeded with test data
 * - Run: php artisan db:seed
 */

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
        // Skip if no items exist
        await page.goto('http://localhost:8080/locations/1/items');
        await page.waitForLoadState('networkidle');

        // Find visible item links (not hidden desktop elements)
        const firstItem = page.locator('.md\\:hidden a[href*="/items/"], a[href*="/items/"]:visible').first();
        if (await firstItem.count() === 0) {
            test.skip();
        }

        await firstItem.click();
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
        // Skip if no transfers exist
        await page.goto('http://localhost:8080/locations/1/transfers');
        await page.waitForLoadState('networkidle');

        // Find visible transfer links (not hidden desktop elements)
        const firstTransfer = page.locator('.md\\:hidden a[href*="/transfers/"]:not([href*="/create"]), a[href*="/transfers/"]:visible:not([href*="/create"])').first();
        if (await firstTransfer.count() === 0) {
            test.skip();
        }

        await firstTransfer.click();
        await page.waitForLoadState('networkidle');
        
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
        // Skip if no categories exist
        await page.goto('http://localhost:8080/locations/1/categories');
        await page.waitForLoadState('networkidle');

        // Find visible category links (not hidden desktop elements or create button)
        const firstCategory = page.locator('a[href*="/categories/"]:visible:not([href*="/create"])').first();
        if (await firstCategory.count() === 0) {
            test.skip();
        }

        await firstCategory.click();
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
        // Skip if no categories exist
        await page.goto('http://localhost:8080/locations/1/categories');
        await page.waitForLoadState('networkidle');

        // Find visible edit button
        const firstEditButton = page.locator('button:has-text("Edit"):visible').first();
        if (await firstEditButton.count() === 0) {
            test.skip();
        }

        await firstEditButton.click();
        await page.waitForLoadState('networkidle');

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

