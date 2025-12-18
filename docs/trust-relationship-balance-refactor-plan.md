# Trust Relationship Financial System Refactor Plan

## Executive Summary

This document outlines the plan to refactor the trust account balance system from per-location balances to per-trust-relationship balances, add configurable transfer charging settings, require notes on manual adjustments, and create a unified transaction log with filtering.

---

## 1. Current State Analysis

### 1.1 Current Database Schema

#### `trust_relationships` Table
```sql
id                      bigint PRIMARY KEY
requester_location_id   bigint FK → locations
requested_location_id   bigint FK → locations
status                  enum('pending', 'approved', 'rejected', 'revoked')
requested_at            timestamp
responded_at            timestamp
revoked_at              timestamp
revoked_by_location_id  bigint FK → locations (nullable)
created_at, updated_at  timestamps
```

#### `trust_accounts` Table
```sql
id                  bigint PRIMARY KEY
location_id         bigint FK → locations
trusted_location_id bigint FK → locations
balance             decimal(10,2) default 0
emergency_override  boolean default false
notes               text (nullable)
created_at, updated_at timestamps
UNIQUE(location_id, trusted_location_id)
```

#### `trust_account_transactions` Table
```sql
id                    bigint PRIMARY KEY
trust_account_id      bigint FK → trust_accounts
amount                decimal(10,2)
type                  enum('credit', 'debit')
description           text (nullable)
performed_by_user_id  bigint FK → users
created_at            timestamp
```

#### `transfers` Table (relevant fields)
```sql
trust_account_transaction_id  bigint FK → trust_account_transactions (nullable)
```

### 1.2 Current Behavior

