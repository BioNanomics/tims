import { defineConfig, devices } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { parseEnv } from 'node:util';

/**
 * Playwright E2E test configuration for TIMS.
 *
 * Local: expects Laravel Sail (Docker) + Vite dev server to be running.
 *   Start them with: ./vendor/bin/sail up -d && npm run dev
 *   The base URL comes from the same settings Sail uses (see localBaseURL()).
 *
 * CI: the webServer block starts `php artisan serve` automatically on :8000
 *     (no Docker in CI — PHP is installed natively).
 */
const isCI = !!process.env.CI;

/** Read the project's .env without touching process.env (so child processes are unaffected). */
function readDotEnv(): Record<string, string> {
    try {
        return parseEnv(readFileSync(new URL('./.env', import.meta.url), 'utf8')) as Record<string, string>;
    } catch {
        return {};
    }
}

/**
 * Where Sail serves the app locally: APP_URL, on the host port Sail publishes
 * (APP_PORT, default 80, see compose.yaml). Shell variables win over .env,
 * matching how Sail/Docker Compose resolve them. An explicit port in APP_URL wins.
 */
function localBaseURL(): string {
    const dotEnv = readDotEnv();
    const appUrl = process.env.APP_URL ?? dotEnv.APP_URL ?? 'http://localhost';
    const appPort = process.env.APP_PORT ?? dotEnv.APP_PORT;

    const url = new URL(appUrl);
    if (!url.port && appPort && appPort !== '80') {
        url.port = appPort;
    }
    return url.origin;
}

export default defineConfig({
    testDir: './e2e',
    globalSetup: './e2e/global.setup.ts',
    globalTeardown: './e2e/global.teardown.ts',
    fullyParallel: true,
    forbidOnly: isCI,
    retries: isCI ? 2 : 0,
    workers: isCI ? 1 : undefined,
    reporter: isCI ? 'github' : 'html',
    timeout: 30_000,

    use: {
        baseURL: isCI ? (process.env.APP_URL ?? 'http://localhost:8000') : localBaseURL(),
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },

    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
    ],

    /*
     * In CI, start the servers automatically.
     * Assets are pre-built (npm run build) so only the Laravel server is needed.
     * Locally, start them yourself:
     *   ./vendor/bin/sail up -d   (Laravel on :80)
     *   npm run dev               (Vite on :5174)
     */
    ...(isCI
        ? {
              webServer: {
                  command: 'php artisan serve --port=8000',
                  url: 'http://localhost:8000',
                  reuseExistingServer: false,
                  timeout: 120_000,
                  stdout: 'pipe',
                  stderr: 'pipe',
              },
          }
        : {}),
});
