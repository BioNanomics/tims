import { type FullConfig } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { TEST_USER } from './fixtures/auth';

/** Project root directory (one level above e2e/) */
const PROJECT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');

/**
 * Resolves the correct PHP/artisan runner:
 * - CI: bare `php artisan` (PHP installed natively)
 * - Local: `./vendor/bin/sail artisan` (PHP runs in Docker)
 */
function artisan(cmd: string): string {
    if (process.env.CI) {
        return `php artisan ${cmd}`;
    }
    return `./vendor/bin/sail artisan ${cmd}`;
}

/** Run a command in the project root, inheriting stdio for visibility. */
function run(cmd: string): void {
    console.log(`[e2e]  $ ${cmd}`);
    execSync(cmd, { stdio: 'inherit', cwd: PROJECT_ROOT });
}

/**
 * Global setup — runs once before all tests.
 *
 * Resets the database and seeds a dedicated e2e test user so we have
 * a known account to authenticate against.
 *
 * IMPORTANT: Do NOT pass APP_ENV=testing locally — the web app and the
 * setup commands must use the same database. In CI the env is already
 * consistent since there's only one DB.
 */
export default async function globalSetup(_config: FullConfig) {
    console.log('[e2e] Resetting database and seeding test user…');

    // Reset database and run seeders
    run(artisan('migrate:fresh --force --seed'));

    // Create the dedicated e2e test user
    run(
        artisan(
            `tinker --execute="\\App\\Models\\User::create(['name'=>'${TEST_USER.name}','email'=>'${TEST_USER.email}','password'=>bcrypt('${TEST_USER.password}')]);"`,
        ),
    );

    // Mark email as verified (separate command to avoid quoting issues)
    run(
        artisan(
            `tinker --execute="\\App\\Models\\User::where('email','${TEST_USER.email}')->update(['email_verified_at'=>now()]);"`,
        ),
    );

    console.log('[e2e] Test user seeded successfully.');
}
