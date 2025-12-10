# Phase 7: Transfers & Transactions - Kickoff Guide

**Date Created:** 2025-12-01  
**Status:** Ready to begin  
**Previous Phase:** Phase 6 (Inventory Items) - ✅ COMPLETE

---

## Current State of the Project

### Completed Phases (1-6)
- ✅ **Phase 1:** Authentication & User Management (Laravel Breeze, soft deletes, settings)
- ✅ **Phase 2:** Locations & Roles (5-tier role system, access requests)
- ✅ **Phase 3:** Trust Relationships & Accounts (balance tracking, transactions)
- ✅ **Phase 4:** Categories & Custom Fields (hierarchical categories, JSON custom fields)
- ✅ **Phase 5:** Vendors & Vendor Relationships (global/local vendors)
- ✅ **Phase 6:** Inventory Items (full CRUD, checkouts, low stock detection)

### Test Status
- **Total Tests:** 59 tests, 162 assertions - ALL PASSING
- **Last Test Run:** All green, no issues
- **Database:** All migrations up to date (15 migrations total)

### Key Files to Review Before Starting
1. `IMPLEMENTATION_PLAN.md` - Full project roadmap with detailed notes on completed phases
2. `SPEC DOC.md` - Original specification document
3. `CLARIFYING_QUESTIONS.md` - 30+ Q&A that shaped the implementation
4. `app/Models/Item.php` - Core item model with relationships
5. `app/Models/TrustAccount.php` - Trust account system (will integrate with transfers)

---

## Phase 7 Overview: Transfers & Transactions

### What This Phase Accomplishes
Implements the inter-location transfer system that allows locations to send/receive inventory items. This is the core workflow that ties together items, locations, and trust accounts.

### Key Concepts from Spec
1. **Transfer Types:**
   - **Permanent Transfer:** Item ownership changes, quantity moves from source to destination
   - **Loan:** Item ownership stays with source, but physically at destination (with return date)
   - **Partial Transfer:** Can transfer partial quantities (e.g., 5 of 10 screws)

2. **Trust Account Integration:**
   - Transfers can debit/credit trust accounts if locations have trust relationship
   - Optional - transfers can happen without trust accounts
   - Trust balance affects transfer approval (but emergency override exists)

3. **Approval Workflow:**
   - Requester initiates transfer
   - Destination must approve (unless auto-approve enabled)
   - Source must approve if sending items
   - Partial quantities can be approved (e.g., request 10, approve 5)

4. **Item Merging:**
   - When transferred item matches existing item at destination, can merge
   - Quantities add together
   - Conflicts (price, vendor, etc.) resolved manually
   - History preserved

---

## Phase 7 Implementation Checklist

### 7.1 Database Migrations (3 tables)
- [ ] `create_transfers_table`:
  - id, source_location_id, destination_location_id, item_id
  - transfer_type (enum: 'permanent', 'loan')
  - quantity_requested, quantity_approved
  - status (enum: 'pending', 'approved', 'rejected', 'completed', 'cancelled')
  - requested_by_user_id, approved_by_user_id
  - expected_return_at (for loans), actual_return_at
  - trust_account_transaction_id (nullable)
  - notes, created_at, updated_at
  
- [ ] `create_transfer_items_table`:
  - id, transfer_id, source_item_id, destination_item_id (nullable)
  - quantity, merged (boolean)
  - created_at, updated_at
  
- [ ] `create_item_history_table`:
  - id, item_id, event_type, user_id, location_id
  - quantity_change, notes, metadata (JSON)
  - created_at

### 7.2 Models (3 new)
- [ ] `Transfer` model with relationships and state machine
- [ ] `TransferItem` model for tracking individual items in transfer
- [ ] `ItemHistory` model for audit trail

### 7.3 Controllers (1 new)
- [ ] `TransferController` with 8+ methods for full workflow

### 7.4 Business Logic
- [ ] Transfer approval workflow
- [ ] Partial quantity approval
- [ ] Item merging logic
- [ ] Trust account integration
- [ ] Loan return tracking

