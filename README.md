# TIMS - Team Inventory Management System

TIMS is a multi-tenant inventory management system designed for robotics teams and organizations. It enables teams to manage their inventory, track items, share resources through trust relationships, and facilitate transfers between locations.

## Latest Deployment:
[![Laravel Forge Site Deployment Status](https://img.shields.io/endpoint?url=https%3A%2F%2Fforge.laravel.com%2Fsite-badges%2F5763fbdc-2f46-4839-84f7-32d9bf4c88a1&style=plastic)](https://forge.laravel.com/bionanomics/internaltools-1t3/2990895)

## Test Coverage:
![Test Coverage](https://github.com/BioNanomics/tims/raw/badges/coverage.svg)

## Tech Stack

- **Backend**: Laravel 12 (PHP 8.2+)
- **Database**: SQLite by default (`DB_CONNECTION=sqlite` in `.env.example`). MariaDB 11 is also available through Sail.
- **Containerization**: Docker via Laravel Sail (app, MariaDB, Redis, Mailpit)
- **Frontend**: Inertia.js with Vue 3, Ziggy for named routes
- **Language**: TypeScript
- **Styling**: Tailwind CSS
- **Authentication**: Laravel Breeze

## Port Configuration

Ports come from `compose.yaml` and `vite.config.js`. You can override the Sail ports in `.env`:

| Service | Default port | Override in `.env` |
|---------|--------------|--------------------|
| Application (HTTP) | 80 | `APP_PORT` |
| Database (MariaDB) | 3306 | `FORWARD_DB_PORT` |
| Redis | 6379 | `FORWARD_REDIS_PORT` |
| Mailpit (SMTP / dashboard) | 1025 / 8025 | `FORWARD_MAILPIT_PORT` / `FORWARD_MAILPIT_DASHBOARD_PORT` |
| Vite (HMR) | 5174 (fixed, runs on your machine, not in Docker) | — |

The Playwright E2E tests work out the app's address from the same settings, so they follow whatever port you choose.

## Prerequisites

- [Docker Desktop](https://www.docker.com/products/docker-desktop/) installed and running
- Git

## Setup Instructions

### 1. Clone the Repository

```bash
git clone <repository-url>
cd tims
```

### 2. Install Dependencies

```bash
# Install PHP dependencies (uses Docker)
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 3. Environment Setup

```bash
cp .env.example .env
```

### 4. Start the Application

```bash
./vendor/bin/sail up -d
```

### 5. Generate Application Key

```bash
./vendor/bin/sail artisan key:generate
```

### 6. Run Migrations

```bash
./vendor/bin/sail artisan migrate
```

### 7. Seed the Database (Optional but Recommended)

```bash
./vendor/bin/sail artisan db:seed
```

### 8. Install Frontend Dependencies & Start Vite

The Vite port isn't exposed from the Sail container (`compose.yaml` disables it to avoid ARM64 issues), so run Vite on your machine:

```bash
npm install
npm run dev
```

### 9. Access the Application

Open [http://localhost](http://localhost) in your browser (or `http://localhost:<APP_PORT>` if you set one).

## Key Concepts

### Global Admin System

Users with `is_admin = true` are global system administrators. They:
- Pass every location permission check (`LocationPolicy::before`), so they can view and manage all locations
- Can approve, reject, cancel and complete transfers from either side
- Have their trust requests approved automatically
- Approve or reject requests for global vendors (`/admin/global-vendor-requests`)

Check if a user is a global admin: `$user->isAdmin()`

### Location Roles Hierarchy

Each user can have one role at each location. Roles (highest to lowest, `Location::ROLE_*`):

| Role | Level | Capabilities |
|------|-------|--------------|
| `admin` | 3 | Edit or delete the location; manage members, invitations, join links and suspensions; start, revoke and configure trust relationships |
| `inventory_manager` | 2 | Manage inventory, categories, storage locations, vendors, purchase orders and transfers; view trust relationships |
| `member` | 1 | View inventory, check items out, adjust and move stock, add to the shopping list, view purchase orders |

Check roles with `$location->userHasRole($user, 'inventory_manager')` or `$user->hasRoleAt($location, 'admin')`. Location admins can also suspend members, which blocks everything except viewing.

The old `owner` and `co_owner` roles were merged into `admin` by migration `2026_01_06_000001_consolidate_location_roles`.

### Trust Relationships

Locations set up trust before doing trusted transfers:

1. Location A sends a trust request to Location B, either directly or through an invitation link (`TrustRelationshipInvitationToken`)
2. Location B approves or rejects it. Either side can revoke it later.
3. Approval activates a single `TrustRelationship` record shared by both locations

Each relationship holds:
- **A running balance.** One `balance` column, read from either side with `getBalanceForLocation()`: positive means that location has credit, negative means it owes. Change it only through `credit()` / `debit()`. Every change is logged in `trust_relationship_transactions`. A debit can't take a location below zero unless the location has `allow_negative_trust_balance` turned on.
- **Per-side settings:**
  - Charge setting (`always` / `ask` / `never`) for when that side sends items
  - Auto-approve incoming transfers
  - Whether the other side may browse its inventory (the Trusted Inventory pages)
  - Cross-location checkout
- **Balance adjustment requests.** One side can ask for a balance change, and the other side approves or rejects it (`TrustBalanceAdjustmentRequest`).

Older code and routes still use the name "trust accounts" (`TrustAccountController`, `locations.trust-accounts.*`). The separate two-account tables were dropped in December 2025.

Locations don't have a balance of their own, and there is no "supplier" location type. Both columns were removed.

### Transfer Workflow

Transfers can be started from either end:

1. **Outgoing (Send)**: the source sends items TO the destination
2. **Incoming (Request)**: the destination requests items FROM the source

There are two kinds of transfer:
- **Trusted**: the two locations have an active trust relationship
- **Ad-hoc**: no trust is needed. The other party joins with a pairing code or a join link (`/transfers/join/{token}`).

Each line item is either **permanent** or a **loan**. Loans have an expected return date and are returned with `returnLoan`.

**Transfer States:**
- `pending`: waiting for the other party to approve
- `approved`: both parties approved, waiting for the destination to receive the items
- `completed`: the destination received the items
- `rejected`: either party rejected it while it was pending
- `cancelled`: the destination cancelled a pending request, or the source cancelled an approved transfer

**Approval:**
- Transfers use dual approval. Whoever creates the transfer approves it automatically (`sender_approved_at` / `receiver_approved_at`), and the other party then has to approve.
- If neither location has `require_transfer_approval` turned on, a trusted transfer is approved as soon as it's created.
- A sender can override the price. The receiver must then approve the new price.

**On approval:**
- Stock for permanent items leaves the source. It comes from the storage location the sender picked, otherwise from the item's fullest non-robot locations.
- If the sender's charge setting calls for it, the transfer value is added to the trust balance.

**On completion (destination only, or a global admin):**
- The receiver chooses whether to create a new item or merge into an existing one, and which storage location the stock goes into.
- The receiver can set this up in advance. In that case the transfer completes automatically once it's approved.

The logic is split between `TransferService`, `TransferController`, `TransferApprovalController`, `TransferCompletionController` and `TransferJoinController`.

### Items, Stock & Categories

- Items belong to a location and can be in several categories. Categories are hierarchical and can define custom fields that items fill in.
- Each location has a tree of **storage locations**. A storage location can be marked as a **robot**.
- An item's stock can be split across several storage locations (`item_storage_location.quantity`). `items.quantity_on_hand` is always the total across them. Every stock change is logged as a `StockMovement` with the unit cost at that time.
- Stock on a robot counts as on hand but not as available. **Available** = on hand − on robots − checked out − in pending outgoing transfers.
- Low-stock alerts are sent in real time, per item and per storage location, each with its own threshold. A weekly low-stock summary, a daily shopping-list summary and a daily overdue-checkout reminder are scheduled in `routes/console.php`.
- Members can check items out and back in to track loans to people.

### Vendors, Purchase Orders & Shopping List

- **Global Vendors**: available to all locations (`is_global = true`). A global admin has to approve them.
- **Local Vendors**: belong to one location
- Each location keeps a shopping list and purchase orders. When you receive a PO, you choose which storage location the stock goes into. Un-receiving takes it back out of those same locations.
- Items can be imported from CSV/XLSX, including BOM imports.

The [stocking and purchasing proposal](docs/stocking-and-purchasing.md) covers restock targets, scheduled supplier price checks and executive sign-off before ordering.

## Testing

TIMS uses three testing frameworks:

- **PHPUnit**: backend unit and feature tests (Laravel)
- **Vitest**: frontend tests for TypeScript utilities and Vue components
- **Playwright**: end-to-end browser tests (`e2e/`)

CI (`.github/workflows/ci.yml`) runs all three on every pull request and on pushes to `main`.

### Backend Testing (PHPUnit)

PHPUnit tests are organized into two suites:
- **Unit Tests** (`tests/Unit/`) - Test individual classes and methods in isolation
- **Feature Tests** (`tests/Feature/`) - Test complete workflows and HTTP endpoints

#### Running Backend Tests

```bash
# Run all backend tests (Unit + Feature)
./vendor/bin/sail test

# Run only unit tests
./vendor/bin/sail test --testsuite=Unit

# Run only feature tests
./vendor/bin/sail test --testsuite=Feature

# Run a specific test file
./vendor/bin/sail test tests/Feature/TransferTest.php
./vendor/bin/sail test tests/Unit/ItemAvailableQuantityTest.php

# Run a specific test method
./vendor/bin/sail test --filter=test_can_create_transfer

# Run tests with coverage report
./vendor/bin/sail test --coverage

# Run tests with detailed output
./vendor/bin/sail test --verbose
```

#### Test Database

PHPUnit uses an **in-memory SQLite** database (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` in `phpunit.xml`), so tests never touch your dev database. Tests use the `RefreshDatabase` trait, which migrates a fresh schema for every run. Mail, queue, cache and session use array/sync drivers.

Because tests run on SQLite and production runs on MariaDB, any raw SQL has to work on both.

### Frontend Testing (Vitest)

Vitest is configured for testing Vue components and TypeScript utilities.

#### Running Frontend Tests

```bash
# Run all frontend tests
npm run test

# Run tests in watch mode (re-runs on file changes)
npm run test:watch

# Run one test file
npx vitest run resources/js/Utils/fractionUtils.test.ts
```

**Note:** Frontend unit tests are currently minimal. The project primarily relies on backend feature tests for comprehensive workflow validation.

### End-to-End Testing (Playwright)

Locally, Playwright expects Sail and the Vite dev server to be running. It reads `APP_URL` and `APP_PORT` (from your shell first, then `.env`) and uses the same address Sail publishes, e.g. `http://localhost`, or `http://localhost:8080` with `APP_PORT=8080`. A port written into `APP_URL` itself takes priority. In CI, Playwright starts `php artisan serve` on port 8000 with SQLite.

**Warning:** global setup (`e2e/global.setup.ts`) runs `migrate:fresh --seed`, which **wipes your local dev database**, and then creates a dedicated E2E user. Individual specs seed and clear their own extra data with the scripts in `e2e/fixtures/seed-*.php`.

```bash
npx playwright install chromium     # first time only
npm run test:e2e                    # all specs
npx playwright test e2e/transfers.spec.ts   # one spec
npm run test:e2e:ui                 # interactive UI mode
npm run test:e2e:headed             # watch the browser
npm run test:e2e:debug              # step through with the inspector
```

### Troubleshooting

#### "No tests found" or "Database connection failed"

Make sure Docker and Sail are running:

```bash
./vendor/bin/sail up -d
```

#### PHPUnit tests fail with database errors

A cached config can override the SQLite settings in `phpunit.xml`. Clear it (`composer test` does this for you):

```bash
./vendor/bin/sail artisan config:clear
```

#### Permission denied errors

Ensure proper file permissions:

```bash
# Fix storage and cache permissions
./vendor/bin/sail artisan cache:clear
./vendor/bin/sail artisan config:clear
chmod -R 775 storage bootstrap/cache
```

### Test Coverage

To generate a code coverage report:

```bash
# Generate HTML coverage report
./vendor/bin/sail test --coverage-html coverage

# View the report (open coverage/index.html in a browser)
open coverage/index.html
```

### Writing New Tests

- **Unit Tests**: Place in `tests/Unit/` - Test individual classes/methods
- **Feature Tests**: Place in `tests/Feature/` - Test HTTP endpoints and workflows
- **Frontend Tests**: Place alongside components as `*.test.ts` or `*.spec.ts`
- **E2E Tests**: Place in `e2e/` as `*.spec.ts`. For extra data, add an `e2e/fixtures/seed-*.php` script and have the spec run it with `seed` before its tests and `clear` after them.

Example test commands for development:

```bash
# Run tests in watch mode while developing
./vendor/bin/sail test --filter=YourNewTest

# Run frontend tests in watch mode
npm run test:watch
```

## Seed Data

After running `php artisan db:seed`, you'll have:

### Users

All passwords are `password`. Emails match `database/seeders/UserSeeder.php`.

| Email | Role |
|-------|------|
| `admin@tims.local` | Global Admin |
| `multi-location@tims.local` | Inventory Manager at multiple locations |
| **Central Supply** | |
| `supply-admin@tims.local` | Admin |
| `supply-invmgr@tims.local` | Inventory Manager |
| `supply-member@tims.local` | Member |
| **Team Alpha** | |
| `alpha-admin@tims.local`, `alpha-admin2@tims.local` | Admin |
| `alpha-invmgr@tims.local`, `alpha-invmgr2@tims.local` | Inventory Manager |
| `alpha-member@tims.local`, `alpha-member2@tims.local` | Member |
| **Team Beta** | |
| `beta-admin@tims.local`, `beta-admin2@tims.local` | Admin |
| `beta-invmgr@tims.local`, `beta-invmgr2@tims.local` | Inventory Manager |
| `beta-member@tims.local`, `beta-member2@tims.local` | Member |

### Locations

| Name | Storage location mode | Description |
|------|-----------------------|-------------|
| Central Supply | `hierarchy` | Main warehouse that supplies the teams |
| Team Alpha | `both` | FRC Team #1234 |
| Team Beta | `freeform` | FRC Team #5678 |

### Trust Relationships

- Team Alpha ↔ Central Supply (approved)
- Team Beta ↔ Central Supply (approved)
- Team Alpha ↔ Team Beta (pending, for testing the approval flow)

### Categories

- Electronics (with subcategories: Sensors, Motors, Controllers)
- Mechanical (with subcategories: Fasteners, Gears, Structural)
- Pneumatics

### Items

Central Supply inventory:
- Swerve Drive Module ($350, qty: 12)
- NEO Brushless Motor ($60, qty: 25)
- Falcon 500 Motor ($140, qty: 15)
- RoboRIO 2 ($500, qty: 5)
- SPARK MAX Motor Controller ($90, qty: 20)
- Sensors, gears, pneumatics, fasteners and aluminum extrusion

Team Alpha inventory:
- Drill Bit Set, Cable Ties, Socket Head Screws, Aluminum Plate
- Push-to-Connect Fittings (qty: 0, for low-stock testing)

### Sample Transfers

All seeded transfers come from Central Supply:
- Pending: Swerve Drive Modules to Team Alpha
- Approved: NEO motors to Team Beta, and one more to Team Alpha
- Completed: several to Team Alpha and Team Beta (history)
- Rejected: one to Team Alpha

## Useful Commands

```bash
# Start containers
./vendor/bin/sail up -d

# Stop containers
./vendor/bin/sail down

# View logs
./vendor/bin/sail logs -f

# Run artisan commands
./vendor/bin/sail artisan <command>

# Access tinker (REPL)
./vendor/bin/sail artisan tinker

# Fresh migration with seeding
./vendor/bin/sail artisan migrate:fresh --seed

# Frontend (run on your machine, not in Sail)
npm run dev
npm run build    # runs vue-tsc type checking, then vite build

# Format PHP code
./vendor/bin/sail pint
```

## Project Structure

```
app/
├── Console/Commands/     # Scheduled notification jobs and one-off data repair commands
├── Http/Controllers/     # Request handlers
├── Models/               # Eloquent models
├── Notifications/        # Email/database notifications
├── Policies/             # Authorization policies (LocationPolicy, ItemCheckoutPolicy)
├── Queries/              # Reporting queries (RobotAllocationQuery)
└── Services/             # Domain logic (TransferService, imports, notifications, stock moves)

database/
├── factories/            # Model factories for testing
├── migrations/           # Database schema
└── seeders/              # Seed data

resources/
└── js/
    ├── Components/       # Reusable Vue components
    ├── Layouts/          # Page layouts
    └── Pages/            # Inertia page components

tests/
├── Feature/              # Integration tests
└── Unit/                 # Unit tests

e2e/                      # Playwright specs and seed fixtures
```

## License

This project is proprietary software.
