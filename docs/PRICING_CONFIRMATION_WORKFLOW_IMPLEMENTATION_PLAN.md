# Pricing Confirmation Workflow Implementation Plan

## Overview

This document outlines the implementation plan for a pricing confirmation workflow that allows senders to review, confirm, or override transfer prices before approval, with an additional receiver approval step when prices are modified on receiver-initiated transfers.

## Current State Analysis

### Existing Transfer Workflow
- **Transfer Model** (`app/Models/Transfer.php`): Tracks `charge_applied`, `charge_amount`, `sender_approved_at`, `receiver_approved_at`
- **Trust Relationship Settings**: `requester_charge_setting` and `requested_charge_setting` ('always', 'ask', 'never')
- **Price Calculation**: `Transfer::calculateTotalValue()` sums item prices × quantities
- **Dual Approval**: Both sender and receiver must approve; initiator auto-approves

### Initiator Detection
The system determines who initiated a transfer by:
1. Checking which location was set first (source or destination)
2. Comparing `requestedBy` user's location membership
3. For receiver-initiated: `destination_location_id` set first, `source_location_id` null at creation

---

## Implementation Plan

### Phase 1: Database Schema Changes

#### 1.1 New Migration: Add Price Override Fields to `transfers` Table

```php
Schema::table('transfers', function (Blueprint $table) {
    // Price override fields
    $table->decimal('calculated_charge_amount', 10, 2)->nullable()->after('charge_amount');
    $table->decimal('override_charge_amount', 10, 2)->nullable()->after('calculated_charge_amount');
    $table->boolean('price_overridden')->default(false)->after('override_charge_amount');
    $table->foreignId('price_overridden_by_user_id')->nullable()->constrained('users')->onDelete('set null');
    $table->timestamp('price_overridden_at')->nullable();
    
    // Receiver approval for price override (for receiver-initiated transfers)
    $table->boolean('price_override_approved')->nullable();
    $table->foreignId('price_override_approved_by_user_id')->nullable()->constrained('users')->onDelete('set null');
    $table->timestamp('price_override_approved_at')->nullable();
    
    // Track if receiver needs to approve price override
    $table->boolean('awaiting_price_override_approval')->default(false);
});
```

#### 1.2 Update Transfer Model

Add new fillable fields, casts, and helper methods:

```php
// New fillable fields
'calculated_charge_amount',
'override_charge_amount', 
'price_overridden',
'price_overridden_by_user_id',
'price_overridden_at',
'price_override_approved',
'price_override_approved_by_user_id',
'price_override_approved_at',
'awaiting_price_override_approval',

// New methods
public function getEffectiveChargeAmount(): float
public function isPriceOverridden(): bool
public function needsPriceOverrideApproval(): bool
public function isReceiverInitiated(): bool
```

---

### Phase 2: Backend Controller Changes

#### 2.1 Modify `TransferController::senderApprove()`

Update to handle price confirmation workflow:

1. **Calculate price** before approval
2. **Accept override amount** from request
3. **Detect receiver-initiated transfers**
4. **Set `awaiting_price_override_approval`** flag if:
   - Transfer is receiver-initiated AND
   - Price was overridden (override ≠ calculated)
5. **Log price override** in ItemHistory

**New Request Parameters:**
```php
$validated = $request->validate([
    'charge_applied' => 'nullable|boolean',
    'confirm_calculated_price' => 'nullable|boolean',
    'override_price' => 'nullable|numeric|min:0',
]);
```

#### 2.2 Add New Method: `TransferController::approvePriceOverride()`

New endpoint for receiver to approve/reject overridden prices:

```php
public function approvePriceOverride(Request $request, Location $location, Transfer $transfer)
{
    // Validate receiver is at destination
    // Validate transfer awaits price override approval
    // Accept or reject the override
    // If accepted: clear flag, proceed with transfer
    // If rejected: cancel/terminate transfer or allow negotiation
}
```

**Route:** `POST /locations/{location}/transfers/{transfer}/approve-price-override`

#### 2.3 Modify `TransferController::show()`

Pass new data to the view:
- `calculatedPrice`: The system-calculated transfer value
- `overridePrice`: Any price override set by sender
- `awaitsPriceOverrideApproval`: Boolean for UI state
- `canApprovePriceOverride`: Permission check

