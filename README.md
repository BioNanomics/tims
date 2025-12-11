# TIMS - Team Inventory Management System

TIMS is a multi-tenant inventory management system designed for robotics teams and organizations. It enables teams to manage their inventory, track items, share resources through trust relationships, and facilitate transfers between locations.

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

### Location Types

- **Team Locations**: Regular locations with a balance that increases/decreases with transfers
- **Supplier Locations**: Central organizations that provision inventory. They don't accumulate balance - payments are absorbed. Set via `is_supplier = true` (admin only)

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

Run the full test suite:

```bash
./vendor/bin/sail test
```

Run specific test files:

```bash
./vendor/bin/sail test --filter=TransferTest
./vendor/bin/sail test --filter=LocationTest
```

Run with coverage:

```bash
./vendor/bin/sail test --coverage
```

## Seed Data

After running `php artisan db:seed`, you'll have:

### Users

| Email | Password | Role |
|-------|----------|------|
| `admin@tims.local` | `password` | Global Admin |
| `team1-owner@tims.local` | `password` | Owner of Team Alpha |
| `team1-admin@tims.local` | `password` | Admin of Team Alpha |
| `team1-member@tims.local` | `password` | Member of Team Alpha |
| `team2-owner@tims.local` | `password` | Owner of Team Beta |
| `supplier-owner@tims.local` | `password` | Owner of Central Supply |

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
