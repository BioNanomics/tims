import { test, expect, Page } from '@playwright/test';
import {
    setMobileViewport,
    loginAsMobile,
    navigateToLocationPage,
    checkTouchTargetSize
} from './utils/mobile-test-helpers';

/**
 * Component Mobile Optimization Tests
 *
 * Tests for the 5 core components optimized for mobile:
 * 1. CustomFieldBuilder.vue
 * 2. CategoryTreeSelect.vue
 * 3. UrlPatternBuilder.vue
 * 4. Dropdown.vue
 * 5. Modal.vue
 *
 * Note: These tests create their own test data to ensure reliability
 */

// Helper to check element touch target size
async function checkElementTouchTarget(element: any, minSize = 44) {
    const box = await element.boundingBox();
    if (box) {
        expect(box.height).toBeGreaterThanOrEqual(minSize);
        expect(box.width).toBeGreaterThanOrEqual(minSize);
    }
}

// Helper to create a global vendor for testing UrlPatternBuilder
async function createGlobalVendor(page: Page): Promise<string> {
    const uniqueName = `Test Global Vendor ${Date.now()}`;

    // Navigate to vendor create page (as system admin)
    await page.goto('http://localhost:8080/vendors/create');
    await page.waitForLoadState('networkidle');

    // Fill vendor details
    await page.fill('#name', uniqueName);
    await page.fill('#website', 'https://testvendor.com');

    // Ensure is_global is checked
    const isGlobalCheckbox = page.locator('#is_global');
    if (!await isGlobalCheckbox.isChecked()) {
        await isGlobalCheckbox.check();
    }

    // Submit the form
    await page.click('button:has-text("Create Vendor")');
    await page.waitForLoadState('networkidle');

    // Verify creation was successful
    const url = page.url();
    if (!url.includes('/vendors/')) {
        throw new Error(`Failed to create global vendor: ${uniqueName}`);
    }

    return uniqueName;
}