### 7.5 Testing (PHPUnit)
- [ ] Create `TransferTest.php` with comprehensive tests
- [ ] Test all transfer types (permanent, loan)
- [ ] Test approval workflow
- [ ] Test partial approvals
- [ ] Test trust account integration
- [ ] Test item merging
- [ ] Test authorization (who can approve what)

---

## How to Start Phase 7

### Step 1: Review Context
```bash
# Read the implementation plan section for Phase 7
cat IMPLEMENTATION_PLAN.md | grep -A 100 "Phase 7"

# Review the transfer-related Q&A
cat CLARIFYING_QUESTIONS.md | grep -A 5 -i "transfer"
```

### Step 2: Create Migrations
```bash
./vendor/bin/sail artisan make:migration create_transfers_table
./vendor/bin/sail artisan make:migration create_transfer_items_table
./vendor/bin/sail artisan make:migration create_item_history_table
```

### Step 3: Create Models
```bash
./vendor/bin/sail artisan make:model Transfer
./vendor/bin/sail artisan make:model TransferItem
./vendor/bin/sail artisan make:model ItemHistory
```

### Step 4: Create Controller
```bash
./vendor/bin/sail artisan make:controller TransferController
```

### Step 5: Create Tests
```bash
./vendor/bin/sail artisan make:test TransferTest
```

### Step 6: Implement & Test Iteratively
- Build one feature at a time
- Write tests as you go (user's preference)
- Run tests frequently: `./vendor/bin/sail artisan test --filter=TransferTest`
- Update IMPLEMENTATION_PLAN.md with detailed notes as you complete each section

---

## Important Notes

### User Preferences
- **Testing:** Use PHPUnit for unit/feature tests. NO Playwright until phase is complete.
- **Package Management:** Always use package managers (composer, npm), never edit package files directly
- **Documentation:** Update IMPLEMENTATION_PLAN.md with detailed notes as you go
- **Scope:** Do what's asked, nothing more. Don't create unsolicited documentation.

### Technical Constraints
- **Database:** MariaDB 11 (not MySQL) - constraint names max 64 chars
- **Ports:** APP_PORT=8080, DB=3307, Redis=6380, Vite=5174
- **Laravel:** Version 12.x with Sail
- **Frontend:** Deferred - focus on backend first

### Key Relationships to Understand
```
Transfer
  ├── belongsTo: sourceLocation
  ├── belongsTo: destinationLocation
  ├── belongsTo: requestedByUser
  ├── belongsTo: approvedByUser
  ├── belongsTo: trustAccountTransaction (nullable)
  └── hasMany: transferItems

TransferItem
  ├── belongsTo: transfer
  ├── belongsTo: sourceItem
  └── belongsTo: destinationItem (nullable - created after merge)

ItemHistory
  ├── belongsTo: item
  ├── belongsTo: user
  └── belongsTo: location
```

---

## Expected Outcomes

By the end of Phase 7, you should have:
- ✅ 3 new database tables with proper relationships
- ✅ 3 new models with full business logic
- ✅ 1 controller with complete transfer workflow
- ✅ Comprehensive test suite (aim for 10+ tests)
- ✅ All existing tests still passing (59+ tests)
- ✅ Updated IMPLEMENTATION_PLAN.md with completion notes
- ✅ Trust account integration working
- ✅ Item merging logic implemented

---

## Quick Reference Commands

```bash
# Run all tests
./vendor/bin/sail artisan test

# Run only transfer tests
./vendor/bin/sail artisan test --filter=TransferTest

# Check migration status
./vendor/bin/sail artisan migrate:status

# Run migrations
./vendor/bin/sail artisan migrate

# Rollback last batch
./vendor/bin/sail artisan migrate:rollback

# Fresh database with seed
./vendor/bin/sail artisan migrate:fresh --seed
```

---

## Questions to Answer During Implementation

1. How do we handle item merging when custom fields differ?
2. Should loans automatically create a return reminder/notification?
3. What happens to checked-out items when transferred?
4. Can a location cancel a transfer after it's been approved?
5. How do we handle trust account failures during transfer?

Refer to CLARIFYING_QUESTIONS.md for answers - most of these were already addressed.

---

**Ready to begin!** Start with migrations, then models, then controller, then tests. Good luck! 🚀

