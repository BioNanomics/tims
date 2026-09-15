import { test, expect, TEST_USER } from './fixtures/auth';

/** Whether <html> currently has the `dark` class applied. */
async function isDark(page: import('@playwright/test').Page): Promise<boolean> {
    return page.evaluate(() => document.documentElement.classList.contains('dark'));
}

test.describe('Theme toggle', () => {
    test.describe('Guest (login page)', () => {
        test('switching to Dark applies immediately and survives a reload with no flash', async ({ page }) => {
            await page.goto('/login');
            expect(await isDark(page)).toBe(false);

            await page.getByRole('radio', { name: 'Dark' }).click();
            expect(await isDark(page)).toBe(true);

            // Reload: the inline bootstrap script in app.blade.php should
            // apply the class before first paint, from localStorage.
            await page.reload();
            expect(await isDark(page)).toBe(true);

            // No flash: the class is present by the time the DOM is
            // interactive, not added later by a Vue mount.
            await page.waitForLoadState('domcontentloaded');
            expect(await isDark(page)).toBe(true);
        });

        test('switching back to Light removes the class and persists', async ({ page }) => {
            await page.goto('/login');
            await page.getByRole('radio', { name: 'Dark' }).click();
            expect(await isDark(page)).toBe(true);

            await page.getByRole('radio', { name: 'Light' }).click();
            expect(await isDark(page)).toBe(false);

            await page.reload();
            expect(await isDark(page)).toBe(false);
        });

        test('System mode follows the emulated OS color scheme', async ({ page }) => {
            await page.emulateMedia({ colorScheme: 'dark' });
            await page.goto('/login');

            await page.getByRole('radio', { name: 'System' }).click();
            expect(await isDark(page)).toBe(true);

            await page.emulateMedia({ colorScheme: 'light' });
            await expect.poll(() => isDark(page)).toBe(false);
        });
    });

    test.describe('Logged in', () => {
        // Both tests here toggle the theme on the same shared, pre-verified
        // fixture account (registering + verifying a throwaway user per
        // test would need DB access, same as global.setup.ts). Run them
        // serially so they don't race on that account's saved theme under
        // fullyParallel.
        test.describe.configure({ mode: 'serial' });

        test('toggling the account dropdown saves the preference to the server', async ({ authenticatedPage: page }) => {
            await page.getByRole('button', { name: new RegExp(TEST_USER.name, 'i') }).click();
            await page.getByRole('radio', { name: 'Dark' }).click();
            expect(await isDark(page)).toBe(true);

            // Persists across a normal reload of the same session.
            await page.reload();
            expect(await isDark(page)).toBe(true);
        });

        test('a fresh browser (new device, no local storage) adopts the saved theme on login, without a reload', async ({
            authenticatedPage: page,
            browser,
        }) => {
            await page.getByRole('button', { name: new RegExp(TEST_USER.name, 'i') }).click();
            await page.getByRole('radio', { name: 'Dark' }).click();
            await expect.poll(() => isDark(page)).toBe(true);
            await page.waitForTimeout(300); // let the PATCH land

            // A brand-new browser context has no cookies and no
            // localStorage — this is the "new device" case.
            const freshContext = await browser.newContext();
            const freshPage = await freshContext.newPage();

            await freshPage.goto('/login');
            expect(await isDark(freshPage)).toBe(false); // no pref yet, no OS emulation

            await freshPage.getByLabel('Email').fill(TEST_USER.email);
            await freshPage.getByLabel('Password').fill(TEST_USER.password);
            // Breeze/Inertia login is an SPA visit (no full page reload), so
            // this specifically exercises syncThemeFromServerOnFirstVisit
            // rather than the blade bootstrap script.
            await freshPage.getByRole('button', { name: /log in/i }).click();
            await freshPage.waitForURL('**/dashboard');

            await expect.poll(() => isDark(freshPage)).toBe(true);

            await freshContext.close();

            // Reset for other tests/runs that assume a light default.
            await page.getByRole('button', { name: new RegExp(TEST_USER.name, 'i') }).click();
            await page.getByRole('radio', { name: 'Light' }).click();
            await page.waitForTimeout(300);
        });
    });
});
