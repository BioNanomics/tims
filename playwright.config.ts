import { defineConfig, devices } from '@playwright/test';

/**
 * Playwright E2E test configuration for TIMS.
 *
 * Local: expects Laravel Sail (Docker) + Vite dev server to be running.
 *   Start them with: ./vendor/bin/sail up -d && npm run dev
 *
 * CI: the webServer block starts `php artisan serve` + Vite automatically
 *     (no Docker in CI — PHP is installed natively).
 */
const isCI = !!process.env.CI;

export default defineConfig({
    testDir: './e2e',
    fullyParallel: true,
    forbidOnly: isCI,
    retries: isCI ? 2 : 0,
    workers: isCI ? 1 : undefined,
    reporter: isCI ? 'github' : 'html',
    timeout: 30_000,

    use: {
        baseURL: process.env.APP_URL ?? (isCI ? 'http://localhost:8000' : 'http://localhost:8080'),
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },

    projects: [
        /* ---------- setup / teardown ---------- */
        {
            name: 'setup',
            testMatch: /global\.setup\.ts/,
            teardown: 'teardown',
        },
        {
            name: 'teardown',
            testMatch: /global\.teardown\.ts/,
        },

        /* ---------- browser matrix ---------- */
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
            dependencies: ['setup'],
        },
    ],

    /*
     * In CI, start the servers automatically.
     * Locally, start them yourself:
     *   ./vendor/bin/sail up -d   (Laravel on :80)
     *   npm run dev               (Vite on :5174)
     */
    ...(isCI
        ? {
              webServer: [
                  {
                      command: 'php artisan serve --port=8000',
                      url: 'http://localhost:8000',
                      reuseExistingServer: false,
                      timeout: 60_000,
                  },
                  {
                      command: 'npm run dev',
                      url: 'http://localhost:5174',
                      reuseExistingServer: false,
                      timeout: 60_000,
                  },
              ],
          }
        : {}),
});
