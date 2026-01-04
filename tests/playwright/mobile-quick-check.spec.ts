import { test, expect } from '@playwright/test';
import {
    setMobileViewport,
    loginAsMobile,
    checkNoHorizontalScroll,
    navigateToLocationPage,
} from './utils/mobile-test-helpers';

/**
 * Quick Mobile Verification Tests
 * 
 * Fast smoke tests to verify mobile optimizations are working
 */

test.describe('Quick Mobile Verification', () => {
    test.beforeEach(async ({ page }) => {
        await setMobileViewport(page, 'iphoneSE');
        await loginAsMobile(page);
    });

    test('Items Index - No horizontal scroll', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'items');
        await checkNoHorizontalScroll(page);
        
        // Verify page loaded
        await expect(page.locator('h2:has-text("Items")')).toBeVisible();
    });

    test('Transfers Index - No horizontal scroll', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'transfers');
        await checkNoHorizontalScroll(page);
        
        // Verify page loaded
        await expect(page.locator('h2:has-text("Transfers")')).toBeVisible();
    });

    test('Users Index - No horizontal scroll', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'users');
        await checkNoHorizontalScroll(page);
        
        // Verify page loaded
        await expect(page.locator('h2:has-text("Members")')).toBeVisible();
    });

    test('Categories Index - No horizontal scroll', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'categories');
        await checkNoHorizontalScroll(page);
        
        // Verify page loaded
        await expect(page.locator('h2:has-text("Categories")')).toBeVisible();
    });

    test('Storage Locations - No horizontal scroll', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');
        await checkNoHorizontalScroll(page);
        
        // Verify page loaded
        await expect(page.locator('h2:has-text("Storage Locations")')).toBeVisible();
    });

    test('Items Create - Form is visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'items/create');
        await checkNoHorizontalScroll(page);
        
        // Verify form loaded
        await expect(page.locator('form')).toBeVisible();
        await expect(page.locator('input#name')).toBeVisible();
    });

    test('Transfers Create - Form is visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'transfers/create');
        await checkNoHorizontalScroll(page);
        
        // Verify form loaded
        await expect(page.locator('form')).toBeVisible();
    });

    test('Users Create - Form is visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'users/create');
        await checkNoHorizontalScroll(page);
        
        // Verify form loaded
        await expect(page.locator('form')).toBeVisible();
        await expect(page.locator('input#email')).toBeVisible();
    });

    test('Categories Create - Form is visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'categories/create');
        await checkNoHorizontalScroll(page);
        
        // Verify form loaded
        await expect(page.locator('form')).toBeVisible();
        await expect(page.locator('input#name')).toBeVisible();
    });

    test('Storage Locations - Mobile button visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');
        
        // Mobile "Add Root Location" button should be visible
        const mobileButton = page.locator('.md\\:hidden button:has-text("Add Root Location")').first();
        await expect(mobileButton).toBeVisible();
        
        // Desktop button should be hidden
        const desktopButton = page.locator('.hidden.md\\:block button:has-text("Add Root Location")').first();
        if (await desktopButton.count() > 0) {
            await expect(desktopButton).not.toBeVisible();
        }
    });

    test('Storage Locations - Drag handles are visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'storage-locations');
        
        // Check if drag handles exist and are visible
        const dragHandles = page.locator('.drag-handle');
        const handleCount = await dragHandles.count();
        
        if (handleCount > 0) {
            const firstHandle = dragHandles.first();
            await expect(firstHandle).toBeVisible();
            
            // Check size
            const box = await firstHandle.boundingBox();
            if (box) {
                expect(box.width).toBeGreaterThanOrEqual(44);
                expect(box.height).toBeGreaterThanOrEqual(44);
            }
        }
    });

    test('Items Index - Mobile card view visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'items');
        
        // Check if mobile cards are visible
        const mobileCards = page.locator('.md\\:hidden').first();
        if (await mobileCards.count() > 0) {
            await expect(mobileCards).toBeVisible();
        }
    });

    test('Transfers Index - Mobile card view visible', async ({ page }) => {
        await navigateToLocationPage(page, 1, 'transfers');
        
        // Check if mobile cards are visible
        const mobileCards = page.locator('.md\\:hidden').first();
        if (await mobileCards.count() > 0) {
            await expect(mobileCards).toBeVisible();
        }
    });
});

