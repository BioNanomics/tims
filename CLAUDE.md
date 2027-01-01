# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

TIMS (Team Inventory Management System) is a multi-tenant inventory app for robotics teams: each **Location** (a team, or a shared warehouse such as the seeded Central Supply; there is no separate supplier type) has its own inventory, members and vendors, and locations share stock through **trust relationships** and **transfers**.

Stack: Laravel 12 (PHP 8.2+) + Inertia.js 2 + Vue 3 + TypeScript + Tailwind, Ziggy for named routes in JS. SQLite by default (`.env.example`); MariaDB 11 is available through Laravel Sail.

## Commands

Local dev runs in Docker via Sail. The app is on port 80 unless `APP_PORT` is set. `.env.example` defaults to SQLite. Vite (port 5174) runs on the host, not in the container.

```bash
./vendor/bin/sail up -d                      # start containers
npm run dev                                  # Vite dev server (on the host)
./vendor/bin/sail artisan migrate:fresh --seed   # reset DB with seed data (all seed passwords: "password", e.g. admin@tims.local)
```

Tests:

```bash
./vendor/bin/sail test                                   # all PHPUnit (Unit + Feature)
./vendor/bin/sail test tests/Feature/TransferTest.php    # one file
./vendor/bin/sail test --filter=test_can_create_transfer # one method
npm run test                                             # Vitest (resources/js/**/*.test.ts)
npx vitest run resources/js/Utils/fractionUtils.test.ts  # one Vitest file
npm run test:e2e                                         # Playwright (e2e/), needs Sail + Vite, base URL from APP_URL/APP_PORT (shell, then .env); WIPES the dev DB (migrate:fresh --seed)
npx playwright test e2e/transfers.spec.ts                # one E2E spec
```

- PHPUnit uses **in-memory SQLite** (`phpunit.xml`), never your dev database. Raw SQL in scopes (e.g. `Item::deployedQuantitySql()`) must work on both SQLite and MariaDB.
- `npm run build` runs `vue-tsc` first, so TypeScript errors fail the build (CI builds assets before PHP tests).
- Format PHP with `./vendor/bin/pint`.

CI (`.github/workflows/ci.yml`) runs three jobs: PHP tests with coverage, Vitest, and Playwright against `php artisan serve` + SQLite.

## Architecture

### Tenancy and authorization

- Everything is scoped by `location_id`. Users join locations through the `location_user` pivot with a `role` and suspension state.
- Location roles in code are `admin` > `inventory_manager` > `member` (`Location::ROLE_*` and `getRoleHierarchy()`). The old `owner`/`co_owner` roles were merged into `admin`. Per-ability rules are in `LocationPolicy`.
- Check access with `$location->userHasRole($user, $minimumRole)` / `$user->hasRoleAt($location, $role)`. Membership lookups are cached, so call `clearUserMembershipCache()` after changing a membership.
- Global admins (`users.is_admin`, `$user->isAdmin()`) bypass location checks and can override transfer approvals. Routes under `/admin` use the `admin` middleware, and `location.not-suspended` blocks suspended members.
- `HandleInertiaRequests` shares `auth.user`, `auth.isGlobalAdmin`, the user's `locations` (with role), `trustedLocations`, the unread notification count and `flash.{success,error,warning,info}` with every page.

### Request flow

Routes live in `routes/web.php` (almost everything, nested under `/locations/{location}/...`). Controllers render Inertia pages from `resources/js/Pages/**`. Complex domain logic lives in `app/Services` (e.g. `TransferService`, `ItemImportService`, `BomImportService`, `ItemStockMoveService`, `NotificationService`). Controllers are often large, so check for an existing service or model method before adding logic to one.

### Trust relationships and transfers

