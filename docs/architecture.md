# TIMS — Architecture Document

> **Team Inventory Management System**
> Laravel 12 + Inertia.js + Vue 3 + Tailwind CSS

---

## Table of Contents

1. [Tech Stack](#tech-stack)
2. [Models & Relationships](#models--relationships)
3. [Route Structure](#route-structure)
4. [Services](#services)
5. [Support Classes](#support-classes)
6. [Observers](#observers)
7. [Middleware](#middleware)
8. [Console Commands](#console-commands)
9. [Notifications](#notifications)
10. [Policies](#policies)
11. [Controllers](#controllers)
12. [Frontend Architecture](#frontend-architecture)

---

## Tech Stack

| Layer      | Technology                                      |
| ---------- | ----------------------------------------------- |
| Backend    | PHP 8.2+ / Laravel 12                           |
| Frontend   | Vue 3 (Composition API) + TypeScript            |
| Routing    | Inertia.js (server-driven SPA)                  |
| Styling    | Tailwind CSS + PostCSS                          |
| Build      | Vite                                            |
| Testing    | PHPUnit (backend), Vitest (frontend)            |
| Database   | MariaDB 11 (via Eloquent ORM)                   |
| Auth       | Laravel Breeze (email verification required)    |

---

## Models & Relationships

### User

| Attribute | Detail |
| --- | --- |
| **Table** | `users` |
| **Traits** | `HasFactory`, `Notifiable`, `SoftDeletes` |
| **Implements** | `MustVerifyEmail` |
| **Fillable** | `name`, `email`, `password`, `avatar`, `settings` |
| **Casts** | `email_verified_at` → datetime, `password` → hashed, `settings` → array, `is_admin` → boolean |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `locations()` | `belongsToMany` | `Location` (pivot: `role`, `suspended_at`, `is_favorite`) |
| `activeLocations()` | `belongsToMany` | `Location` (not suspended; use for access decisions) |
| `adminLocations()` | `belongsToMany` | `Location` (filtered: role = admin) |
| `accessRequests()` | `hasMany` | `AccessRequest` |
| `notificationPreferences()` | `hasMany` | `NotificationPreference` |
| `subscribedPurchaseOrders()` | `belongsToMany` | `PurchaseOrder` (via `purchase_order_subscriptions`) |

**Notable methods:** `isAdmin()`, `getRoleAt(Location)`, `hasRoleAt(Location, role)`, `getEligibleNotificationTypes()`, `getEligibleNotificationTypesForLocation(locationId)`, `canReceiveNotificationType(type)`, `getAvatarUrlAttribute()` (Gravatar fallback).

---

### Location

| Attribute | Detail |
| --- | --- |
| **Table** | `locations` |
| **Traits** | `HasFactory`, `SoftDeletes` |
| **Fillable** | `name`, `description`, `contact_email`, `contact_phone`, `settings`, `storage_location_mode`, `require_transfer_approval`, `allow_negative_trust_balance` |
| **Casts** | `settings` → array, `require_transfer_approval` → boolean, `allow_negative_trust_balance` → boolean |
| **Constants** | `ROLE_ADMIN`, `ROLE_INVENTORY_MANAGER`, `ROLE_MEMBER`; role levels 3 / 2 / 1 |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `users()` | `belongsToMany` | `User` (pivot: `role`, `suspended_at`, `suspended_by`, `is_favorite`) |
| `activeUsers()` | `belongsToMany` | `User` (non-suspended) |
| `suspendedUsers()` | `belongsToMany` | `User` (suspended) |
| `admins()` | `belongsToMany` | `User` (role = admin) |
| `inventoryManagers()` | `belongsToMany` | `User` (role = inventory_manager) |
| `members()` | `belongsToMany` | `User` (role = member) |
| `joinTokens()` | `hasMany` | `LocationJoinToken` |
| `trustInvitationTokens()` | `hasMany` | `TrustRelationshipInvitationToken` |
| `pendingJoins()` | `hasMany` | `LocationPendingJoin` |
| `memberAuditLogs()` | `hasMany` | `LocationMemberAuditLog` |
| `accessRequests()` | `hasMany` | `AccessRequest` |
| `outgoingTrustRequests()` | `hasMany` | `TrustRelationship` (as requester) |
| `incomingTrustRequests()` | `hasMany` | `TrustRelationship` (as requested) |
| `trustAccounts()` | `hasMany` | `TrustAccount` (owner) |
| `trustedByAccounts()` | `hasMany` | `TrustAccount` (trusted) |
| `categories()` | `hasMany` | `Category` |
| `rootCategories()` | `hasMany` | `Category` (parent_id = null) |
| `vendors()` | `hasMany` | `Vendor` |
| `vendorNotes()` | `hasMany` | `LocationVendorNote` |
| `vendorContacts()` | `hasMany` | `VendorContact` |
| `contacts()` | `hasMany` | `LocationContact` |
| `items()` | `hasMany` | `Item` |
| `storageLocations()` | `hasMany` | `StorageLocation` |
| `rootStorageLocations()` | `hasMany` | `StorageLocation` (parent_id = null) |
| `outgoingTransfers()` | `hasMany` | `Transfer` (as source) |
| `incomingTransfers()` | `hasMany` | `Transfer` (as destination) |
| `shoppingListItems()` | `hasMany` | `ShoppingListItem` |
| `purchaseOrders()` | `hasMany` | `PurchaseOrder` |

**Notable methods:** `addUser()`, `removeUser()`, `updateUserRole()`, `hasUser()`, `getUserRole()`, `userHasRole()`, `isUserSuspended()`, `suspendUser()`, `unsuspendUser()`, `getUserMembership()` (with in-memory cache), `validationRules()`, `getAvailableRoles()`, `getRoleHierarchy()`.

---

### Item

| Attribute | Detail |
| --- | --- |
| **Table** | `items` |
| **Traits** | `HasFactory`, `SoftDeletes` |
| **Fillable** | `location_id`, `name`, `sku`, `price`, `cost`, `quantity_on_hand`, `restock_threshold`, `last_low_stock_notification_sent_at`, `consumable`, `notes`, `photo_path`, `storage_location`, `custom_field_values` |
| **Casts** | `price` → decimal:2, `cost` → decimal:2, `quantity_on_hand` → integer, `restock_threshold` → integer, `last_low_stock_notification_sent_at` → datetime, `consumable` → boolean, `custom_field_values` → array |
| **Appends** | `checked_out_quantity`, `pending_transfer_quantity`, `available_quantity`, `on_order_quantity`, `storage_location_display` |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `storageLocations()` | `belongsToMany` | `StorageLocation` (via `item_storage_location`) |
| `vendors()` | `belongsToMany` | `Vendor` (via `item_vendor`, pivot: `item_number`, `vendor_sku`, `product_link`, `preference`) |
| `categories()` | `belongsToMany` | `Category` |
| `checkouts()` | `hasMany` | `ItemCheckout` |
| `activeCheckouts()` | `hasMany` | `ItemCheckout` (returned_at = null) |
| `history()` | `hasMany` | `ItemHistory` |
| `outgoingTransferItems()` | `hasMany` | `TransferItem` (as source_item) |

**Scopes:** `lowStock`, `consumable`, `durable`.

**Notable methods:** `adjustQuantity()` (atomic), `isLowStock()`, `checkAndNotifyLowStock()`, `getCheckedOutQuantityAttribute()`, `getAvailableQuantityAttribute()`, `getOnOrderQuantityAttribute()`, `getPendingTransferQuantity()`, `findPotentialMatches(locationId)`, `calculateMatchConfidence(candidate)`.

---

### Category

| Attribute | Detail |
| --- | --- |
| **Table** | `categories` |
| **Fillable** | `location_id`, `parent_id`, `name`, `description`, `custom_fields`, `sort_order` |
| **Casts** | `custom_fields` → array, `sort_order` → integer |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `parent()` | `belongsTo` | `Category` (self-referencing) |
| `children()` | `hasMany` | `Category` (self-referencing, ordered by sort_order) |
| `items()` | `belongsToMany` | `Item` |

**Notable methods:** `getAncestors()`, `getDescendants()`, `getDescendantIds()`, `expandWithDescendants(ids)` (static), `getFullPath()`, `isRoot()`, `hasChildren()`.

---

### StorageLocation

| Attribute | Detail |
| --- | --- |
| **Table** | `storage_locations` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `parent_id`, `name`, `path`, `depth`, `sort_order` |
| **Casts** | `depth` → integer, `sort_order` → integer |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `parent()` | `belongsTo` | `StorageLocation` (self-referencing) |
| `children()` | `hasMany` | `StorageLocation` (self-referencing) |
| `descendants()` | `hasMany` | `StorageLocation` (recursive eager-load) |
| `items()` | `belongsToMany` | `Item` (via `item_storage_location`) |

**Notable methods:** `buildPath()`, `calculateDepth()`, `updatePathAndDepth()`, `getDescendantIds()`, `expandWithDescendants(ids)`.

---

### Transfer

| Attribute | Detail |
| --- | --- |
| **Table** | `transfers` |
| **Traits** | `HasFactory` |
| **Fillable** | `source_location_id`, `destination_location_id`, `status`, `quantity_requested`, `quantity_approved`, `requested_by_user_id`, `approved_by_user_id`, `trust_relationship_transaction_id`, `charge_applied`, `charge_amount`, `notes`, `is_trusted_transfer`, `sender_approved_at`, `sender_approved_by_user_id`, `receiver_approved_at`, `receiver_approved_by_user_id`, `join_token`, `join_token_expires_at`, `completed_at`, `completion_option`, `merge_with_item_id`, `new_item_name`, `new_item_sku`, `new_item_price`, `new_item_notes`, `receipt_configured_at`, `receipt_configured_by_user_id`, `calculated_charge_amount`, `override_charge_amount`, `price_overridden`, `price_overridden_by_user_id`, `price_overridden_at`, `price_override_approved`, `price_override_approved_by_user_id`, `price_override_approved_at`, `awaiting_price_override_approval` |
| **Casts** | `quantity_requested` → integer, `quantity_approved` → integer, `is_trusted_transfer` → boolean, various datetime fields, `charge_applied` → boolean, `charge_amount` → decimal:2, price override fields |
| **Appends** | `effective_transfer_type` |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `sourceLocation()` | `belongsTo` | `Location` |
| `destinationLocation()` | `belongsTo` | `Location` |
| `requestedBy()` | `belongsTo` | `User` |
| `approvedBy()` | `belongsTo` | `User` |
| `senderApprovedBy()` | `belongsTo` | `User` |
| `receiverApprovedBy()` | `belongsTo` | `User` |
| `priceOverriddenBy()` | `belongsTo` | `User` |
| `priceOverrideApprovedBy()` | `belongsTo` | `User` |
| `trustRelationshipTransaction()` | `belongsTo` | `TrustRelationshipTransaction` |
| `transferItems()` | `hasMany` | `TransferItem` |

**Scopes:** `pending`, `approved`, `completed`, `forLocation(id)`, `loans`, `overdueLoans`, `awaitingPairing`, `byJoinToken(token)`.

**Notable methods:** `isPending()`, `isApproved()`, `isCompleted()`, `isLoan()`, `isAdHoc()`, `isJoinTokenValid()`, `isSenderApproved()`, `isReceiverApproved()`, `isBothPartiesApproved()`, `isAwaitingPairing()`, `generateJoinToken()`, `getJoinUrl()`, `hasReceiptConfiguration()`, `canAutoComplete()`, `calculateTotalValue()`, `isReceiverInitiated()`, `getEffectiveChargeAmount()`, `isPriceOverridden()`, `needsPriceOverrideApproval()`, `hasMixedTypes()`, `hasLoanItems()`, `hasPermanentItems()`.

---

### TransferItem

| Attribute | Detail |
| --- | --- |
| **Table** | `transfer_items` |
| **Traits** | `HasFactory` |
| **Fillable** | `transfer_id`, `source_item_id`, `destination_item_id`, `quantity`, `quantity_approved`, `merged`, `source_item_name`, `destination_item_name`, `transfer_type`, `expected_return_at`, `actual_return_at`, `completion_option`, `merge_with_item_id`, `new_item_name`, `new_item_sku`, `new_item_price`, `new_item_notes`, `receipt_configured_at` |
| **Casts** | `quantity` → integer, `quantity_approved` → integer, `merged` → boolean, `new_item_price` → decimal:2, datetime fields |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `transfer()` | `belongsTo` | `Transfer` |
| `sourceItem()` | `belongsTo` | `Item` |
| `destinationItem()` | `belongsTo` | `Item` |
| `mergeWithItem()` | `belongsTo` | `Item` |
| `checkout()` | `hasOne` | `ItemCheckout` |

**Notable methods:** `isMerged()`, `hasReceiptConfiguration()`, `isLoan()`, `isPermanent()`, `isOverdue()`, `isReturned()`, `isReadyForCompletion()`.

---

### ItemCheckout

| Attribute | Detail |
| --- | --- |
| **Table** | `item_checkouts` |
| **Traits** | `HasFactory` |
| **Fillable** | `item_id`, `user_id`, `borrowing_location_id`, `transfer_item_id`, `quantity`, `checked_out_at`, `expected_return_at`, `returned_at`, `notes`, `is_tracking_only`, `overdue_notification_sent_at` |
| **Casts** | `quantity` → integer, datetime fields, `is_tracking_only` → boolean |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `item()` | `belongsTo` | `Item` |
| `user()` | `belongsTo` | `User` |
| `borrowingLocation()` | `belongsTo` | `Location` |
| `transferItem()` | `belongsTo` | `TransferItem` |

**Scopes:** `active`, `overdue`, `loanTransfers`, `affectsQuantity`, `trackingOnly`, `crossLocation`.

**Notable methods:** `isOverdue()`, `isActive()`, `markAsReturned()`, `isLoanTransfer()`, `isCrossLocationCheckout()`, `isLocationLoan()`, `isTrackingOnly()`.

---

### ItemHistory

| Attribute | Detail |
| --- | --- |
| **Table** | `item_history` (custom table name) |
| **Traits** | `HasFactory` |
| **Timestamps** | `created_at` only (`UPDATED_AT = null`) |
| **Fillable** | `item_id`, `location_id`, `event_type`, `user_id`, `quantity_change`, `notes`, `metadata` |
| **Casts** | `quantity_change` → integer, `metadata` → array |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `item()` | `belongsTo` | `Item` |
| `location()` | `belongsTo` | `Location` |
| `user()` | `belongsTo` | `User` |

**Scopes:** `forItem(id)`, `forLocation(id)`, `byEventType(type)`.

**Notable methods:** `log(item, eventType, user, quantityChange, notes, metadata)` (static factory).

---

### ItemImportSession

| Attribute | Detail |
| --- | --- |
| **Table** | `item_import_sessions` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `user_id`, `file_path`, `file_name`, `file_size`, `status`, `column_mappings`, `validation_results`, `merge_decisions`, `parsed_data`, `total_rows`, `valid_rows`, `invalid_rows`, `created_count`, `updated_count`, `failed_count`, `error_log`, `completed_at` |
| **Casts** | JSON arrays: `column_mappings`, `validation_results`, `merge_decisions`, `parsed_data`, `error_log`; integer counters; `completed_at` → datetime |
| **Statuses** | `uploaded`, `parsed`, `mapped`, `validated`, `completed`, `failed` |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `user()` | `belongsTo` | `User` |

**Notable methods:** `markAsParsed()`, `markAsMapped()`.

---

### Vendor

| Attribute | Detail |
| --- | --- |
| **Table** | `vendors` |
| **Traits** | `HasFactory` |
| **Fillable** | `name`, `customer_service_email`, `customer_service_phone`, `sales_email`, `sales_phone`, `website`, `url_product_pattern`, `location_id`, `is_global`, `created_by_user_id`, `global_approval_status`, `global_approval_requested_at`, `global_approval_reviewed_by`, `global_approval_reviewed_at`, `global_approval_notes` |
| **Casts** | `is_global` → boolean, datetime fields |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `createdBy()` | `belongsTo` | `User` |
| `locationNotes()` | `hasMany` | `LocationVendorNote` |
| `contacts()` | `hasMany` | `VendorContact` |
| `globalApprovalReviewedBy()` | `belongsTo` | `User` |
| `items()` | `belongsToMany` | `Item` (via `item_vendor`, pivot: `item_number`, `vendor_sku`, `product_link`, `preference`) |

**Scopes:** `global`, `forLocation(id)`, `pendingGlobalApproval`.

**Notable methods:** `isGlobal()`, `isLocal()`, `hasPendingGlobalApproval()`, `approveGlobalStatus(reviewer)`, `rejectGlobalStatus(reviewer)`, `noteForLocation(id)`, `contactsForLocation(id)`, `validationRules()`.

---

### VendorContact

| Attribute | Detail |
| --- | --- |
| **Table** | `vendor_contacts` |
| **Fillable** | `location_id`, `vendor_id`, `contact_name`, `contact_role`, `contact_email`, `contact_phone`, `notes` |

**Relationships:** `location()` → Location, `vendor()` → Vendor.

---

### LocationVendorNote

| Attribute | Detail |
| --- | --- |
| **Table** | `location_vendor_notes` |
| **Fillable** | `location_id`, `vendor_id`, `notes` |

**Relationships:** `location()` → Location, `vendor()` → Vendor.

---

### LocationContact

| Attribute | Detail |
| --- | --- |
| **Table** | `location_contacts` |
| **Fillable** | `location_id`, `name`, `role`, `email`, `phone`, `notes`, `display_to_trusted` |
| **Casts** | `display_to_trusted` → boolean |

**Relationships:** `location()` → Location.

---

### PurchaseOrder

| Attribute | Detail |
| --- | --- |
| **Table** | `purchase_orders` |
| **Traits** | `HasFactory`, `SoftDeletes` |
| **Fillable** | `location_id`, `vendor_id`, `order_number`, `vendor_order_number`, `status`, `tracking_number`, `order_date`, `expected_delivery_date`, `notes`, `confirmation_file_path`, `ordered_by` |
| **Casts** | `order_date` → date, `expected_delivery_date` → date |
| **Statuses** | `draft`, `ordered`, `partially_received`, `received`, `cancelled` |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `location()` | `belongsTo` | `Location` |
| `vendor()` | `belongsTo` | `Vendor` |
| `orderedBy()` | `belongsTo` | `User` |
| `items()` | `hasMany` | `PurchaseOrderItem` |
| `subscribers()` | `belongsToMany` | `User` (via `purchase_order_subscriptions`) |

**Notable methods:** `generateOrderNumber(locationId)`, `isFullyReceived()`, `isPartiallyReceived()`, `updateStatus()`, `getTotalItemsAttribute()`, `getTotalCostAttribute()`.

---

### PurchaseOrderItem

| Attribute | Detail |
| --- | --- |
| **Table** | `purchase_order_items` |
| **Traits** | `HasFactory` |
| **Fillable** | `purchase_order_id`, `item_id`, `item_name`, `quantity_ordered`, `quantity_received`, `unit_cost`, `notes`, `shopping_list_item_id` |
| **Casts** | `quantity_ordered` → integer, `quantity_received` → integer, `unit_cost` → decimal:2 |

**Relationships:** `purchaseOrder()` → PurchaseOrder, `item()` → Item, `shoppingListItem()` → ShoppingListItem.

**Notable methods:** `getRemainingQuantityAttribute()`, `isFullyReceived()`.

---

### PurchaseOrderSubscription

| Attribute | Detail |
| --- | --- |
| **Table** | `purchase_order_subscriptions` |
| **Fillable** | `purchase_order_id`, `user_id` |

**Relationships:** `purchaseOrder()` → PurchaseOrder, `user()` → User.

---

### ShoppingListItem

| Attribute | Detail |
| --- | --- |
| **Table** | `shopping_list_items` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `item_id`, `item_name`, `quantity`, `notes`, `product_url`, `needed_by`, `vendor_id`, `added_by`, `import_session_id`, `bom_sku`, `bom_description` |
| **Casts** | `quantity` → integer, `needed_by` → date |

**Relationships:** `location()` → Location, `item()` → Item, `vendor()` → Vendor, `addedBy()` → User.

---

### AccessRequest

| Attribute | Detail |
| --- | --- |
| **Table** | `access_requests` |
| **Traits** | `HasFactory` |
| **Fillable** | `user_id`, `location_id`, `status`, `message`, `responded_by`, `responded_at` |
| **Casts** | `responded_at` → datetime |

**Relationships:** `user()` → User, `location()` → Location, `responder()` → User.

**Scopes:** `pending`, `approved`, `rejected`.

**Notable methods:** `approve(responder)`, `reject(responder)`.

---

### TrustRelationship

| Attribute | Detail |
| --- | --- |
| **Table** | `trust_relationships` |
| **Traits** | `HasFactory` |
| **Fillable** | `requester_location_id`, `requested_location_id`, `invitation_token_id`, `status`, `requested_at`, `responded_at`, `revoked_at`, `revoked_by_location_id`, `requester_charge_setting`, `requested_charge_setting`, `requester_auto_approve_incoming`, `requested_auto_approve_incoming`, `requester_allow_inventory_browsing`, `requested_allow_inventory_browsing`, `notes`, `emergency_override` |
| **Casts** | datetime fields, `balance` → decimal:2, `emergency_override` → boolean, auto-approve and browsing booleans |
| **Note** | `balance` excluded from `$fillable` intentionally — only modifiable through `credit()` / `debit()` |

**Relationships:**

| Method | Type | Target |
| --- | --- | --- |
| `requesterLocation()` | `belongsTo` | `Location` |
| `requestedLocation()` | `belongsTo` | `Location` |
| `revokedByLocation()` | `belongsTo` | `Location` |
| `invitationToken()` | `belongsTo` | `TrustRelationshipInvitationToken` |
| `transactions()` | `hasMany` | `TrustRelationshipTransaction` |
| `balanceAdjustmentRequests()` | `hasMany` | `TrustBalanceAdjustmentRequest` |

**Scopes:** `pending`, `approved`, `active` (approved + not revoked).

**Notable methods:** `approve(settings)`, `reject()`, `revoke(location)`, `getBalanceForLocation(id)`, `credit(amount, user, location, description, transfer?)`, `debit(amount, user, location, description)` (both use DB transactions + row locking), `getChargeSettingForSender(id)`, `isActive()`, `allowsInventoryBrowsingBy(id)`, `logAudit()`, `generateSettingsChangeNotes()`.

---

### TrustRelationshipTransaction

| Attribute | Detail |
| --- | --- |
| **Table** | `trust_relationship_transactions` |
| **Traits** | `HasFactory` |
| **Timestamps** | `created_at` only |
| **Fillable** | `trust_relationship_id`, `amount`, `type`, `balance_after`, `description`, `transfer_id`, `performed_by_user_id`, `performed_by_location_id` |
| **Casts** | `amount` → decimal:2, `balance_after` → decimal:2 |
| **Types** | `credit`, `debit`, `transfer_charge`, `audit` |

**Relationships:** `trustRelationship()` → TrustRelationship, `transfer()` → Transfer, `performedBy()` → User, `performedByLocation()` → Location.

**Team finances:** `TrustFinanceRecorder` is the only code that writes finance transactions for trust money. Every row on a relationship with The REFINERY goes through it: one transaction per permanent transfer line (linked to the `TransferItem`), or one per balance adjustment (linked to this row). Code that calls `credit()`/`debit()` must then call `record($row)`, or `recordTransfer($transfer)`, in the same DB transaction. Returned transfers are recorded as negative amounts, and uncharged ones as $0.

---

### TrustRelationshipInvitationToken

| Attribute | Detail |
| --- | --- |
| **Table** | `trust_relationship_invitation_tokens` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `token`, `created_by_user_id`, `expires_at`, `max_uses`, `uses_count`, `is_active` |
| **Casts** | `expires_at` → datetime, integer counts, `is_active` → boolean |

**Relationships:** `location()` → Location, `createdBy()` → User, `trustRelationships()` → hasMany TrustRelationship.

**Notable methods:** `generateToken()`, `isValid()`, `getInvalidReason()`.

---

### TrustBalanceAdjustmentRequest

| Attribute | Detail |
| --- | --- |
| **Table** | `trust_balance_adjustment_requests` |
| **Traits** | `HasFactory` |
| **Fillable** | `trust_relationship_id`, `amount`, `type`, `description`, `requested_by_user_id`, `requested_by_location_id`, `status`, `responded_by_user_id`, `responded_at` |
| **Casts** | `amount` → decimal:2, `responded_at` → datetime |

**Relationships:** `trustRelationship()` → TrustRelationship, `requestedByUser()` → User, `requestedByLocation()` → Location, `respondedByUser()` → User.

**Scopes:** `pending`, `approved`, `rejected`.

**Notable methods:** `getCounterpartyLocation()`, `approve(user)`, `reject(user)`.

---

### LocationJoinToken

| Attribute | Detail |
| --- | --- |
| **Table** | `location_join_tokens` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `token`, `created_by_user_id`, `expires_at`, `max_uses`, `uses_count`, `default_role`, `is_active` |
| **Casts** | `expires_at` → datetime, integer counts, `is_active` → boolean |

**Relationships:** `location()` → Location, `createdBy()` → User.

**Notable methods:** `generateToken()`, `isValid()`, `incrementUses()`, `deactivate()`.

---

### LocationPendingJoin

| Attribute | Detail |
| --- | --- |
| **Table** | `location_pending_joins` |
| **Traits** | `HasFactory` |
| **Fillable** | `location_id`, `join_token_id`, `type`, `email`, `token`, `invited_by_user_id`, `user_id`, `status`, `role`, `custom_message`, `expires_at`, `responded_at`, `responded_by_user_id` |
| **Casts** | `expires_at` → datetime, `responded_at` → datetime |

**Relationships:** `location()` → Location, `invitedBy()` → User, `user()` → User, `joinToken()` → LocationJoinToken, `respondedBy()` → User.

**Notable methods:** `generateToken()`, `isValid()`, `accept(user)`.

---

### LocationMemberAuditLog

| Attribute | Detail |
| --- | --- |
| **Table** | `location_member_audit_logs` |
| **Traits** | `HasFactory` |
| **Timestamps** | Manual (`$timestamps = false`, `created_at` in fillable) |
| **Fillable** | `location_id`, `target_user_id`, `actor_user_id`, `action`, `old_value`, `new_value`, `metadata`, `created_at` |
| **Casts** | `old_value` → array, `new_value` → array, `metadata` → array |

**Relationships:** `location()` → Location, `targetUser()` → User, `actorUser()` → User.

**Notable methods:** `log(location, actor, action, target?, oldValue?, newValue?, metadata?)` (static), `getActionDescription()`.

---

### NotificationPreference

| Attribute | Detail |
| --- | --- |
| **Table** | `notification_preferences` |
| **Fillable** | `user_id`, `location_id`, `notification_type`, `email_enabled`, `in_app_enabled` |
| **Casts** | `email_enabled` → boolean, `in_app_enabled` → boolean |

**Relationships:** `user()` → User, `location()` → Location.

**Notable methods:** `shouldNotify(user, type, location?, channel)` (static) — checks location-specific then global preference, defaults to enabled.

---

## Route Structure

### Web Routes (`routes/web.php`)

**Middleware:** `auth`, `verified` applied to all authenticated routes.

| Route Group | Prefix / Pattern | Middleware | Description |
| --- | --- | --- | --- |
| **Public** | `/` | — | Redirects to `/login`, or `/dashboard` when signed in |
| **Public** | `/transfers/join/{token}` | — | Public transfer join page |
| **Dashboard** | `/dashboard` | `auth`, `verified` | Main dashboard |
| **Profile** | `/profile` | `auth`, `verified` | User profile CRUD |
| **Global Search** | `/search/items` | `auth`, `verified` | Cross-location item search |
| **Product Scraper** | `/api/scrape-product` | `auth`, `verified`, `throttle:10,1` | Product URL scraping |
| **Locations** | `/locations` | `auth`, `verified` | Full resource CRUD |
| **Location Favorites** | `/locations/{location}/favorite` | `auth`, `verified` | Favorite/unfavorite |
| **Location Users** | `/locations/{location}/users` | `auth`, `verified` | Member management, suspend/unsuspend, pending join approve/reject |
| **Location Join Links** | `/locations/{location}/join-links` | `auth`, `verified` | Create/delete join tokens |
| **Location Invitations** | `/locations/{location}/invitations` | `auth`, `verified` | Send/accept invitations |
| **Access Requests** | `/locations/{location}/access-requests` | `auth`, `verified` | Request/approve/reject access |
| **Trust Relationships** | `/locations/{location}/trust-relationships` | `auth`, `verified` | View trust relationships |
| **Trust (rate-limited)** | Trust requests, invitations, accounts, balance adjustments | `auth`, `verified`, `throttle:30,1` | Sensitive trust operations |
| **Trust Invitations** | `/trust-invitations/{token}` | `auth`, `verified` | View/request trust via token |
| **Trusted Inventory** | `/trusted-inventory/{trustedLocation}` | `auth`, `verified` | Browse trusted location inventory |
| **Categories** | `/locations/{location}/categories` | `auth`, `verified` | Full CRUD + reorder + move |
| **Vendors (GET)** | `/vendors`, `/locations/{location}/vendors` | `auth`, `verified` | View vendors |
| **Vendors (mutate)** | Vendor CRUD, notes, contacts | `auth`, `verified`, `throttle:30,1` | Vendor management |
| **Location Contacts** | `/locations/{location}/contacts` | `auth`, `verified`, `throttle:30,1` | Contact CRUD |
| **Storage Locations** | `/locations/{location}/storage-locations` | `auth`, `verified` | CRUD + reorder + mode |
| **Item Import** | `/locations/{location}/items/import` | `auth`, `verified` | Multi-step CSV/XLSX import |
| **Items** | `/locations/{location}/items` | `auth`, `verified` | Full CRUD + adjust + photo upload + search + export |
| **Bulk Inventory** | `/locations/{location}/items/inventory` | `auth`, `verified` | Manager-only inventory count workflow |
| **Checkouts** | `/locations/{location}/checkouts` | `auth`, `verified` | Checkout/checkin items |
| **Shopping List** | `/locations/{location}/shopping-list` | `auth`, `verified`, `throttle:60,1` | Shopping list CRUD + BOM import |
| **Purchase Orders** | `/locations/{location}/purchase-orders` | `auth`, `verified`, `throttle:30,1` | Full PO lifecycle (create → receive → unreceive) + subscriptions |
| **Transfers (GET)** | `/locations/{location}/transfers` | `auth`, `verified` | View transfers, configure receipt, export PDF |
| **Transfers (mutate)** | Transfer CRUD + approve/reject/cancel/complete/return | `auth`, `verified`, `throttle:60,1` | Transfer operations |
| **Notifications** | `/notifications` | `auth`, `verified` | View/mark-read/delete |
| **Notification Prefs** | `/notification-preferences` | `auth`, `verified` | View/update preferences |
| **Admin** | `/admin/*` | `auth`, `verified`, `admin` | Global vendor approval management |

### API Routes (`routes/api.php`)

| Route | Middleware | Description |
| --- | --- | --- |
| `GET /api/user` | `auth:sanctum` | Get authenticated user |
| `POST /api/scrape-product` | `auth`, `throttle:10,1` | Product URL scraper |
| `GET /api/inventory/search` | `auth` | Inventory search (for BOM import) |
| `GET /api/inventory/find-by-sku` | `auth` | Find item by SKU |

---

## Services

### TransferService
Complex transfer business logic extracted from `TransferController`:
- `findActiveTrustRelationship(location1, location2)` — finds approved, non-revoked trust relationship
- `applyTrustCharge(transfer, user, amount)` — applies financial charge on completed transfers
- `validateTransferCompletion(transfer)` — checks sufficient inventory for all items
- `calculateTransferValue(transfer)` — sums item prices × quantities
- `logTransferHistory(transferItem, action, user, notes, metadata)` — creates ItemHistory entries

### ItemImportService
Multi-step CSV/XLSX import pipeline (~2100 lines):
- Parses CSV and Excel files
- Supports 15+ importable fields (name, sku, price, cost, quantity, categories, vendor info, etc.)
- Column mapping with auto-suggestion
- Validation with detailed error reporting
- Merge detection for existing items
- Unicode normalization for cross-platform compatibility
- Max 10,000 rows, 5 MB file limit

### ProductScraperService
Scrapes product info from vendor URLs (~537 lines):
- Validates URLs against vendor whitelist
- Platform detection: Shopify, BigCommerce, Schema.org/JSON-LD (WooCommerce, Magento)
- Extracts product name, price, SKU, description, images

### FilterMetadataService
Computes progressive filter options (~368 lines):
- Dynamically calculates available categories, vendors, storage locations, and custom field options based on current filter state
- Enables "narrow as you filter" UX

### BomImportService
Bulk Bill-of-Materials import into shopping lists:
- Creates shopping list items in a DB transaction
- Assigns import session UUIDs for grouping

### SearchSynonymService
Expands search terms with measurement unit synonyms (~209 lines):
- Maps abbreviations: inch ↔ in ↔ inches, lb ↔ lbs ↔ pound, mm ↔ millimeter, etc.
- Covers length, weight, volume, temperature, angle, and other unit categories

### NotificationErrorMonitor
Monitors notification delivery failures (~158 lines):
- Queries `failed_jobs` table for notification failures
- Groups failure stats by notification type
- Health check: failure rate, pending queue depth, queue latency

### UnicodeNormalizer
Normalizes strings for import comparison (~161 lines):
- NFC Unicode normalization
- Curly/smart → straight quote conversion
- Various whitespace normalization (NBSP, thin space, etc.)
- Dash/hyphen normalization
- Zero-width character removal

---

## Support Classes

### FractionParser
Parses fractional number notation to floats:
- Simple fractions: `3/4`, `1/2`
- Mixed numbers: `1-1/4`, `2 1/2`
- Decimals and integers
- Negative values

---

## Observers

### CategoryObserver
Clears `location.{id}.categories.hierarchy` cache on Category create/update/delete.

### StorageLocationObserver
Clears `location.{id}.storage_locations.tree` cache on StorageLocation create/update/delete.

---

## Middleware

| Middleware | Alias | Purpose |
| --- | --- | --- |
| `HandleInertiaRequests` | (Inertia) | Shares auth user, locations list, trusted locations, unread notification count, flash messages to all Inertia responses |
| `EnsureUserIsAdmin` | `admin` | Aborts 403 if user is not a global system admin |
| `CheckLocationSuspension` | — | Redirects suspended users away from location routes; global admins bypass |
| `EnsureDatabaseConnection` | — | Pings DB before each request, auto-reconnects on "MySQL gone away" errors |
| `LogSlowRequests` | — | Logs requests taking > 3 seconds with URL, duration, memory usage |
| `TrustProxies` | — | Trusts only the proxies in `TRUSTED_PROXIES` (`config/trustedproxy.php`); none by default. Outside `local`, absolute URLs are always built from `APP_URL` (`AppServiceProvider`) |

---

## Console Commands

### Scheduled / Recurring

| Command | Purpose |
| --- | --- |
| `GenerateLowStockNotifications` | Immediate low-stock alerts to inventory managers |
| `GenerateWeeklyLowStockSummary` | Weekly digest of all low-stock items per location |
| `GenerateDailyShoppingListSummary` | Daily shopping list digest to inventory managers |
| `GenerateOverdueCheckoutNotifications` | Alerts for overdue item checkouts |

### Data Fixes / Maintenance

| Command | Purpose |
| --- | --- |
| `BackfillTransferNumbersInHistory` | Backfills transfer numbers into existing history records |
| `FixApprovedTransferInventory` | Repairs inventory for approved transfers |
| `FixCancelledTransferInventory` | Repairs inventory for cancelled transfers |
| `FixDuplicateTrustCharges` | Removes duplicate trust charges |
| `FixMissingTrustCharges` | Adds missing trust charges |
| `FixNotificationUrls` | Fixes notification URLs |
| `RunFixDuplicateChargesOnce` | One-time run wrapper |
| `RunFixMissingChargesOnce` | One-time run wrapper |
| `MigrateTrustAccountsData` | Migrates trust accounts to new schema |
| `RollbackTrustAccountsData` | Rollback for trust accounts migration |

### Diagnostics

| Command | Purpose |
| --- | --- |
| `CheckDatabaseHealth` | Verifies database connectivity |
| `DiagnoseCancelledTransferInventory` | Diagnoses cancelled transfer inventory issues |
| `DebugCustomFields` | Inspects custom field data |
| `DebugTrustBrowsing` | Inspects trust browsing permissions |
| `SendTestNotification` | Sends a test notification |
| `TestCommand` | General test/debug command |

---

## Notifications

| Notification Class | Trigger |
| --- | --- |
| `AccessRequestNotification` | User requests access to a location |
| `CheckoutOverdueNotification` | Item checkout is past due date |
| `DailyShoppingListSummaryNotification` | Daily shopping list digest |
| `GlobalVendorApprovedNotification` | Admin approves global vendor request |
| `GlobalVendorRejectedNotification` | Admin rejects global vendor request |
| `GlobalVendorRequestNotification` | User requests vendor be made global |
| `LocationJoinRequestNotification` | User requests to join via link |
| `LocationMemberInvitationNotification` | User is invited to a location |
| `LowStockNotification` | Item drops below restock threshold |
| `PurchaseOrderItemsReceivedNotification` | PO items are received |
| `PurchaseOrderItemsUnreceivedNotification` | PO items are un-received |
| `ShoppingListItemOrderedNotification` | Shopping list item is ordered |
| `TransferApprovedNotification` | Transfer is approved |
| `TransferRejectedNotification` | Transfer is rejected |
| `TransferRequestNotification` | New transfer request |
| `TrustBalanceAdjustmentApprovedNotification` | Balance adjustment approved |
| `TrustBalanceAdjustmentRejectedNotification` | Balance adjustment rejected |
| `TrustBalanceAdjustmentRequestNotification` | Balance adjustment requested |
| `TrustRequestNotification` | New trust relationship request |
| `UrgentShoppingListItemNotification` | Urgent shopping list item |
| `WeeklyLowStockSummaryNotification` | Weekly low-stock digest |

---

## Policies

| Policy | Model | Purpose |
| --- | --- | --- |
| `LocationPolicy` | `Location` | Authorization for location-level actions |
| `ItemCheckoutPolicy` | `ItemCheckout` | Authorization for checkout/checkin operations |

---

## Controllers

| Controller | Domain |
| --- | --- |
| `DashboardController` | Dashboard page |
| `ProfileController` | User profile management |
| `LocationController` | Location CRUD |
| `LocationUserController` | Location member management |
| `LocationJoinController` | Join links + join flow |
| `LocationMemberInvitationController` | Email invitations |
| `LocationFavoriteController` | Location favorites |
| `LocationContactController` | Location contact management |
| `LocationVendorNoteController` | Per-location vendor notes |
| `AccessRequestController` | Access request workflow |
| `CategoryController` | Category CRUD + hierarchy |
| `StorageLocationController` | Storage location CRUD + hierarchy |
| `ItemController` | Item CRUD + adjust + search + export + photo |
| `ItemCheckoutController` | Checkout/checkin workflow |
| `ItemImportController` | Multi-step import wizard |
| `ShoppingListController` | Shopping list CRUD + BOM import |
| `PurchaseOrderController` | Full PO lifecycle |
| `TransferController` | Transfer lifecycle (create → approve → complete → return) |
| `VendorController` | Vendor CRUD (local + global) |
| `VendorContactController` | Vendor contact CRUD |
| `TrustRelationshipController` | Trust relationship lifecycle |
| `TrustInvitationController` | Trust invitation via token |
| `TrustInvitationTokenController` | Trust invitation token management |
| `TrustAccountController` | Trust relationship settings (balances change only through adjustment requests) |
| `TrustBalanceAdjustmentRequestController` | Balance adjustment request workflow |
| `TrustedInventoryController` | Browse trusted location inventory |
| `NotificationController` | Notification list/read/delete |
| `NotificationPreferenceController` | Notification preferences |
| `GlobalItemSearchController` | Cross-location item search |
| **Admin/** `GlobalVendorApprovalController` | Admin: global vendor approval |
| **Api/** `ProductScraperController` | API: product URL scraping |
| **Api/** `InventorySearchController` | API: inventory search for BOM |

---

## Frontend Architecture

**Framework:** Vue 3 (Composition API) + TypeScript + Inertia.js + Tailwind CSS

### Layouts

| File | Purpose |
| --- | --- |
| `AuthenticatedLayout.vue` | Main app shell with navigation, location switcher, notifications |
| `GuestLayout.vue` | Minimal layout for login/register pages |

### Pages

```
Pages/
├── Dashboard.vue                        # Main dashboard
├── Admin/
│   └── GlobalVendorRequests/Index.vue   # Admin: global vendor approvals
├── Auth/
│   ├── ConfirmPassword.vue
│   ├── ForgotPassword.vue
│   ├── InviteOnly.vue                   # /register without a valid invitation
│   ├── JoinLink.vue                     # A team's join link, opened signed out
│   ├── Login.vue
│   ├── Register.vue                     # Needs an invitation or join link
│   ├── ResetPassword.vue
│   └── VerifyEmail.vue
├── Locations/
│   ├── Index.vue                        # Location list
│   ├── Create.vue                       # Create location
│   ├── Edit.vue                         # Edit location
│   ├── Show.vue                         # Location dashboard
│   ├── Join.vue                         # Join via token
│   ├── Invitation.vue                   # Accept invitation
│   ├── AccessRequests/Index.vue         # Access request management
│   ├── Categories/
│   │   ├── Index.vue                    # Category tree
│   │   ├── Create.vue
│   │   ├── Edit.vue
│   │   └── Show.vue
│   ├── Checkouts/Index.vue              # Checkout management
│   ├── Items/
│   │   ├── Index.vue                    # Item inventory list
│   │   ├── Inventory.vue                # Bulk inventory count workflow
│   │   ├── Create.vue
│   │   ├── Edit.vue
│   │   ├── Show.vue
│   │   └── Import/
│   │       ├── Index.vue                # Import wizard container
│   │       └── Steps/
│   │           ├── UploadStep.vue
│   │           ├── MapColumnsStep.vue
│   │           ├── ValidateStep.vue
│   │           ├── PreviewStep.vue
│   │           └── CompleteStep.vue
│   ├── PurchaseOrders/
│   │   ├── Index.vue
│   │   ├── Create.vue
│   │   ├── Edit.vue
│   │   ├── Show.vue
│   │   ├── Receive.vue
│   │   └── Unreceive.vue
│   ├── ShoppingList/Index.vue           # Shopping list + BOM import
│   ├── StorageLocations/Index.vue       # Storage location tree
│   ├── Transfers/
│   │   ├── Index.vue                    # Transfer list
│   │   ├── Create.vue                   # Multi-item transfer creation
│   │   ├── Show.vue                     # Transfer detail + actions
│   │   ├── Join.vue                     # Join ad-hoc transfer
│   │   └── ConfigureReceipt.vue         # Pre-configure receipt items
│   ├── Trust/
│   │   ├── Index.vue                    # Trust relationships list
│   │   ├── Show.vue                     # Trust detail + ledger
│   │   └── Requests.vue                 # Pending trust requests
│   ├── Users/
│   │   ├── Index.vue                    # Member management
│   │   └── Create.vue                   # Add member
│   ├── VendorRelationships/Index.vue    # Vendor relationship view
│   └── Vendors/Index.vue               # Location vendor list
├── Notifications/
│   ├── Index.vue                        # Notification center
│   └── Preferences.vue                  # Notification preferences
├── Profile/
│   ├── Edit.vue
│   └── Partials/
│       ├── DeleteUserForm.vue
│       ├── UpdatePasswordForm.vue
│       └── UpdateProfileInformationForm.vue
├── Transfers/
│   └── JoinByToken.vue                  # Public transfer join page
├── Trust/
│   └── Invitation.vue                   # Trust invitation acceptance
├── TrustedInventory/
│   └── Index.vue                        # Browse trusted location items
└── Vendors/
    ├── Index.vue                        # Global vendor list
    ├── Create.vue
    ├── Edit.vue
    └── Show.vue
```

### Components

| Component | Purpose |
| --- | --- |
| `ApplicationLogo.vue` | App logo |
| `AutocompleteInput.vue` | Generic autocomplete input |
| `BackButton.vue` | Navigation back button |
| `BarcodeScanner.vue` | Camera-based barcode/QR scanner |
| `BomImportModal.vue` | Bill-of-Materials import dialog |
| `CategoryTreeItem.vue` | Recursive category tree node |
| `CategoryTreeSelect.vue` | Category tree multi-select |
| `Checkbox.vue` | Styled checkbox |
| `CreateVendorModal.vue` | Quick vendor creation dialog |
| `CustomFieldBuilder.vue` | Dynamic custom field definition builder |
| `CustomFieldInput.vue` | Custom field value input renderer |
| `DangerButton.vue` | Red action button |
| `Dropdown.vue` | Dropdown menu container |
| `DropdownLink.vue` | Dropdown menu item |
| `FlashMessages.vue` | Flash message toast display |
| `GlobalItemSearch.vue` | Cross-location item search bar |
| `HelpPanel.vue` | Contextual help panel |
| `InputError.vue` | Form validation error display |
| `InputLabel.vue` | Form input label |
| `ItemAutocomplete.vue` | Item search autocomplete |
| `LocationNavigationDropdown.vue` | Location switcher dropdown |
| `Modal.vue` | Modal dialog |
| `NavLink.vue` | Navigation link |
| `PasswordRequirements.vue` | Password strength indicator |
| `PrimaryButton.vue` | Primary action button |
| `PullToRefresh.vue` | Mobile pull-to-refresh |
| `ResponsiveLocationNavigation.vue` | Mobile location navigation |
| `ResponsiveNavLink.vue` | Mobile nav link |
| `SearchableSelect.vue` | Searchable dropdown select |
| `SecondaryButton.vue` | Secondary action button |
| `StorageLocationInput.vue` | Storage location picker |
| `TextInput.vue` | Styled text input |
| `Toast.vue` | Toast notification |
| `UrlPatternBuilder.vue` | Vendor URL pattern builder |
| `VendorPreferenceButtons.vue` | Vendor preference toggle |
| `VendorSelectWithCreate.vue` | Vendor select with inline creation |

### Composables

| File | Purpose |
| --- | --- |
| `useHelp.ts` | Contextual help system state |
| `useProductScraper.ts` | Product scraper API integration |

### Utils

| File | Purpose |
| --- | --- |
| `cartUtils.ts` | Transfer cart state management |
| `fractionUtils.ts` | Fraction parsing (JS mirror of PHP `FractionParser`) |
| `phoneUtils.ts` | Phone number formatting |
| `searchSynonyms.ts` | Search synonym expansion (JS mirror of PHP `SearchSynonymService`) |
| `searchUtils.ts` | Search query utilities |
| `transferDraftUtils.ts` | Transfer draft persistence (localStorage) |
| `vendorUrlParser.ts` | Vendor URL pattern matching/extraction |

Each utility has a corresponding `.test.ts` test file.

### Types

| File | Purpose |
| --- | --- |
| `global.d.ts` | Global TypeScript declarations |
| `import.ts` | Import-related type definitions |
| `index.d.ts` | Shared type definitions |
| `vite-env.d.ts` | Vite environment type declarations |
