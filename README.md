# TIMS - Team Inventory Management System

TIMS is a multi-tenant inventory management system designed for robotics teams and organizations. It enables teams to manage their inventory, track items, share resources through trust relationships, and facilitate transfers between locations.

## Latest Deployment:
[![Laravel Forge Site Deployment Status](https://img.shields.io/endpoint?url=https%3A%2F%2Fforge.laravel.com%2Fsite-badges%2F5763fbdc-2f46-4839-84f7-32d9bf4c88a1&style=plastic)](https://forge.laravel.com/bionanomics/internaltools-1t3/2990895)

## Test Coverage:
![Test Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fgist.githubusercontent.com%2Fmartincarapia%2F26b498fb2fbeb6a700c1e11333ca1612%2Fraw%2Fcoverage.json&style=plastic)

## Tech Stack

- **Backend**: Laravel 12 (PHP 8.2+)
- **Database**: MariaDB 11
- **Containerization**: Docker via Laravel Sail
- **Frontend**: Inertia.js with Vue 3
- **Language**: TypeScript
- **Styling**: Tailwind CSS
- **Authentication**: Laravel Breeze

## Port Configuration

The application uses custom ports to avoid conflicts:

| Service | Port |
|---------|------|
| Application (HTTP) | 8080 |
| Database (MariaDB) | 3307 |
| Redis | 6380 |
| Vite (HMR) | 5174 |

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

### 8. Install Frontend Dependencies & Build

```bash
./vendor/bin/sail npm install
./vendor/bin/sail npm run dev
```

### 9. Access the Application

Open [http://localhost:8080](http://localhost:8080) in your browser.

## Key Concepts

### Global Admin System

Users with `is_admin = true` are global system administrators. They can:
- View and manage all locations
- Adjust location balances
- Override transfer approvals
- Set locations as suppliers
- Auto-approve their trust requests

Check if a user is a global admin: `$user->isAdmin()`

### Location Roles Hierarchy

Each user can have a role at each location. Roles (highest to lowest):

| Role | Level | Capabilities |
|------|-------|--------------|
| `owner` | 5 | Full control, can delete location, transfer ownership |
| `co_owner` | 4 | Same as owner except delete/transfer ownership |
| `admin` | 3 | Manage users, inventory, transfers, trust relationships |
| `inventory_manager` | 2 | Manage inventory and transfers |
| `member` | 1 | View inventory, checkout items |

### Trust Relationships

Locations must establish trust before transferring items:

1. Location A sends a trust request to Location B
2. Location B approves (or rejects) the request
3. Upon approval, bidirectional **Trust Accounts** are created
4. Trust accounts track the running balance between locations

### Trust Accounts

Each pair of trusted locations has two trust accounts (one per location's perspective):
- Track what each location owes the other
- Support `credit()` and `debit()` operations
- All balance changes logged to `trust_account_transactions`

### Transfer Workflow

Transfers can be initiated in two directions:

1. **Outgoing (Send)**: Source sends items TO destination
2. **Incoming (Request)**: Destination requests items FROM source

**Transfer States:**
- `pending` → Awaiting approval from SOURCE
- `approved` → Source approved, awaiting completion by DESTINATION
- `completed` → Items transferred, balances updated
- `rejected` → Source rejected the request
- `cancelled` → Cancelled by either party

**Key Rules:**
- **SOURCE approves/rejects** (they're giving up items)
- **DESTINATION completes** (they receive and confirm items)
- Global admins can override and complete from either side

**Balance Updates on Completion:**
- Source's balance increases (unless supplier)
- Destination's balance decreases (unless supplier)
- Trust account balances updated to track running tab

### Items & Categories

- Items belong to a location
- Items can be assigned to multiple categories
- Categories are hierarchical (parent/child)
- Items support checkout/checkin for tracking loans to users

### Vendors

- **Global Vendors**: Available to all locations (`is_global = true`)
- **Local Vendors**: Specific to one location

## Testing

TIMS uses two testing frameworks to ensure code quality:

- **PHPUnit** - Backend unit and feature tests (Laravel)
- **Vitest** - Frontend component tests (Vue/TypeScript)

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

PHPUnit uses a separate `testing` database (configured in `phpunit.xml`). The test database is automatically migrated before each test run. Tests use database transactions that are rolled back after each test, ensuring a clean state.

### Frontend Testing (Vitest)

Vitest is configured for testing Vue components and TypeScript utilities.

#### Running Frontend Tests

```bash
# Run all frontend tests (from within Sail container)
./vendor/bin/sail npm run test

# Run tests in watch mode (re-runs on file changes)
./vendor/bin/sail npm run test:watch

# Or run directly if you have Node.js installed locally
npm run test
npm run test:watch
```

**Note:** Frontend unit tests are currently minimal. The project primarily relies on backend feature tests for comprehensive workflow validation.

### Troubleshooting

#### "No tests found" or "Database connection failed"

Make sure Docker and Sail are running:

```bash
./vendor/bin/sail up -d
```

#### PHPUnit tests fail with database errors

The testing database may need to be reset:

```bash
# Recreate the testing database
./vendor/bin/sail artisan migrate:fresh --env=testing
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
| `multi-location@tims.local` | Inventory manager at multiple locations |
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

| Name | Type | Balance | Description |
|------|------|---------|-------------|
| Central Supply | Supplier | $0 | Main supplier/warehouse |
| Team Alpha | Team | $5,000 | First robotics team |
| Team Beta | Team | $3,000 | Second robotics team |

### Trust Relationships

- Central Supply ↔ Team Alpha (approved)
- Central Supply ↔ Team Beta (approved)
- Team Alpha ↔ Team Beta (pending - for testing approval flow)

### Categories

- Electronics (with subcategories: Sensors, Motors, Controllers)
- Mechanical (with subcategories: Fasteners, Gears, Structural)
- Pneumatics

### Items

Central Supply inventory:
- Swerve Drive Module ($509, qty: 10)
- NEO Brushless Motor ($60, qty: 25)
- Falcon 500 Motor ($140, qty: 15)
- RoboRIO 2 ($500, qty: 5)
- Various sensors and components

Team Alpha inventory:
- Aluminum Extrusion ($15, qty: 50)
- Assorted fasteners and tools

### Sample Transfers

- Pending transfer: Team Alpha requesting from Central Supply
- Approved transfer: Ready for Team Beta to complete
- Completed transfer: Historical record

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

# Run npm commands
./vendor/bin/sail npm run dev
./vendor/bin/sail npm run build
```

## Project Structure

```
app/
├── Http/Controllers/     # Request handlers
├── Models/               # Eloquent models
├── Notifications/        # Email/database notifications
└── Policies/             # Authorization policies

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
```

## License

This project is proprietary software.