---

### Phase 3: Frontend UI Changes

#### 3.1 Sender Price Confirmation (Show.vue)

**New Component Section: "Confirm Transfer Price"**

Display when:
- User `isSource` AND
- User `canSenderApprove` AND
- Transfer has trust account charging enabled

UI Elements:
- Calculated total price display
- Override price input field (optional)
- Price breakdown per item (for multi-item transfers)
- Confirmation checkbox/button
- Clear visual distinction between calculated vs overridden

```vue
<div v-if="showPriceConfirmation" class="bg-yellow-50 border border-yellow-200 p-4 rounded-lg">
    <h4>Confirm Transfer Price</h4>
    <p>Calculated Price: {{ formatCurrency(calculatedPrice) }}</p>
    <div v-if="showOverrideOption">
        <label>Override Price (optional):</label>
        <input type="number" v-model="senderApprovalForm.override_price" />
    </div>
    <button @click="confirmPrice">Confirm Price & Approve</button>
</div>
```

#### 3.2 Receiver Price Override Approval (Show.vue)

**New Component Section: "Price Override Requires Approval"**

Display when:
- User `isDestination` AND
- Transfer `awaiting_price_override_approval` is true

UI Elements:
- Original calculated price
- New overridden price (with visual difference indicator)
- Accept/Reject buttons
- Option to terminate transfer

```vue
<div v-if="transfer.awaiting_price_override_approval && isDestination" 
     class="bg-orange-50 border border-orange-300 p-4 rounded-lg">
    <h4>Price Modified - Your Approval Required</h4>
    <p>Original Price: {{ formatCurrency(transfer.calculated_charge_amount) }}</p>
    <p>New Price: {{ formatCurrency(transfer.override_charge_amount) }}</p>
    <p class="text-sm text-gray-600">
        The sender has modified the transfer price. Please review and approve or reject.
    </p>
    <div class="flex gap-4 mt-4">
        <button @click="acceptPriceOverride" class="btn-success">Accept New Price</button>
        <button @click="rejectPriceOverride" class="btn-danger">Reject & Cancel Transfer</button>
    </div>
</div>
```

#### 3.3 Transfer Status Display Updates

