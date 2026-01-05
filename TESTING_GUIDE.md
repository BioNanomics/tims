# TIMS Testing Guide

This guide provides comprehensive information about testing the TIMS application. For quick reference, see the Testing section in [README.md](README.md).

## Table of Contents

- [Overview](#overview)
- [Backend Testing (PHPUnit)](#backend-testing-phpunit)
- [Frontend Testing (Vitest)](#frontend-testing-vitest)
- [End-to-End Testing (Playwright)](#end-to-end-testing-playwright)
- [Test Data and Seeding](#test-data-and-seeding)
- [Continuous Integration](#continuous-integration)
- [Best Practices](#best-practices)

## Overview

TIMS uses a comprehensive testing strategy with three complementary frameworks:

| Framework | Purpose | Test Location | Run Command |
|-----------|---------|---------------|-------------|
| **PHPUnit** | Backend unit & integration tests | `tests/Unit/`, `tests/Feature/` | `./vendor/bin/sail test` |
| **Vitest** | Frontend component tests | `resources/js/**/*.{test,spec}.ts` | `npm run test` |
| **Playwright** | End-to-end browser tests | `tests/playwright/` | `npx playwright test` |

### Testing Philosophy

- **Unit Tests**: Test individual classes and methods in isolation
- **Feature Tests**: Test HTTP endpoints and complete workflows
- **E2E Tests**: Test complete user journeys from the browser perspective
- **Frontend Tests**: Test Vue components and TypeScript utilities

## Backend Testing (PHPUnit)

### Test Organization

```
tests/
├── Unit/                           # Unit tests (isolated, fast)
│   ├── ItemAvailableQuantityTest.php
│   ├── TrustRelationshipBalanceTest.php
│   └── ...
├── Feature/                        # Feature tests (integration, HTTP)
│   ├── TransferTest.php
│   ├── LocationTest.php
│   └── ...
└── TestCase.php                    # Base test case
```

### Running Tests

```bash
# All tests
./vendor/bin/sail test

# Specific test suite
./vendor/bin/sail test --testsuite=Unit
./vendor/bin/sail test --testsuite=Feature

# Specific file
./vendor/bin/sail test tests/Feature/TransferTest.php

# Specific method
./vendor/bin/sail test --filter=test_can_create_transfer

# With coverage
./vendor/bin/sail test --coverage
./vendor/bin/sail test --coverage-html coverage

# Parallel execution (faster)
./vendor/bin/sail test --parallel

# Stop on first failure
./vendor/bin/sail test --stop-on-failure
```

### Test Database

PHPUnit uses a separate `testing` database configured in `phpunit.xml`:

```xml
<env name="DB_DATABASE" value="testing"/>
```

**Key Points:**
- Tests run in database transactions (automatically rolled back)
- Migrations run automatically before tests
- Each test starts with a clean database state
- No need to manually reset between tests

### Writing Backend Tests

#### Unit Test Example

```php
namespace Tests\Unit;

use Tests\TestCase;
use App\Models\Item;

class ItemAvailableQuantityTest extends TestCase
{
    public function test_calculates_available_quantity_correctly(): void
    {
        $item = Item::factory()->create([
            'quantity_on_hand' => 10,
        ]);
        
        // Create checkout reducing available quantity
        $item->checkouts()->create([
            'user_id' => 1,
            'quantity' => 3,
        ]);
        
        $this->assertEquals(7, $item->available_quantity);
    }
}
```

#### Feature Test Example

```php
namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Location;

class TransferTest extends TestCase
{
    public function test_can_create_transfer(): void
    {
        $user = User::factory()->create();
        $source = Location::factory()->create();
        $destination = Location::factory()->create();
        
        $response = $this->actingAs($user)->post('/transfers', [
            'source_location_id' => $source->id,
            'destination_location_id' => $destination->id,
            'items' => [/* ... */],
        ]);
        
        $response->assertStatus(201);
        $this->assertDatabaseHas('transfers', [
            'source_location_id' => $source->id,
        ]);
    }
}
```

### Common Assertions

```php
// HTTP Response
$response->assertStatus(200);
$response->assertRedirect('/dashboard');
$response->assertJson(['success' => true]);

// Database
$this->assertDatabaseHas('items', ['name' => 'Test Item']);
$this->assertDatabaseMissing('items', ['id' => 999]);
$this->assertDatabaseCount('transfers', 5);

// Models
$this->assertTrue($user->isAdmin());
$this->assertEquals(10, $item->quantity_on_hand);
$this->assertNull($transfer->completed_at);
```

## Frontend Testing (Vitest)

### Configuration

Vitest is configured in `vitest.config.ts`:

```typescript
export default defineConfig({
    test: {
        environment: 'jsdom',
        globals: true,
        include: ['resources/js/**/*.{test,spec}.{js,ts}'],
    },
});
```

### Running Frontend Tests

```bash
# Run all tests once
./vendor/bin/sail npm run test

# Watch mode (re-runs on changes)
./vendor/bin/sail npm run test:watch

# If Node.js installed locally
npm run test
npm run test:watch
```

### Writing Frontend Tests

**Note:** Frontend unit tests are currently minimal. The project primarily relies on E2E tests for UI validation.

Example component test structure:

```typescript
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MyComponent from '@/Components/MyComponent.vue';

describe('MyComponent', () => {
    it('renders properly', () => {
        const wrapper = mount(MyComponent, {
            props: { title: 'Test' }
        });
        expect(wrapper.text()).toContain('Test');
    });
});
```

## End-to-End Testing (Playwright)

### Prerequisites

Before running E2E tests:

1. **Docker Desktop must be running**
2. **Application must be accessible** at `http://localhost:8080`
3. **Database should be seeded** with test data

```bash
# Start the application
./vendor/bin/sail up -d

# Seed the database
./vendor/bin/sail artisan migrate:fresh --seed

# Verify application is accessible
curl http://localhost:8080
```

### Test Organization

```
tests/playwright/
├── item-checkout-checkin.spec.ts           # Item checkout/checkin flows
├── item-import-validation.spec.ts          # Bulk item import
├── trust-balance-adjustment-approval.spec.ts # Trust balance adjustments
├── trust-invitation-link.spec.ts           # Trust relationship invitations
├── member-invitation-flow.spec.ts          # User invitations
├── storage-location-management.spec.ts     # Storage location CRUD
├── global-vendor-approval.spec.ts          # Global vendor workflow
├── inline-vendor-creation.spec.ts          # Quick vendor creation
├── vendor-refactor.spec.ts                 # Vendor management
├── transfer-preselected-item.spec.ts       # Transfer workflows
├── trusted-inventory-browsing.spec.ts      # Browse trusted inventory
├── mobile-*.spec.ts                        # Mobile responsiveness tests
└── utils/                                  # Shared test utilities
```

### Running E2E Tests

```bash
# Run all tests (default: chromium)
npx playwright test

# Run specific browser
npx playwright test --project=chromium
npx playwright test --project=firefox
npx playwright test --project=webkit

# Mobile viewports
npx playwright test --project=mobile-chrome
npx playwright test --project=mobile-safari
npx playwright test --project=tablet

# Specific test file
npx playwright test tests/playwright/item-checkout-checkin.spec.ts

# Specific test by name
npx playwright test -g "should checkout an item"

# Interactive UI mode (best for debugging)
npx playwright test --ui

# Headed mode (see browser)
npx playwright test --headed

# Slow motion (helpful for debugging)
npx playwright test --headed --slow-mo=1000

# Debug mode (pause on failure)
npx playwright test --debug

# Update snapshots
npx playwright test --update-snapshots
```

### Viewing Test Results

```bash
# View last test report
npx playwright show-report

# View trace for failed tests
npx playwright show-trace trace.zip
```

### Writing E2E Tests

Example test structure:

```typescript
import { test, expect } from '@playwright/test';

test.describe('Item Checkout', () => {
    test.beforeEach(async ({ page }) => {
        // Login
        await page.goto('/login');
        await page.fill('input[name="email"]', 'team1-admin@tims.local');
        await page.fill('input[name="password"]', 'password');
        await page.click('button[type="submit"]');
        await page.waitForURL('/dashboard');
    });

    test('should checkout an item with expected return date', async ({ page }) => {
        // Navigate to items
        await page.goto('/locations/1/items');

        // Find and click checkout button
        await page.click('button:has-text("Checkout")');

        // Fill checkout form
        await page.fill('input[name="quantity"]', '2');
        await page.fill('input[name="expected_return_date"]', '2024-12-31');

        // Submit
        await page.click('button:has-text("Confirm Checkout")');

        // Verify success
        await expect(page.locator('.success-message')).toBeVisible();
    });
});
```

### E2E Test Best Practices

1. **Use data-testid attributes** for stable selectors
2. **Wait for specific elements** instead of arbitrary timeouts
3. **Clean up test data** or use database transactions
4. **Use Page Object Model** for complex pages
5. **Take screenshots on failure** for debugging

```typescript
// Good: Wait for specific element
await page.waitForSelector('[data-testid="item-list"]');

// Bad: Arbitrary timeout
await page.waitForTimeout(5000);

// Good: Specific selector
await page.click('[data-testid="checkout-button"]');

// Bad: Fragile selector
await page.click('div > button:nth-child(3)');
```

## Test Data and Seeding

### Database Seeder

The main seeder (`database/seeders/DatabaseSeeder.php`) creates:

- **Users**: Global admin, team owners, admins, members
- **Locations**: Central Supply, Team Alpha, Team Beta
- **Trust Relationships**: Pre-approved and pending relationships
- **Items**: Sample inventory across locations
- **Categories**: Electronics, Mechanical, Pneumatics
- **Vendors**: Global and local vendors

### Running Seeders

```bash
# Seed the main database
./vendor/bin/sail artisan db:seed

# Fresh migration + seed
./vendor/bin/sail artisan migrate:fresh --seed

# Seed specific seeder
./vendor/bin/sail artisan db:seed --class=LocationSeeder

# Seed testing database
./vendor/bin/sail artisan db:seed --env=testing
```

### Test Users

After seeding, these users are available:

| Email | Password | Role | Location |
|-------|----------|------|----------|
| `admin@tims.local` | `password` | Global Admin | - |
| `team1-owner@tims.local` | `password` | Owner | Team Alpha |
| `team1-admin@tims.local` | `password` | Admin | Team Alpha |
| `team1-member@tims.local` | `password` | Member | Team Alpha |
| `team2-owner@tims.local` | `password` | Owner | Team Beta |
| `supplier-owner@tims.local` | `password` | Owner | Central Supply |

### Factory Usage

Create test data programmatically:

```php
use App\Models\{User, Location, Item, Transfer};

// Create a user
$user = User::factory()->create();

// Create a location with owner
$location = Location::factory()->create();
$location->members()->attach($user->id, ['role' => 'owner']);

// Create items
$items = Item::factory()->count(10)->create([
    'location_id' => $location->id,
]);

// Create a transfer
$transfer = Transfer::factory()->create([
    'source_location_id' => $location->id,
    'status' => 'pending',
]);
```

## Troubleshooting

### Common Issues and Solutions

#### "No tests found" or "Could not find test suite"

**Cause:** PHPUnit can't find test files or configuration is incorrect.

**Solution:**
```bash
# Verify phpunit.xml exists
ls -la phpunit.xml

# Check test directories exist
ls -la tests/Unit tests/Feature

# Clear cache and try again
./vendor/bin/sail artisan cache:clear
./vendor/bin/sail artisan config:clear
./vendor/bin/sail test
```

#### "Database connection failed" in tests

**Cause:** Testing database not configured or not accessible.

**Solution:**
```bash
# Check .env.testing exists (optional)
# Or verify phpunit.xml has correct DB settings

# Recreate testing database
./vendor/bin/sail artisan migrate:fresh --env=testing

# Run tests again
./vendor/bin/sail test
```

#### E2E tests timeout or fail to start

**Cause:** Application not running or not accessible.

**Solution:**
```bash
# Check if Sail is running
./vendor/bin/sail ps

# Check if app is accessible
curl http://localhost:8080

# Restart Sail
./vendor/bin/sail down
./vendor/bin/sail up -d

# Wait for app to be ready
sleep 10

# Run tests
npx playwright test
```

#### E2E tests fail with "Element not found"

**Cause:** Selectors changed or test data missing.

**Solution:**
```bash
# Reseed database
./vendor/bin/sail artisan migrate:fresh --seed

# Run test in UI mode to debug
npx playwright test --ui

# Run test in headed mode to see what's happening
npx playwright test --headed --slow-mo=500
```

#### "Permission denied" errors

**Cause:** File permissions incorrect for storage or cache.

**Solution:**
```bash
# Fix permissions
chmod -R 775 storage bootstrap/cache

# Clear caches
./vendor/bin/sail artisan cache:clear
./vendor/bin/sail artisan config:clear
./vendor/bin/sail artisan view:clear

# Restart Sail
./vendor/bin/sail down
./vendor/bin/sail up -d
```

#### Tests pass locally but fail in CI

**Cause:** Environment differences or missing dependencies.

**Solution:**
- Check CI environment variables match local `.env.testing`
- Ensure database is seeded in CI pipeline
- Verify all dependencies are installed
- Check for timing issues (add waits in E2E tests)
- Review CI logs for specific error messages

#### Playwright browser not installed

**Cause:** Playwright browsers not downloaded.

**Solution:**
```bash
# Install Playwright browsers
npx playwright install

# Install with dependencies (Linux)
npx playwright install --with-deps
```

### Debugging Tips

#### PHPUnit Debugging

```bash
# Run with verbose output
./vendor/bin/sail test --verbose

# Stop on first failure
./vendor/bin/sail test --stop-on-failure

# Run specific test with dd() or dump()
# Add dd($variable) in your test code
./vendor/bin/sail test --filter=test_name

# Use Ray for debugging (if installed)
ray($variable);
```

#### Playwright Debugging

```bash
# UI mode (best for debugging)
npx playwright test --ui

# Debug mode (pauses on failure)
npx playwright test --debug

# Headed + slow motion
npx playwright test --headed --slow-mo=1000

# Generate trace
npx playwright test --trace on

# View trace
npx playwright show-trace trace.zip

# Screenshot on failure (add to test)
await page.screenshot({ path: 'screenshot.png' });
```

#### Vitest Debugging

```bash
# Run in watch mode
npm run test:watch

# Run specific test file
npm run test -- MyComponent.test.ts

# Use console.log or debugger
console.log('Debug:', value);
debugger; // Pauses execution in browser devtools
```

## Continuous Integration

### GitHub Actions Example

Create `.github/workflows/tests.yml`:

```yaml
name: Tests

on: [push, pull_request]

jobs:
  phpunit:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v3

      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'

      - name: Install Dependencies
        run: composer install --no-interaction --prefer-dist

      - name: Run Tests
        run: php artisan test
        env:
          DB_CONNECTION: sqlite
          DB_DATABASE: ':memory:'

  playwright:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v3

      - name: Setup Node
        uses: actions/setup-node@v3
        with:
          node-version: '18'

      - name: Install Dependencies
        run: npm ci

      - name: Install Playwright Browsers
        run: npx playwright install --with-deps

      - name: Start Application
        run: |
          ./vendor/bin/sail up -d
          ./vendor/bin/sail artisan migrate:fresh --seed

      - name: Run E2E Tests
        run: npx playwright test

      - name: Upload Test Results
        if: always()
        uses: actions/upload-artifact@v3
        with:
          name: playwright-report
          path: playwright-report/
```

### Pre-commit Hooks

Use Laravel Pint and run tests before commits:

```bash
# Install Husky (if using)
npm install --save-dev husky

# Create pre-commit hook
cat > .git/hooks/pre-commit << 'EOF'
#!/bin/bash

# Run Laravel Pint
./vendor/bin/pint

# Run PHPUnit tests
./vendor/bin/sail test --stop-on-failure

# Run frontend tests
npm run test

exit $?
EOF

chmod +x .git/hooks/pre-commit
```

## Best Practices

### General Testing Principles

1. **Write tests first (TDD)** - Define expected behavior before implementation
2. **Keep tests isolated** - Each test should be independent
3. **Use descriptive names** - Test names should describe what they test
4. **Test one thing** - Each test should verify a single behavior
5. **Avoid test interdependence** - Tests should not rely on execution order
6. **Use factories** - Generate test data with factories, not manual creation
7. **Clean up after tests** - Use transactions or tearDown methods

### PHPUnit Best Practices

```php
// Good: Descriptive test name
public function test_user_can_create_transfer_between_trusted_locations(): void

// Bad: Vague test name
public function test_transfer(): void

// Good: Use factories
$user = User::factory()->create();

// Bad: Manual creation
$user = new User();
$user->name = 'Test';
$user->save();

// Good: Specific assertions
$this->assertEquals('pending', $transfer->status);

// Bad: Generic assertions
$this->assertTrue($transfer->status == 'pending');
```

### E2E Best Practices

```typescript
// Good: Use data-testid
await page.click('[data-testid="submit-button"]');

// Bad: Fragile CSS selectors
await page.click('div.container > form > button:nth-child(2)');

// Good: Wait for specific condition
await page.waitForSelector('[data-testid="success-message"]');

// Bad: Arbitrary timeout
await page.waitForTimeout(3000);

// Good: Descriptive test names
test('should allow admin to approve pending transfer', async ({ page }) => {

// Bad: Vague test names
test('test transfer', async ({ page }) => {
```

### Code Coverage Goals

- **Unit Tests**: Aim for 80%+ coverage of business logic
- **Feature Tests**: Cover all HTTP endpoints and workflows
- **E2E Tests**: Cover critical user journeys and happy paths

### When to Write Each Type of Test

| Scenario | Test Type | Reason |
|----------|-----------|--------|
| Testing a utility function | Unit | Fast, isolated, no dependencies |
| Testing a model method | Unit | Business logic, no HTTP needed |
| Testing an API endpoint | Feature | Integration test, verifies HTTP layer |
| Testing a complete workflow | E2E | User perspective, catches integration issues |
| Testing UI interactions | E2E | Browser-based, verifies actual UX |
| Testing a Vue component | Frontend | Component logic, props, events |

### Test Maintenance

1. **Keep tests up to date** - Update tests when features change
2. **Remove obsolete tests** - Delete tests for removed features
3. **Refactor test code** - Apply DRY principles to test code
4. **Review test failures** - Don't ignore failing tests
5. **Monitor test performance** - Keep test suite fast

## Additional Resources

- [Laravel Testing Documentation](https://laravel.com/docs/testing)
- [PHPUnit Documentation](https://phpunit.de/documentation.html)
- [Playwright Documentation](https://playwright.dev/)
- [Vitest Documentation](https://vitest.dev/)
- [Vue Test Utils](https://test-utils.vuejs.org/)

## Quick Reference

### Most Common Commands

```bash
# Backend tests
./vendor/bin/sail test                          # All tests
./vendor/bin/sail test --testsuite=Feature      # Feature tests only
./vendor/bin/sail test --filter=TransferTest    # Specific test

# Frontend tests
npm run test                                     # Run once
npm run test:watch                               # Watch mode

# E2E tests
npx playwright test                              # All E2E tests
npx playwright test --ui                         # UI mode
npx playwright test --headed                     # See browser
npx playwright show-report                       # View results

# Database
./vendor/bin/sail artisan migrate:fresh --seed   # Reset & seed
./vendor/bin/sail artisan db:seed                # Seed only

# Debugging
./vendor/bin/sail test --stop-on-failure         # Stop on first fail
npx playwright test --debug                      # Debug E2E tests
```

---

**Last Updated:** 2026-01-05

For questions or issues, please refer to the project documentation or contact the development team.


