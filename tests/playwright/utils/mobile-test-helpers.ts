import { Page, expect } from '@playwright/test';

/**
 * Mobile viewport configurations for testing
 */
export const MOBILE_VIEWPORTS = {
    // iPhone SE (smallest common mobile device)
    iphoneSE: {
        width: 375,
        height: 667,
        deviceScaleFactor: 2,
        isMobile: true,
        hasTouch: true,
    },
    // iPhone 12/13/14 Pro
    iphonePro: {
        width: 390,
        height: 844,
        deviceScaleFactor: 3,
        isMobile: true,
        hasTouch: true,
    },
    // Samsung Galaxy S21
    galaxyS21: {
        width: 360,
        height: 800,
        deviceScaleFactor: 3,
        isMobile: true,
        hasTouch: true,
    },
    // iPad Mini
    ipadMini: {
        width: 768,
        height: 1024,
        deviceScaleFactor: 2,
        isMobile: true,
        hasTouch: true,
    },
};

/**
 * Helper to set mobile viewport
 */
export async function setMobileViewport(page: Page, device: keyof typeof MOBILE_VIEWPORTS = 'iphoneSE') {
    await page.setViewportSize({
        width: MOBILE_VIEWPORTS[device].width,
        height: MOBILE_VIEWPORTS[device].height,
    });
}

/**
 * Login helper for mobile tests
 */
export async function loginAsMobile(page: Page, email: string = 'admin@tims.local', password: string = 'password') {
    await page.goto('http://localhost:8080/login');
    await page.waitForLoadState('networkidle');
    await page.fill('#email', email);
    await page.fill('#password', password);
    await page.click('button:has-text("Log in")');
    await page.waitForURL('**/dashboard');
    await page.waitForLoadState('networkidle');
}

/**
 * Check if element meets minimum touch target size (44x44px)
 */
export async function checkTouchTargetSize(page: Page, selector: string, minSize: number = 44) {
    const element = page.locator(selector).first();
    const box = await element.boundingBox();
    
    if (!box) {
        throw new Error(`Element ${selector} not found or not visible`);
    }
    
    expect(box.width).toBeGreaterThanOrEqual(minSize);
    expect(box.height).toBeGreaterThanOrEqual(minSize);
}

/**
 * Check if page has horizontal scroll (should not on mobile)
 */
export async function checkNoHorizontalScroll(page: Page) {
    const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
    const clientWidth = await page.evaluate(() => document.documentElement.clientWidth);
    
    expect(scrollWidth).toBeLessThanOrEqual(clientWidth + 1); // Allow 1px tolerance
}

/**
 * Check if mobile card view is visible and desktop table is hidden
 */
export async function checkMobileCardViewVisible(page: Page) {
    // Desktop table should be hidden
    const desktopTable = page.locator('table.hidden.md\\:block, div.hidden.md\\:block').first();
    if (await desktopTable.count() > 0) {
        await expect(desktopTable).not.toBeVisible();
    }
    
    // Mobile card view should be visible
    const mobileCards = page.locator('.md\\:hidden').first();
    if (await mobileCards.count() > 0) {
        await expect(mobileCards).toBeVisible();
    }
}

/**
 * Simulate touch tap on element
 */
export async function touchTap(page: Page, selector: string) {
    const element = page.locator(selector).first();
    await element.tap();
}

/**
 * Check if all buttons on page meet touch target requirements
 * Note: We check primary action buttons (not navigation/tab buttons)
 */
export async function checkAllButtonTouchTargets(page: Page) {
    // Check primary action buttons (Create, Save, Submit, etc.)
    const actionButtons = await page.locator('button:has-text("Create"), button:has-text("Save"), button:has-text("Submit"), button:has-text("Add"), button:has-text("Delete"), button:has-text("Cancel"), button[type="submit"]').all();

    for (const button of actionButtons) {
        const box = await button.boundingBox();
        if (box && await button.isVisible()) {
            expect(box.height).toBeGreaterThanOrEqual(44);
        }
    }
}

/**
 * Check if form inputs meet touch target requirements
 * Allow 2px tolerance for border/padding differences
 */
export async function checkFormInputTouchTargets(page: Page) {
    const inputs = await page.locator('input[type="text"], input[type="email"], input[type="number"], select, textarea').all();

    for (const input of inputs) {
        const box = await input.boundingBox();
        if (box && await input.isVisible()) {
            // Allow 42px minimum (44px with 2px tolerance for borders)
            expect(box.height).toBeGreaterThanOrEqual(42);
        }
    }
}

/**
 * Navigate to location-specific page on mobile
 */
export async function navigateToLocationPage(page: Page, locationId: number, path: string) {
    await page.goto(`http://localhost:8080/locations/${locationId}/${path}`);
    await page.waitForLoadState('networkidle');
}

/**
 * Wait for mobile menu to be visible
 */
export async function waitForMobileMenu(page: Page) {
    const mobileMenuButton = page.locator('button[aria-label="Open menu"], button:has-text("Menu")').first();
    await expect(mobileMenuButton).toBeVisible();
}