test.describe('Component Mobile Optimizations', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page);
        await loginAsMobile(page);
    });

    test.describe('CustomFieldBuilder Component', () => {
        test('Mobile reordering buttons visible and touch-friendly', async ({ page }) => {
            // Navigate to category create page (uses CustomFieldBuilder)
            await navigateToLocationPage(page, 1, 'categories/create');

            // Add a custom field
            const addFieldButton = page.locator('button:has-text("Add Custom Field")').first();
            await expect(addFieldButton).toBeVisible();
            await checkElementTouchTarget(addFieldButton);

            await addFieldButton.click();
            await page.waitForTimeout(300);

            // Add another field to enable reordering
            await addFieldButton.click();
            await page.waitForTimeout(300);

            // Check mobile up/down buttons are visible
            const upButtons = page.locator('button[aria-label*="Move field"][aria-label*="up"]');
            const downButtons = page.locator('button[aria-label*="Move field"][aria-label*="down"]');

            await expect(upButtons.first()).toBeVisible();
            await expect(downButtons.first()).toBeVisible();

            // Check drag handle is hidden on mobile
            const dragHandle = page.locator('.hidden.md\\:flex').first();
            if (await dragHandle.count() > 0) {
                await expect(dragHandle).not.toBeVisible();
            }
        });

        test('All form inputs have proper touch targets', async ({ page }) => {
            await navigateToLocationPage(page, 1, 'categories/create');

            const addFieldButton = page.locator('button:has-text("Add Custom Field")').first();
            await addFieldButton.click();
            await page.waitForTimeout(300);

            // Check field name input
            const fieldNameInput = page.locator('input[placeholder*="Serial Number"]').first();
            await checkElementTouchTarget(fieldNameInput);

            // Check field type select
            const fieldTypeSelect = page.locator('select').first();
            await checkElementTouchTarget(fieldTypeSelect);

            // Check remove button
            const removeButton = page.locator('button:has-text("Remove")').first();
            await checkElementTouchTarget(removeButton);
        });
    });

    test.describe('CategoryTreeSelect Component', () => {
        test('Tree nodes have proper touch targets on mobile', async ({ page }) => {
            // Navigate to items create page (uses CategoryTreeSelect)
            await navigateToLocationPage(page, 1, 'items/create');

            // Check expand buttons
            const expandButtons = page.locator('button[aria-label*="Expand"], button[aria-label*="Collapse"]');
            const expandCount = await expandButtons.count();

            if (expandCount > 0) {
                const firstExpand = expandButtons.first();
                await checkElementTouchTarget(firstExpand);
            }

            // Check checkboxes are larger on mobile
            const checkboxes = page.locator('input[type="checkbox"]');
            const firstCheckbox = checkboxes.first();
            const box = await firstCheckbox.boundingBox();

            if (box) {
                // On mobile, checkboxes should be 20x20 (h-5 w-5)
                expect(box.width).toBeGreaterThanOrEqual(18);
                expect(box.height).toBeGreaterThanOrEqual(18);
            }
        });

        test('Selected category tags have touch-friendly remove buttons', async ({ page }) => {
            await navigateToLocationPage(page, 1, 'items/create');

            // Select a category
            const firstCheckbox = page.locator('input[type="checkbox"]').first();
            await firstCheckbox.click();
            await page.waitForTimeout(300);

            // Check remove button in tag
            const removeButton = page.locator('button[aria-label*="Remove"]').first();
            if (await removeButton.count() > 0) {
                const box = await removeButton.boundingBox();
                if (box) {
                    // Allow 0.5px tolerance for browser rounding differences
                    expect(box.height).toBeGreaterThanOrEqual(23.5);
                    expect(box.width).toBeGreaterThanOrEqual(23.5);
                }
            }
        });
    });

    test.describe('UrlPatternBuilder Component', () => {
        test('All inputs have proper touch targets', async ({ page }) => {
            // This component is only visible to system admins editing global vendors
            // The beforeEach already logs in as admin, so we can skip that

            // Create a global vendor
            const vendorName = await createGlobalVendor(page);

            // We're now on the vendor show page, navigate to edit
            const currentUrl = page.url();
            const editUrl = currentUrl + '/edit';
            await page.goto(editUrl);
            await page.waitForLoadState('networkidle');

            // Set mobile viewport to test touch targets
            await setMobileViewport(page, 'iphoneSE');

            // Verify UrlPatternBuilder is visible (only for system admins on global vendors)
            const patternInput = page.locator('input[placeholder*="products"]');
            await expect(patternInput).toBeVisible();

            // Check pattern input touch target
            await checkTouchTargetSize(page, 'input[placeholder*="products"]');

            // Check test URL input touch target
            const testUrlInput = page.locator('input[placeholder*="Paste a product URL"]');
            if (await testUrlInput.count() > 0) {
                await checkTouchTargetSize(page, 'input[placeholder*="Paste a product URL"]');
            }

            // Check template dropdown touch target
            const templateSelect = page.locator('select').first();
            if (await templateSelect.count() > 0) {
                const box = await templateSelect.boundingBox();
                if (box) {
                    expect(box.height).toBeGreaterThanOrEqual(44);
                }
            }
        });
    });

    test.describe('Dropdown Component', () => {
        test('Dropdown items have proper touch targets', async ({ page }) => {
            await page.goto('http://localhost:8080/dashboard');
            await page.waitForLoadState('networkidle');

            // Open user dropdown
            const userButton = page.locator('button').filter({ hasText: /@/ }).first();
            if (await userButton.count() > 0) {
                await userButton.click();
                await page.waitForTimeout(300);

                // Check dropdown links
                const dropdownLinks = page.locator('a[href*="profile"]');
                const linkCount = await dropdownLinks.count();

                for (let i = 0; i < linkCount; i++) {
                    const link = dropdownLinks.nth(i);
                    if (await link.isVisible()) {
                        await checkElementTouchTarget(link);
                    }
                }
            }
        });

        test('Dropdown does not overflow viewport on mobile', async ({ page }) => {
            await page.goto('http://localhost:8080/dashboard');
            await page.waitForLoadState('networkidle');

            // Open user dropdown
            const userButton = page.locator('button').filter({ hasText: /@/ }).first();
            if (await userButton.count() > 0) {
                await userButton.click();
                await page.waitForTimeout(300);

                // Check dropdown menu
                const dropdown = page.locator('.rounded-md.ring-1').first();
                if (await dropdown.isVisible()) {
                    const box = await dropdown.boundingBox();
                    const viewport = page.viewportSize();

                    if (box && viewport) {
                        // Dropdown should not extend beyond viewport
                        expect(box.x + box.width).toBeLessThanOrEqual(viewport.width);
                        expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
                    }
                }
            }
        });
    });

    test.describe('Modal Component', () => {
        test('Modal displays correctly on mobile viewport', async ({ page }) => {
            // Navigate to a page with a modal (e.g., delete confirmation)
            await page.goto('http://localhost:8080/profile');
            await page.waitForLoadState('networkidle');

            // Open delete account modal
            const deleteButton = page.locator('button:has-text("Delete Account")').first();
            if (await deleteButton.count() > 0) {
                await deleteButton.click();
                await page.waitForTimeout(300);

                // Check modal is visible
                const modal = page.locator('dialog[open]').first();
                await expect(modal).toBeVisible();

                // Check modal doesn't overflow viewport
                const modalContent = page.locator('.rounded-t-2xl').first();
                const box = await modalContent.boundingBox();
                const viewport = page.viewportSize();

                if (box && viewport) {
                    expect(box.width).toBeLessThanOrEqual(viewport.width);
                    expect(box.height).toBeLessThanOrEqual(viewport.height);
                }
            }
        });

        test('Modal buttons have proper touch targets', async ({ page }) => {
            await page.goto('http://localhost:8080/profile');
            await page.waitForLoadState('networkidle');

            const deleteButton = page.locator('button:has-text("Delete Account")').first();
            if (await deleteButton.count() > 0) {
                await deleteButton.click();
                await page.waitForTimeout(300);

                // Check modal buttons
                const modalButtons = page.locator('dialog[open] button');
                const buttonCount = await modalButtons.count();

                for (let i = 0; i < buttonCount; i++) {
                    const button = modalButtons.nth(i);
                    if (await button.isVisible()) {
                        await checkElementTouchTarget(button);
                    }
                }
            }
        });

        test('Modal slides up from bottom on mobile', async ({ page }) => {
            await page.goto('http://localhost:8080/profile');
            await page.waitForLoadState('networkidle');

            const deleteButton = page.locator('button:has-text("Delete Account")').first();
            if (await deleteButton.count() > 0) {
                await deleteButton.click();
                await page.waitForTimeout(500);

                // Check modal has rounded top corners (mobile bottom sheet style)
                const modalContent = page.locator('.rounded-t-2xl').first();
                await expect(modalContent).toBeVisible();
            }
        });
    });
});