- A single `TrustRelationship` row connects two locations (requester and requested). Its balance is read per side with `getBalanceForLocation()`, changed with `credit()`/`debit()`, and every change is logged in `TrustRelationshipTransaction`. Older code calls these "trust accounts" (`TrustAccountController`, `trust-accounts` routes). Locations have no balance of their own and no supplier flag; both columns were removed.
- Relationships also carry per-side settings: charge setting (`always`/`ask`/`never`), auto-approve incoming transfers, and `allowsInventoryBrowsingBy()`, which drives the Trusted Inventory pages.
- Transfers are either trusted (needs an active relationship) or ad-hoc (joined by pairing code or join token). Each line item is `permanent` or a `loan`.
- States: `pending` → `approved` → `completed`, or `rejected`/`cancelled`.
  - Approval is dual: the initiator approves implicitly, and the other side approves through `senderApprove`/`receiverApprove`. If neither location has `require_transfer_approval`, a trusted transfer is approved immediately.
  - On approval (`TransferService::finalizeFullApproval`), source stock is removed and the trust charge is applied.
  - The **destination** then completes the transfer, choosing a new item or a merge target and a storage location. If the receiver set this up in advance, the transfer completes automatically.
- Trust money with The REFINERY shows up in team finances only through `TrustFinanceRecorder`. After a `credit()`/`debit()`, call it in the same DB transaction, or the REFINERY account's transactions stop matching the trust balance.
- Stock movement and trust charges for transfers go through `TransferService`. Several `app/Console/Commands/Fix*`/`Backfill*` commands are one-off data repairs for past bugs in this flow, not part of normal operation.

### Item stock (per storage location)

- `StorageLocation` is a hierarchical tree per location (`HasHierarchy` trait, cached by `Location::getCachedStorageLocationTree`). A storage location can be flagged as a **robot**.
- An item with `quantity_split_by_location = true` keeps its stock per storage location in the `item_storage_location` pivot (`quantity`, per-location low-stock threshold). **Invariant:** for those items, `items.quantity_on_hand` must always equal the sum of the pivot quantities. For other items the pivot quantities are 0 and `quantity_on_hand` alone holds the stock; that is not a bug to fix. Change stock only through the `Item` methods (`adjustLocationQuantity`, `receiveQuantity`, `adjustQuantity`, etc. and `ItemStockMoveService`), which lock the row, update both sides and write a `StockMovement` row with the unit cost at that moment.
- Stock on robots counts as on hand but **not available**, and is excluded from the item-wide low-stock comparison (`deployedQuantity`, `spareQuantity`). "Available" also subtracts active checkouts and pending outgoing transfers (`getAvailableQuantityAttribute`).
- `RobotAllocationQuery` builds the per-robot parts and cost views.
- `ItemHistory::log()` keeps the user-facing audit trail. `StockMovement` is the quantity/cost ledger.

### Low-stock alerts and notifications

- Stock changes call `queueLowStockCheck()`, which in turn calls `checkAndNotifyLowStock()`. Thresholds and alert episodes are tracked per storage location.
- Wrap bulk operations (inventory counts, imports) in `Item::batchLowStockAlerts($location, $context, fn () => ...)` so they send one combined alert instead of one per item.
- Notifications (`app/Notifications`) are filtered by per-user, per-location `NotificationPreference` (`User::getEligibleNotificationTypesForLocation`).
- Daily/weekly digests are scheduled in `routes/console.php`.

### Other domain pieces

- Categories are hierarchical and support custom field definitions that items fill in (`CustomFieldValidationService`, `CustomFieldFilterService`).
- Vendors are global (`is_global`, which needs admin approval) or local to one location.
- Each location has a shopping list and purchase orders. Receiving a PO asks where the stock goes, and un-receiving takes it back out of those same locations.
- Item checkouts track loans to users. CSV/XLSX item import and BOM import go through dedicated services with an `ItemImportSession`.

## Repo conventions

- Branch names (from `.github/copilot-instructions.md`): all lowercase camelCase, no dashes, underscores or numbers (e.g. `testcoveragetransferservice`). Recent branches don't always follow this.
- `agents/personas/*.md` and `.augment/rules/` define a persona workflow (Dispatcher → Laravel Product Owner → Code Reviewer) used with other AI tools. The personas are useful background on expected code standards.
- `SPEC DOC.md` and `docs/` contain product specs.