1. **Bidirectional Trust Accounts**: When a trust relationship is approved, TWO trust accounts are created:
   - Location A → Location B (Location A's view of their relationship with B)
   - Location B → Location A (Location B's view of their relationship with A)

2. **Separate Balances**: Each location maintains its own balance perspective, meaning:
   - Location A can credit their account with B to $100
   - Location B can credit their account with A to $50
   - These are **completely independent** balances

3. **No Transfer Charging**: The `trust_account_transaction_id` field exists on transfers but is not currently used. Transfers don't automatically deduct from balances.

4. **Optional Descriptions**: Manual balance adjustments have nullable descriptions.

### 1.3 Problem with Current Design

The current design creates confusion because:
- There's no single "balance" between two locations
- Each party can manipulate their own view independently
- It's unclear who owes whom what amount
- Transfers don't integrate with the financial system

---

## 2. Proposed Database Schema Changes

### 2.1 Move Balance to `trust_relationships` Table

**Add columns to `trust_relationships`:**
```sql
ALTER TABLE trust_relationships ADD COLUMN balance decimal(10,2) DEFAULT 0;
-- Positive = requester_location owes requested_location
-- Negative = requested_location owes requester_location
```

### 2.2 Add Transfer Charging Settings to `trust_relationships`

Each location needs to control how they charge the OTHER party when sending items TO them:

```sql
ALTER TABLE trust_relationships ADD COLUMN requester_charge_setting enum('always', 'ask', 'never') DEFAULT 'ask';
ALTER TABLE trust_relationships ADD COLUMN requested_charge_setting enum('always', 'ask', 'never') DEFAULT 'ask';
```

**Interpretation:**
- `requester_charge_setting`: How the **requester_location** charges the **requested_location** when requester sends items to requested
- `requested_charge_setting`: How the **requested_location** charges the **requester_location** when requested sends items to requester

### 2.3 Refactor `trust_account_transactions` Table

Rename and modify to be per-relationship instead of per-account:

```sql
-- New table: trust_relationship_transactions
CREATE TABLE trust_relationship_transactions (
    id                      bigint PRIMARY KEY AUTO_INCREMENT,
    trust_relationship_id   bigint FK → trust_relationships,
    amount                  decimal(10,2),
    type                    enum('credit', 'debit', 'transfer_charge'),
    balance_after           decimal(10,2),  -- Snapshot of balance after transaction
    description             text NOT NULL,   -- Required for manual adjustments
    transfer_id             bigint FK → transfers (nullable),  -- Link to transfer if applicable
    performed_by_user_id    bigint FK → users,
    performed_by_location_id bigint FK → locations,  -- Which location initiated this
    created_at              timestamp
);
```

### 2.4 Deprecate `trust_accounts` Table

After migration, the `trust_accounts` table will be deprecated. The `emergency_override` and `notes` fields will move to `trust_relationships`.

```sql
ALTER TABLE trust_relationships ADD COLUMN notes text;
ALTER TABLE trust_relationships ADD COLUMN emergency_override boolean DEFAULT false;
```

### 2.5 Complete New Schema for `trust_relationships`

```sql
trust_relationships (
    id                          bigint PRIMARY KEY,
    requester_location_id       bigint FK → locations,
    requested_location_id       bigint FK → locations,
    status                      enum('pending', 'approved', 'rejected', 'revoked'),
    requested_at                timestamp,
    responded_at                timestamp,
    revoked_at                  timestamp,
    revoked_by_location_id      bigint FK → locations (nullable),
    
    -- NEW: Financial fields
    balance                     decimal(10,2) DEFAULT 0,
    requester_charge_setting    enum('always', 'ask', 'never') DEFAULT 'ask',
    requested_charge_setting    enum('always', 'ask', 'never') DEFAULT 'ask',
    
    -- MOVED from trust_accounts
    notes                       text,
    emergency_override          boolean DEFAULT false,
    
    created_at, updated_at      timestamps
)
```

---

## 3. Migration Strategy

### 3.1 Migration Steps

**Migration 1: Add new columns to trust_relationships**
```php
Schema::table('trust_relationships', function (Blueprint $table) {
    $table->decimal('balance', 10, 2)->default(0)->after('revoked_by_location_id');
    $table->enum('requester_charge_setting', ['always', 'ask', 'never'])->default('ask');
    $table->enum('requested_charge_setting', ['always', 'ask', 'never'])->default('ask');
    $table->text('notes')->nullable();
    $table->boolean('emergency_override')->default(false);
});
```

**Migration 2: Create trust_relationship_transactions table**
```php
Schema::create('trust_relationship_transactions', function (Blueprint $table) {
    $table->id();
    $table->foreignId('trust_relationship_id')->constrained()->onDelete('cascade');
    $table->decimal('amount', 10, 2);
    $table->enum('type', ['credit', 'debit', 'transfer_charge']);
    $table->decimal('balance_after', 10, 2);
    $table->text('description');  // NOT nullable - required
    $table->foreignId('transfer_id')->nullable()->constrained()->onDelete('set null');
    $table->foreignId('performed_by_user_id')->constrained('users')->onDelete('cascade');
    $table->foreignId('performed_by_location_id')->constrained('locations')->onDelete('cascade');
    $table->timestamp('created_at')->useCurrent();

    $table->index(['trust_relationship_id', 'created_at']);
    $table->index(['trust_relationship_id', 'type']);
});
```

**Migration 3: Migrate existing data**
```php
// For each approved trust_relationship:
// 1. Sum balances from both trust_accounts (if any)
// 2. Combine notes
// 3. Take emergency_override from either if true
// 4. Migrate existing transactions

$relationships = TrustRelationship::where('status', 'approved')->get();
foreach ($relationships as $rel) {
    // Find both trust accounts
    $accountA = TrustAccount::where('location_id', $rel->requester_location_id)
        ->where('trusted_location_id', $rel->requested_location_id)->first();
    $accountB = TrustAccount::where('location_id', $rel->requested_location_id)
        ->where('trusted_location_id', $rel->requester_location_id)->first();

    // Calculate consolidated balance (A's deposits - B's deposits)
    $balance = ($accountA?->balance ?? 0) - ($accountB?->balance ?? 0);

    $rel->update([
        'balance' => $balance,
        'notes' => collect([$accountA?->notes, $accountB?->notes])->filter()->implode("\n---\n"),
        'emergency_override' => ($accountA?->emergency_override ?? false)
            || ($accountB?->emergency_override ?? false),
    ]);
}
```

**Migration 4: Update transfers table**
```php
Schema::table('transfers', function (Blueprint $table) {
    $table->foreignId('trust_relationship_transaction_id')->nullable()
        ->constrained('trust_relationship_transactions')->onDelete('set null');
    $table->boolean('charge_applied')->default(false);
    $table->decimal('charge_amount', 10, 2)->nullable();
});
```

**Migration 5: Drop old tables (AFTER verification)**
```php
Schema::dropIfExists('trust_account_transactions');
Schema::dropIfExists('trust_accounts');
Schema::table('transfers', function (Blueprint $table) {
    $table->dropConstrainedForeignId('trust_account_transaction_id');
});
```

---

## 4. Balance Semantics

### 4.1 Balance Convention

**The balance represents: "Credit that requester_location has with requested_location"**

| Balance Value | Meaning |
|---------------|---------|
| +$100 | requester has $100 credit (requested owes requester) |
| -$100 | requester owes $100 (requester owes requested) |
| $0 | Even balance |

### 4.2 Display Logic

When viewing from **requester_location**: Display balance as-is
When viewing from **requested_location**: Flip the sign (multiply by -1)

---

## 5. Transfer Charging Logic

### 5.1 Charging Flow

When Location A sends items to Location B:
1. Check A's charge setting for this relationship
2. If `always`: Auto-deduct from relationship balance
3. If `ask`: Show checkbox during transfer creation
4. If `never`: No charge applied

### 5.2 Balance Adjustment

| Sender | Receiver | Balance Change |
|--------|----------|----------------|
| requester | requested | balance += charge (receiver owes more) |
| requested | requester | balance -= charge (requester gets credit) |

---

## 6. UI/UX Changes

### 6.1 Files to Update

| File | Changes Required |
|------|------------------|
| `resources/js/Pages/Locations/Trust/Accounts.vue` | Show single balance per relationship, update to use trust_relationships |
| `resources/js/Pages/Locations/Trust/AccountDetail.vue` | Refactor to show relationship balance, flip sign for requested_location view |
| `resources/js/Pages/Locations/Trust/Index.vue` | Add balance column to relationship list |
| `app/Http/Controllers/TrustAccountController.php` | Refactor to work with trust_relationships |
| `app/Models/TrustRelationship.php` | Add balance methods, charge settings |
| `app/Models/TrustRelationshipTransaction.php` | New model |

### 6.2 New UI Elements

1. **Charge Settings Panel** (on relationship detail page):
   - Dropdown for "When I send items to [Partner]": Always charge / Ask each time / Never charge
   - Each location controls their own setting

2. **Transaction Log Filters**:
   - Filter by type: All / Credits / Debits / Transfer Charges
   - Filter by location: All / From us / From partner
   - Date range picker

3. **Balance Display**:
   - Show balance from current location's perspective
   - Positive = "They owe you $X"
   - Negative = "You owe them $X"
   - Zero = "Balance is even"

4. **Manual Adjustment Form**:
   - Amount field (required)
   - Description/Notes field (required, with validation)
   - Type: Credit or Debit

---

## 7. Implementation Steps

### Phase 1: Database & Models (Day 1-2)

- [ ] **1.1** Create migration: Add columns to `trust_relationships`
- [ ] **1.2** Create migration: Create `trust_relationship_transactions` table
- [ ] **1.3** Create `TrustRelationshipTransaction` model
- [ ] **1.4** Update `TrustRelationship` model with:
  - `balance` attribute
  - `credit()` and `debit()` methods
  - `transactions()` relationship
  - `getBalanceForLocation()` helper
  - Charge setting accessors

### Phase 2: Data Migration (Day 2)

- [ ] **2.1** Create data migration script
- [ ] **2.2** Test migration on staging data
- [ ] **2.3** Create rollback script

### Phase 3: Controller Updates (Day 3)

- [ ] **3.1** Create `TrustRelationshipBalanceController` or update `TrustAccountController`
- [ ] **3.2** Implement credit/debit endpoints with required description validation
- [ ] **3.3** Implement charge settings update endpoint
- [ ] **3.4** Implement transaction list with filtering

### Phase 4: Transfer Integration (Day 4)

- [ ] **4.1** Update transfer creation flow to check charge settings
- [ ] **4.2** Add charge confirmation UI when setting is "ask"
- [ ] **4.3** Implement automatic balance deduction on transfer completion
- [ ] **4.4** Link transfers to trust_relationship_transactions

### Phase 5: Frontend Updates (Day 5-6)

- [ ] **5.1** Update `Accounts.vue` to show relationship balances
- [ ] **5.2** Refactor `AccountDetail.vue` for new schema
- [ ] **5.3** Add charge settings UI
- [ ] **5.4** Add transaction filtering
- [ ] **5.5** Update balance display with perspective-aware formatting

### Phase 6: Testing & Cleanup (Day 7)

- [ ] **6.1** Write unit tests for balance operations
- [ ] **6.2** Write feature tests for credit/debit/charge flows
- [ ] **6.3** Playwright E2E tests
- [ ] **6.4** Remove deprecated `trust_accounts` table (after verification)

---

## 8. Edge Cases & Handling

### 8.1 Negative Balances

**Solution**: Make negative balance prevention configurable per location.

Add to `locations` table:
```sql
ALTER TABLE locations ADD COLUMN allow_negative_trust_balance boolean DEFAULT true;
```

**Implementation**:
- When a location attempts to debit from a relationship balance, check their `allow_negative_trust_balance` setting
- If `false` and the debit would result in negative balance from their perspective, reject with error
- If `true`, allow the operation
- Display setting in location settings page

**Example**:
- Location A has `allow_negative_trust_balance = false`
- Relationship balance is $50 (A has credit)
- Location B tries to debit $100 from their perspective (which would make balance = $150 from A's view) → Allowed
- Location A tries to debit $100 from their perspective (which would make balance = -$50) → Rejected

### 8.2 Concurrent Modifications

**Problem**: Two users from different locations modify balance simultaneously.

**Solution**: Use database transactions with row locking:
```php
DB::transaction(function () use ($relationship, $amount) {
    $relationship->lockForUpdate();
    $relationship->increment('balance', $amount);
    // Create transaction record
});
```

### 8.3 Transfer Cancellation

**Problem**: Transfer was charged but then cancelled.

**Solution**:
- Create a reversal transaction with `type='credit'`
- Description: "Reversal: Transfer #123 cancelled"
- Link to original transfer

### 8.4 Relationship Revocation

**Problem**: What happens to balance when relationship is revoked?

**Solution**:
- Balance remains on record (for historical purposes)
- No new transactions allowed
- Display "Relationship revoked - balance frozen at $X"

### 8.5 Partial Transfers

**Problem**: Transfer approved for fewer items than requested.

**Solution**: Charge based on `quantity_approved`, not `quantity_requested`.

### 8.6 Multi-Item Transfers with Mixed Pricing

**Problem**: Transfer has multiple items with different prices.

**Solution**: Calculate total: `SUM(item.price * item.quantity_approved)`

---

## 9. API Changes Summary

### New Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/locations/{location}/trust-relationships/{relationship}/balance` | Get balance details |
| POST | `/locations/{location}/trust-relationships/{relationship}/credit` | Add credit |
| POST | `/locations/{location}/trust-relationships/{relationship}/debit` | Deduct balance |
| PATCH | `/locations/{location}/trust-relationships/{relationship}/charge-settings` | Update charge settings |
| GET | `/locations/{location}/trust-relationships/{relationship}/transactions` | List transactions with filters |

### Deprecated Endpoints

| Method | Endpoint | Replacement |
|--------|----------|-------------|
| GET | `/locations/{location}/trust-accounts` | Use trust-relationships with balance |
| GET | `/locations/{location}/trust-accounts/{trustedLocation}` | Use trust-relationships/{id}/balance |
| POST | `/locations/{location}/trust-accounts/{trustedLocation}/credit` | Use trust-relationships/{id}/credit |
| POST | `/locations/{location}/trust-accounts/{trustedLocation}/debit` | Use trust-relationships/{id}/debit |

---

## 10. Risks & Mitigations

| Risk | Likelihood | Impact | Mitigation |
|------|------------|--------|------------|
| Data loss during migration | Low | High | Backup before migration, keep old tables for 30 days |
| Balance calculation errors | Medium | High | Extensive unit tests, manual verification |
| UI confusion with sign flipping | Medium | Medium | Clear labels ("They owe you" vs "You owe them") |
| Concurrent modification bugs | Low | Medium | Database transactions with locking |
| Transfer charging disputes | Medium | Medium | Clear audit trail, reversal capability |

---

## 11. Success Criteria

1. ✅ Single balance per trust relationship (not per location)
2. ✅ Both parties can view the same balance (from their perspective)
3. ✅ Manual adjustments require notes
4. ✅ Transfer charging settings configurable per relationship
5. ✅ Unified transaction log with filtering
6. ✅ All existing data migrated without loss
7. ✅ No regression in existing functionality

---

## Appendix A: Entity Relationship Diagram

```
┌─────────────────────┐       ┌──────────────────────────────┐
│     locations       │       │     trust_relationships      │
├─────────────────────┤       ├──────────────────────────────┤
│ id                  │◄──────│ requester_location_id        │
│ name                │       │ requested_location_id        │
│ ...                 │◄──────│ status                       │
└─────────────────────┘       │ balance                      │
                              │ requester_charge_setting     │
                              │ requested_charge_setting     │
                              │ notes                        │
                              │ emergency_override           │
                              └──────────────┬───────────────┘
                                             │
                                             │ 1:N
                                             ▼
                              ┌──────────────────────────────┐
                              │ trust_relationship_transactions│
                              ├──────────────────────────────┤
                              │ id                           │
                              │ trust_relationship_id        │
                              │ amount                       │
                              │ type (credit/debit/charge)   │
                              │ balance_after                │
                              │ description (required)       │
                              │ transfer_id (nullable)       │
                              │ performed_by_user_id         │
                              │ performed_by_location_id     │
                              │ created_at                   │
                              └──────────────────────────────┘
```

---

**Document Status**: Ready for Review
**Author**: AI Assistant
**Date**: 2025-12-18
**Awaiting**: User approval before implementation
