import { test, expect } from '@playwright/test';
import {
    setMobileViewport,
    loginAsMobile,
    checkNoHorizontalScroll,
    navigateToLocationPage,
    MOBILE_VIEWPORTS,
} from './utils/mobile-test-helpers';

/**
 * Mobile Viewport Tests
 * 
 * Tests all optimized pages across different mobile viewport sizes:
 * - iPhone SE (375px) - Smallest common mobile device
 * - iPhone Pro (390px) - Modern iPhone
 * - Galaxy S21 (360px) - Android device
 * - iPad Mini (768px) - Tablet breakpoint
 */

const OPTIMIZED_PAGES = [
    { path: 'items', name: 'Items Index' },
    { path: 'items/create', name: 'Items Create' },
    { path: 'transfers', name: 'Transfers Index' },
    { path: 'transfers/create', name: 'Transfers Create' },
    { path: 'users', name: 'Users Index' },
    { path: 'users/create', name: 'Users Create' },
    { path: 'access-requests', name: 'Access Requests' },
    { path: 'categories', name: 'Categories Index' },
    { path: 'categories/create', name: 'Categories Create' },
    { path: 'storage-locations', name: 'Storage Locations' },
];

test.describe('Mobile Viewport Tests - iPhone SE (375px)', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    for (const pageInfo of OPTIMIZED_PAGES) {
        test(`${pageInfo.name} - No horizontal scroll on iPhone SE`, async ({ page }) => {
            await navigateToLocationPage(page, 1, pageInfo.path);
            await checkNoHorizontalScroll(page);
        });
    }
});

test.describe('Mobile Viewport Tests - iPhone Pro (390px)', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphonePro');
        await loginAsMobile(page);
    });

    for (const pageInfo of OPTIMIZED_PAGES) {
        test(`${pageInfo.name} - No horizontal scroll on iPhone Pro`, async ({ page }) => {
            await navigateToLocationPage(page, 1, pageInfo.path);
            await checkNoHorizontalScroll(page);
        });
    }
});

test.describe('Mobile Viewport Tests - Galaxy S21 (360px)', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'galaxyS21');
        await loginAsMobile(page);
    });

    for (const pageInfo of OPTIMIZED_PAGES) {
        test(`${pageInfo.name} - No horizontal scroll on Galaxy S21`, async ({ page }) => {
            await navigateToLocationPage(page, 1, pageInfo.path);
            await checkNoHorizontalScroll(page);
        });
    }
});

test.describe('Mobile Viewport Tests - iPad Mini (768px)', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'ipadMini');
        await loginAsMobile(page);
    });

    for (const pageInfo of OPTIMIZED_PAGES) {
        test(`${pageInfo.name} - No horizontal scroll on iPad Mini`, async ({ page }) => {
            await navigateToLocationPage(page, 1, pageInfo.path);
            await checkNoHorizontalScroll(page);
        });
    }
});

test.describe('Responsive Breakpoint Tests', () => {
    test('Items Index - Desktop table visible at 768px+', async ({ page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await loginAsMobile(page);
        await navigateToLocationPage(page, 1, 'items');
        
        // At 768px (md breakpoint), desktop table should start showing
        const desktopTable = page.locator('table.hidden.md\\:block').first();
        if (await desktopTable.count() > 0) {
            await expect(desktopTable).toBeVisible();
        }
    });

    test('Items Index - Mobile cards hidden at 768px+', async ({ page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await loginAsMobile(page);
        await navigateToLocationPage(page, 1, 'items');
        
        // At 768px (md breakpoint), mobile cards should be hidden
        const mobileCards = page.locator('.md\\:hidden').first();
        if (await mobileCards.count() > 0) {
            await expect(mobileCards).not.toBeVisible();
        }
    });

    test('Storage Locations - Desktop button visible at 768px+', async ({ page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await loginAsMobile(page);
        await navigateToLocationPage(page, 1, 'storage-locations');
        
        // Desktop "Add Root Location" button should be visible
        const desktopButton = page.locator('button:has-text("Add Root Location").hidden.md\\:block').first();
        if (await desktopButton.count() > 0) {
            await expect(desktopButton).toBeVisible();
        }
    });

    test('Storage Locations - Mobile button hidden at 768px+', async ({ page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await loginAsMobile(page);
        await navigateToLocationPage(page, 1, 'storage-locations');
        
        // Mobile "Add Root Location" button should be hidden
        const mobileButton = page.locator('.md\\:hidden button:has-text("Add Root Location")').first();
        if (await mobileButton.count() > 0) {
            await expect(mobileButton).not.toBeVisible();
        }
    });
});

test.describe('Touch Target Validation Across Viewports', () => {
    const viewports = ['iphoneSE', 'iphonePro', 'galaxyS21'] as const;

    for (const viewport of viewports) {
        test(`All buttons meet 44px height on ${viewport}`, async ({ page }) => {
            await setMobileViewport(page, viewport);
            await loginAsMobile(page);
            await navigateToLocationPage(page, 1, 'items');
            
            const buttons = await page.locator('button, a[role="button"]').all();
            
            for (const button of buttons) {
                const box = await button.boundingBox();
                if (box && await button.isVisible()) {
                    expect(box.height).toBeGreaterThanOrEqual(44);
                }
            }
        });
    }
});