Update status badges/indicators to show:
- "Awaiting Price Confirmation" (sender hasn't confirmed)
- "Awaiting Price Approval" (receiver needs to approve override)
- Visual indicator when price differs from calculated

---

### Phase 4: Audit Trail & History

#### 4.1 New ItemHistory Event Types

Add new event types:
- `transfer_price_confirmed` - Sender confirmed calculated price
- `transfer_price_overridden` - Sender set custom price
- `transfer_price_override_approved` - Receiver accepted override
- `transfer_price_override_rejected` - Receiver rejected override

#### 4.2 History Entry Details

Log entries should include:
- Original calculated amount
- Override amount (if applicable)
- User who performed action
- Timestamp
- Transfer ID reference

---

### Phase 5: Integration with Charge Settings

#### 5.1 Workflow Matrix

| Charge Setting | Sender Action | Receiver-Initiated? | Price Override? | Receiver Approval Needed? |
|----------------|---------------|---------------------|-----------------|---------------------------|
| `always`       | Confirm price | No                  | No              | No                        |
| `always`       | Confirm price | No                  | Yes             | No                        |
| `always`       | Confirm price | Yes                 | No              | No                        |
| `always`       | Confirm price | Yes                 | Yes             | **Yes**                   |
| `ask`          | Choose + confirm | No               | No              | No                        |
| `ask`          | Choose + confirm | No               | Yes             | No                        |
| `ask`          | Choose + confirm | Yes              | No              | No                        |
| `ask`          | Choose + confirm | Yes              | Yes             | **Yes**                   |
| `never`        | N/A (no charge) | N/A              | N/A             | No                        |

#### 5.2 Logic Flow

```
Sender Approval Flow:
├── Is charge enabled (always/ask)?
│   ├── No → Skip pricing workflow, proceed with approval
│   └── Yes → Show price confirmation UI
│       ├── Display calculated price
│       ├── Allow override option
│       └── On confirm:
│           ├── Price NOT overridden → Set charge_amount = calculated
│           └── Price overridden →
│               ├── Is receiver-initiated?
│               │   ├── No → Apply override, proceed
│               │   └── Yes → Set awaiting_price_override_approval = true
│               │             └── Block transfer completion until receiver approves
```

---

### Phase 6: Multi-Item Transfer Considerations

#### 6.1 Price Display for Multi-Item Transfers

For transfers with multiple items:
- Show itemized breakdown (item name, quantity, unit price, line total)
- Display grand total
- Override applies to total, not individual items

#### 6.2 UI Component: Price Breakdown Table

```vue
<table v-if="transfer.transfer_items.length > 1">
    <thead>
        <tr>
            <th>Item</th>
            <th>Quantity</th>
            <th>Unit Price</th>
            <th>Line Total</th>
        </tr>
    </thead>
    <tbody>
        <tr v-for="item in transfer.transfer_items" :key="item.id">
            <td>{{ item.source_item?.name }}</td>
            <td>{{ item.quantity }}</td>
            <td>{{ formatCurrency(item.source_item?.price) }}</td>
            <td>{{ formatCurrency(item.quantity * (item.source_item?.price ?? 0)) }}</td>
        </tr>
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3"><strong>Total</strong></td>
            <td><strong>{{ formatCurrency(calculatedPrice) }}</strong></td>
        </tr>
    </tfoot>
</table>
```

---

### Phase 7: Routes & API Updates

#### 7.1 New Routes

```php
// routes/web.php
Route::post('/locations/{location}/transfers/{transfer}/approve-price-override',
    [TransferController::class, 'approvePriceOverride'])
    ->name('locations.transfers.approve-price-override');

Route::post('/locations/{location}/transfers/{transfer}/reject-price-override',
    [TransferController::class, 'rejectPriceOverride'])
    ->name('locations.transfers.reject-price-override');
```

#### 7.2 Updated senderApprove Route

Existing route remains, but request body expanded to include pricing confirmation data.

---

## Implementation Order

### Stage 1: Foundation (Database & Model)
1. Create migration for new fields
2. Update Transfer model with new fields and methods
3. Run migration

### Stage 2: Backend Logic
4. Implement `isReceiverInitiated()` helper method
5. Modify `senderApprove()` to handle price confirmation
6. Create `approvePriceOverride()` and `rejectPriceOverride()` methods
7. Update `show()` to pass pricing data to frontend

### Stage 3: Frontend - Sender UI
8. Add price confirmation section to Show.vue
9. Update senderApprovalForm with pricing fields
10. Add price breakdown component for multi-item transfers

### Stage 4: Frontend - Receiver UI
11. Add price override approval section to Show.vue
12. Add accept/reject handlers
13. Update transfer status indicators

### Stage 5: Audit & Polish
14. Add ItemHistory logging for pricing events
15. Update transfer index/list views with status indicators
16. Add validation and error handling

### Stage 6: Testing
17. Unit tests for new model methods
18. Feature tests for pricing workflow
19. E2E tests for complete workflow scenarios

---

## Files to Modify

### Backend
- `database/migrations/xxxx_add_price_override_fields_to_transfers.php` (new)
- `app/Models/Transfer.php`
- `app/Http/Controllers/TransferController.php`
- `routes/web.php`

### Frontend
- `resources/js/Pages/Locations/Transfers/Show.vue`
- `resources/js/Pages/Locations/Transfers/Index.vue` (status indicators)

### Tests
- `tests/Feature/TransferPricingWorkflowTest.php` (new)

---

## Risk Considerations

1. **Existing Transfers**: Migration should handle existing transfers gracefully (null values for new fields)
2. **Race Conditions**: Use database transactions when updating pricing fields
3. **Partial Approvals**: Price confirmation should work with quantity approvals
4. **UI Complexity**: Clear visual hierarchy to avoid confusion

---

## Open Questions

1. Should rejected price overrides allow renegotiation, or immediately cancel the transfer?
Immediately cancel the transfer
2. Should there be a deadline for receiver to approve price overrides?
No deadline
3. Should price override history show all attempts or just final decision?
Just final decision

---

## Approval

**Status:** Awaiting approval before implementation

Please review this plan and confirm:
- [ ] Database schema changes are acceptable
- [ ] Workflow logic covers all scenarios
- [ ] UI/UX approach meets requirements
- [ ] Any answers to open questions

