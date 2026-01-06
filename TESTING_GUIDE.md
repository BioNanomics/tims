# TIMS Testing Guide

This guide provides comprehensive information about testing the TIMS application. For quick reference, see the Testing section in [README.md](README.md).

## Table of Contents

- [Overview](#overview)
- [Backend Testing (PHPUnit)](#backend-testing-phpunit)
- [Frontend Testing (Vitest)](#frontend-testing-vitest)
- [Test Data and Seeding](#test-data-and-seeding)
- [Continuous Integration](#continuous-integration)
- [Best Practices](#best-practices)

## Overview

TIMS uses a comprehensive testing strategy with two complementary frameworks:

| Framework | Purpose | Test Location | Run Command |
|-----------|---------|---------------|-------------|
| **PHPUnit** | Backend unit & integration tests | `tests/Unit/`, `tests/Feature/` | `./vendor/bin/sail test` |
| **Vitest** | Frontend component tests | `resources/js/**/*.{test,spec}.ts` | `npm run test` |

### Testing Philosophy

- **Unit Tests**: Test individual classes and methods in isolation
- **Feature Tests**: Test HTTP endpoints and complete workflows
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
- Review CI logs for specific error messages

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

  vitest:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v3

      - name: Setup Node
        uses: actions/setup-node@v3
        with:
          node-version: '18'

      - name: Install Dependencies
        run: npm ci

      - name: Run Frontend Tests
        run: npm run test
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

### Code Coverage Goals

- **Unit Tests**: Aim for 80%+ coverage of business logic
- **Feature Tests**: Cover all HTTP endpoints and workflows
- **Frontend Tests**: Cover critical component logic and interactions

### When to Write Each Type of Test

| Scenario | Test Type | Reason |
|----------|-----------|--------|
| Testing a utility function | Unit | Fast, isolated, no dependencies |
| Testing a model method | Unit | Business logic, no HTTP needed |
| Testing an API endpoint | Feature | Integration test, verifies HTTP layer |
| Testing a complete workflow | Feature | Verifies end-to-end business logic |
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

# Database
./vendor/bin/sail artisan migrate:fresh --seed   # Reset & seed
./vendor/bin/sail artisan db:seed                # Seed only

# Debugging
./vendor/bin/sail test --stop-on-failure         # Stop on first fail
```

---

**Last Updated:** 2026-01-05

For questions or issues, please refer to the project documentation or contact the development team.


