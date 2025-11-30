# TIMS - Implementation Plan

## Overview

This document provides a comprehensive, phased implementation plan for the Robotics Team Inventory Management System (TIMS). Each phase builds upon the previous one, with clear task breakdowns, testing requirements, and dependencies.

**Tech Stack:**
- Backend: Laravel 12 with Sail
- Database: MariaDB
- Cache/Queue: Redis
- Frontend: Inertia.js with Vue 3
- API Auth: Laravel Sanctum
- Testing: PHPUnit (Unit/Feature), Playwright (E2E)

---

## Phase 1: Authentication & User Management

### 1.1 Database Migrations
- [ ] `create_users_table` - Extend default with: name, email, password, email_verified_at, avatar, settings (JSON)
- [ ] `create_password_reset_tokens_table` - Default Laravel migration
- [ ] `create_sessions_table` - For database session driver

### 1.2 Models
- [ ] `User` model with:
  - Relationships: locations (belongsToMany), ownedLocations, accessRequests
  - Methods: hasLocationRole(), isOwnerOf(), isAdminOf()
  - Casts: settings as array

### 1.3 Controllers & API Endpoints
- [ ] `AuthController`:
  - POST /auth/register - User registration
  - POST /auth/login - User login
  - POST /auth/logout - User logout
  - POST /auth/forgot-password - Password reset request
  - POST /auth/reset-password - Password reset execution
  - GET /auth/verify-email/{id}/{hash} - Email verification
- [ ] `UserController`:
  - GET /users/me - Get current user profile
  - PATCH /users/me - Update profile
  - DELETE /users/me - Delete account (soft delete)

### 1.4 Frontend Views (Inertia/Vue)
- [ ] `Auth/Login.vue` - Login page
- [ ] `Auth/Register.vue` - Registration page
- [ ] `Auth/ForgotPassword.vue` - Password reset request
- [ ] `Auth/ResetPassword.vue` - Password reset form
- [ ] `Auth/VerifyEmail.vue` - Email verification notice
- [ ] `Profile/Edit.vue` - User profile editing

### 1.5 Business Logic & Services
- [ ] Email verification flow
- [ ] Password reset flow with secure tokens
- [ ] Input validation (FormRequests)

### 1.6 Testing Requirements

#### Unit Tests
- [ ] `UserTest` - Model relationships, attribute casting
- [ ] `UserServiceTest` - Business logic methods

#### Feature Tests
- [ ] `AuthRegistrationTest` - Registration flow, validation
- [ ] `AuthLoginTest` - Login/logout, invalid credentials
- [ ] `PasswordResetTest` - Reset request, token validation, reset execution
- [ ] `EmailVerificationTest` - Verification flow
- [ ] `ProfileTest` - Profile view/update

#### Playwright E2E Tests
- [ ] `auth.spec.ts`:
  - User can register with valid credentials
  - User cannot register with invalid email
  - User can login with correct credentials
  - User cannot login with wrong password
  - User can logout
  - User can reset password via email link
- [ ] `profile.spec.ts`:
  - User can view their profile
  - User can update their name/email
  - User can change their password

### Dependencies
- None (first phase)

---

## Phase 2: Locations & Roles

### 2.1 Database Migrations
- [ ] `create_locations_table`:
  - id, name, description, contact_email, contact_phone
  - balance (decimal), charge_for_transfers (boolean, default true)
  - settings (JSON), deleted_at (soft delete)
- [ ] `create_location_user_table` (pivot):
  - location_id, user_id, role (enum: owner, co_owner, admin, inventory_manager, member)
  - created_at, updated_at
- [ ] `create_access_requests_table`:
  - id, user_id, location_id, status (pending/approved/rejected)
  - message, responded_by, responded_at

### 2.2 Models
- [ ] `Location` model:
  - Relationships: users, owner, coOwners, admins, inventoryManagers, members
  - Relationships: items, categories, vendors, transfers, transactions
  - Methods: addUser(), removeUser(), updateUserRole(), hasUser()
  - Soft deletes enabled
- [ ] `AccessRequest` model:
  - Relationships: user, location, responder
  - Scopes: pending(), approved(), rejected()

### 2.3 Controllers & API Endpoints
- [ ] `LocationController`:
  - POST /locations - Create location (creator becomes owner)
  - GET /locations - List user's accessible locations
  - GET /locations/{id} - Get location details
  - PATCH /locations/{id} - Update location
  - DELETE /locations/{id} - Soft delete location
- [ ] `LocationUserController`:
  - GET /locations/{id}/users - List location users
  - POST /locations/{id}/users - Add user with role
  - PATCH /locations/{id}/users/{userId} - Update user role
  - DELETE /locations/{id}/users/{userId} - Remove user
  - PATCH /locations/{id}/owner - Transfer ownership
- [ ] `AccessRequestController`:
  - POST /locations/{id}/access-requests - Request access
  - GET /locations/{id}/access-requests - List pending requests
  - PATCH /access-requests/{id}/approve - Approve request
  - PATCH /access-requests/{id}/reject - Reject request

### 2.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/Index.vue` - List all user's locations
- [ ] `Locations/Create.vue` - Create new location form
- [ ] `Locations/Show.vue` - Location dashboard/details
- [ ] `Locations/Edit.vue` - Edit location settings
- [ ] `Locations/Users/Index.vue` - Manage location users
- [ ] `Locations/Users/Invite.vue` - Invite/add users
- [ ] `Locations/AccessRequests/Index.vue` - View/manage access requests

### 2.5 Business Logic & Services
- [ ] `LocationPolicy` - Authorization for location actions based on role
- [ ] Role hierarchy: Owner > Co-Owner > Admin > Inventory Manager > Member
- [ ] Permissions matrix implementation
- [ ] Location balance management service

### 2.6 Testing Requirements

#### Unit Tests
- [ ] `LocationTest` - Model relationships, soft delete behavior
- [ ] `AccessRequestTest` - Model relationships, scopes
- [ ] `LocationPolicyTest` - All permission combinations

#### Feature Tests
- [ ] `LocationCrudTest` - Create, read, update, soft delete
- [ ] `LocationUserManagementTest` - Add/remove/update users
- [ ] `OwnershipTransferTest` - Transfer ownership flow
- [ ] `AccessRequestTest` - Request, approve, reject flows
- [ ] `LocationAuthorizationTest` - Role-based access control

#### Playwright E2E Tests
- [ ] `locations.spec.ts`:
  - User can create a new location
  - User becomes owner of created location
  - Owner can edit location details
  - Owner can delete location
  - Owner can view location dashboard
- [ ] `location-users.spec.ts`:
  - Owner can add users with different roles
  - Owner can change user roles
  - Owner can remove users
  - Owner can transfer ownership
  - Co-owner can add/manage users
  - Admin cannot change owner/co-owner roles
- [ ] `access-requests.spec.ts`:
  - User can request access to a location
  - Owner/Co-owner can approve access request
  - Owner/Co-owner can reject access request
  - Approved user appears in location with Member role

### Dependencies
- Phase 1 (Authentication) must be complete

---

## Phase 3: Trust Relationships & Accounts

### 3.1 Database Migrations
- [ ] `create_trust_relationships_table`:
  - id, requester_location_id, requested_location_id
  - status (pending/approved/rejected/revoked)
  - requested_at, responded_at, revoked_at
  - revoked_by_location_id
- [ ] `create_trust_accounts_table`:
  - id, location_id, trusted_location_id
  - balance (decimal), emergency_override (boolean)
  - notes, created_at, updated_at
- [ ] `create_trust_account_transactions_table`:
  - id, trust_account_id, amount, type (credit/debit)
  - description, performed_by_user_id
  - created_at

### 3.2 Models
- [ ] `TrustRelationship` model:
  - Relationships: requesterLocation, requestedLocation, revokedByLocation
  - Scopes: pending(), approved(), active()
  - Methods: approve(), reject(), revoke()
- [ ] `TrustAccount` model:
  - Relationships: location, trustedLocation, transactions
  - Methods: credit(), debit(), hasBalance(), canTransfer()
- [ ] `TrustAccountTransaction` model:
  - Relationships: trustAccount, performedBy

### 3.3 Controllers & API Endpoints
- [ ] `TrustRelationshipController`:
  - POST /locations/{id}/trust-requests - Request trust
  - GET /locations/{id}/trust-relationships - List all trust relationships
  - GET /locations/{id}/trust-requests/pending - List pending incoming requests
  - PATCH /trust-requests/{id}/approve - Approve trust request
  - PATCH /trust-requests/{id}/reject - Reject trust request
  - DELETE /trust-relationships/{id} - Revoke trust
- [ ] `TrustAccountController`:
  - GET /locations/{id}/trust-accounts - List trust accounts
  - GET /locations/{id}/trust-accounts/{trustedLocationId} - Get specific account
  - POST /locations/{id}/trust-accounts/{trustedLocationId}/credit - Add funds
  - POST /locations/{id}/trust-accounts/{trustedLocationId}/debit - Remove funds
  - PATCH /locations/{id}/trust-accounts/{trustedLocationId} - Update settings

### 3.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/Trust/Index.vue` - List trusted locations
- [ ] `Locations/Trust/Requests.vue` - Manage incoming/outgoing requests
- [ ] `Locations/Trust/Accounts.vue` - Manage trust accounts
- [ ] `Locations/Trust/AccountDetail.vue` - View account balance & transactions
- [ ] Components: `TrustStatusBadge.vue`, `AccountBalanceWidget.vue`

### 3.5 Business Logic & Services
- [ ] `TrustRelationshipService`:
  - Mutual trust validation
  - Notification on trust request/approval/rejection/revocation
  - Check for pending transfers before revocation
- [ ] `TrustAccountService`:
  - Balance management with transaction logging
  - Emergency override logic

### 3.6 Testing Requirements

#### Unit Tests
- [ ] `TrustRelationshipTest` - Model relationships, status transitions
- [ ] `TrustAccountTest` - Balance calculations, credit/debit operations
- [ ] `TrustAccountTransactionTest` - Transaction logging

#### Feature Tests
- [ ] `TrustRequestFlowTest` - Request, approve, reject flows
- [ ] `TrustRevocationTest` - Revocation with notifications
- [ ] `TrustAccountManagementTest` - Credit, debit, balance checks
- [ ] `EmergencyOverrideTest` - Override functionality

#### Playwright E2E Tests
- [ ] `trust-relationships.spec.ts`:
  - Location can request trust with another location
  - Location can approve incoming trust request
  - Location can reject incoming trust request
  - Location can revoke existing trust
  - Revocation notifies other location
- [ ] `trust-accounts.spec.ts`:
  - User can view trust account balance
  - User can add funds to trust account
  - User can remove funds from trust account
  - Account transaction history is recorded
  - Emergency override can be toggled

### Dependencies
- Phase 2 (Locations & Roles) must be complete

---

## Phase 4: Categories & Custom Fields

### 4.1 Database Migrations
- [ ] `create_categories_table`:
  - id, location_id, parent_id (nullable, self-referencing)
  - name, description, custom_fields (JSON)
  - sort_order, created_at, updated_at

### 4.2 Models
- [ ] `Category` model:
  - Relationships: location, parent, children, items
  - Methods: getAncestors(), getDescendants(), getFullPath()
  - Custom fields JSON structure: [{name, type, required, options}]

### 4.3 Controllers & API Endpoints
- [ ] `CategoryController`:
  - POST /locations/{id}/categories - Create category
  - GET /locations/{id}/categories - List categories (hierarchical)
  - GET /locations/{id}/categories/{catId} - Get category with custom fields
  - PATCH /locations/{id}/categories/{catId} - Update category
  - DELETE /locations/{id}/categories/{catId} - Delete category
  - PATCH /locations/{id}/categories/{catId}/move - Move in hierarchy

### 4.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/Categories/Index.vue` - Category tree view
- [ ] `Locations/Categories/Create.vue` - Create category form
- [ ] `Locations/Categories/Edit.vue` - Edit category with custom fields builder
- [ ] Components: `CategoryTree.vue`, `CustomFieldBuilder.vue`, `DraggableTree.vue`

### 4.5 Business Logic & Services
- [ ] `CategoryService`:
  - Hierarchy management
  - Custom field validation schema
  - Cascade behavior on deletion (move items or prevent)
- [ ] Custom field types: text, number, select, multiselect, date, boolean

### 4.6 Testing Requirements

#### Unit Tests
- [ ] `CategoryTest` - Hierarchy relationships, ancestry methods
- [ ] `CustomFieldValidationTest` - Field type validation

#### Feature Tests
- [ ] `CategoryCrudTest` - Create, read, update, delete
- [ ] `CategoryHierarchyTest` - Parent/child relationships, moving
- [ ] `CustomFieldsTest` - Adding, editing, removing custom fields

#### Playwright E2E Tests
- [ ] `categories.spec.ts`:
  - User can create a root category
  - User can create a subcategory
  - User can edit category name/description
  - User can add custom fields to category
  - User can reorder categories via drag-and-drop
  - User can delete empty category
  - User cannot delete category with items (or confirmation)

### Dependencies
- Phase 2 (Locations & Roles) must be complete

---

## Phase 5: Vendors & Vendor Relationships

### 5.1 Database Migrations
- [ ] `create_vendors_table`:
  - id, name, website, location_id (nullable - null = global)
  - is_global (boolean), created_by_user_id
  - created_at, updated_at
- [ ] `create_vendor_relationships_table`:
  - id, location_id, vendor_id
  - account_number, discount_rate, payment_terms
  - contact_name, contact_email, contact_phone
  - notes, created_at, updated_at

### 5.2 Models
- [ ] `Vendor` model:
  - Relationships: location (nullable), createdBy, vendorRelationships, items
  - Scopes: global(), forLocation()
- [ ] `VendorRelationship` model:
  - Relationships: location, vendor
  - All fields optional except location_id and vendor_id

### 5.3 Controllers & API Endpoints
- [ ] `VendorController`:
  - POST /vendors - Create vendor (global or local)
  - GET /vendors - List global vendors
  - GET /locations/{id}/vendors - List accessible vendors (global + local)
  - GET /vendors/{vendorId} - Get vendor details
  - PATCH /vendors/{vendorId} - Update vendor
  - DELETE /vendors/{vendorId} - Delete vendor (admin only for global)
- [ ] `VendorRelationshipController`:
  - POST /locations/{id}/vendor-relationships - Create relationship
  - GET /locations/{id}/vendor-relationships - List relationships
  - PATCH /locations/{id}/vendor-relationships/{id} - Update relationship
  - DELETE /locations/{id}/vendor-relationships/{id} - Delete relationship

### 5.4 Frontend Views (Inertia/Vue)
- [ ] `Vendors/Index.vue` - Global vendor list (admin view)
- [ ] `Locations/Vendors/Index.vue` - Location's vendor list
- [ ] `Locations/Vendors/Create.vue` - Add vendor (global/local toggle)
- [ ] `Locations/Vendors/Edit.vue` - Edit vendor
- [ ] `Locations/VendorRelationships/Index.vue` - Manage relationships
- [ ] `Locations/VendorRelationships/Edit.vue` - Edit relationship details

### 5.5 Business Logic & Services
- [ ] `VendorPolicy`:
  - Global vendors: any location admin can create, only admins can delete
  - Local vendors: only that location's admins can manage
- [ ] Vendor dropdown combines global + location vendors

### 5.6 Testing Requirements

#### Unit Tests
- [ ] `VendorTest` - Global vs local scopes, relationships
- [ ] `VendorRelationshipTest` - Model relationships

#### Feature Tests
- [ ] `GlobalVendorTest` - Create, edit, delete global vendors
- [ ] `LocalVendorTest` - Create, edit, delete local vendors
- [ ] `VendorRelationshipTest` - CRUD operations
- [ ] `VendorAuthorizationTest` - Permission checks

#### Playwright E2E Tests
- [ ] `vendors.spec.ts`:
  - Admin can create global vendor
  - Admin can create local vendor
  - Local vendor not visible to other locations
  - Global vendor visible to all locations
  - Admin can edit vendor
  - Admin can delete vendor
- [ ] `vendor-relationships.spec.ts`:
  - User can add vendor relationship
  - User can edit relationship details (account number, etc.)
  - User can remove vendor relationship

### Dependencies
- Phase 2 (Locations & Roles) must be complete

---

## Phase 6: Inventory Items

### 6.1 Database Migrations
- [ ] `create_items_table`:
  - id, location_id, name, item_number, sku
  - price (decimal), quantity_on_hand, restock_threshold
  - consumable (boolean), vendor_id (nullable)
  - product_link, notes, photo_path, storage_location
  - custom_field_values (JSON)
  - created_at, updated_at, deleted_at
- [ ] `create_category_item_table` (pivot):
  - category_id, item_id
- [ ] `create_item_checkouts_table`:
  - id, item_id, user_id, quantity
  - checked_out_at, expected_return_at, returned_at
  - notes

### 6.2 Models
- [ ] `Item` model:
  - Relationships: location, vendor, categories, checkouts, transfers
  - Scopes: lowStock(), consumable(), durable()
  - Methods: adjustQuantity(), checkout(), checkin()
  - Casts: custom_field_values as array
- [ ] `ItemCheckout` model:
  - Relationships: item, user
  - Scopes: active(), overdue()

### 6.3 Controllers & API Endpoints
- [ ] `ItemController`:
  - POST /locations/{id}/items - Create item
  - GET /locations/{id}/items - List items (with filters)
  - GET /locations/{id}/items/{itemId} - Get item details
  - PATCH /locations/{id}/items/{itemId} - Update item
  - DELETE /locations/{id}/items/{itemId} - Soft delete item
  - POST /locations/{id}/items/{itemId}/adjust - Adjust quantity
  - POST /locations/{id}/items/{itemId}/photo - Upload photo
- [ ] `ItemCheckoutController`:
  - POST /locations/{id}/items/{itemId}/checkout - Check out item
  - POST /locations/{id}/items/{itemId}/checkin - Check in item
  - GET /locations/{id}/checkouts - List all active checkouts
  - GET /locations/{id}/checkouts/overdue - List overdue checkouts

### 6.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/Items/Index.vue` - Item list with filters/search
- [ ] `Locations/Items/Create.vue` - Create item form
- [ ] `Locations/Items/Show.vue` - Item details view
- [ ] `Locations/Items/Edit.vue` - Edit item form
- [ ] `Locations/Items/Checkout.vue` - Checkout management
- [ ] Components: `ItemCard.vue`, `ItemFilters.vue`, `PhotoUploader.vue`
- [ ] Components: `CustomFieldsForm.vue`, `QuantityAdjuster.vue`

### 6.5 Business Logic & Services
- [ ] `ItemService`:
  - Photo upload/storage (local filesystem)
  - URL reference support for photos
  - Quantity adjustment with validation
- [ ] `ItemSearchService`:
  - Search by name, SKU, item number
  - Filter by category (including nested), vendor, consumable
  - Filter by custom fields
- [ ] `RestockAlertService`:
  - Check items below threshold
  - Queue notifications

### 6.6 Testing Requirements

#### Unit Tests
- [ ] `ItemTest` - Relationships, scopes, quantity methods
- [ ] `ItemCheckoutTest` - Checkout/checkin logic
- [ ] `ItemSearchServiceTest` - Search and filter logic

#### Feature Tests
- [ ] `ItemCrudTest` - Create, read, update, delete
- [ ] `ItemQuantityTest` - Adjustment operations
- [ ] `ItemPhotoTest` - Upload and URL reference
- [ ] `ItemCheckoutFlowTest` - Checkout/checkin workflow
- [ ] `ItemSearchTest` - Search and filter combinations
- [ ] `LowStockAlertTest` - Threshold detection

#### Playwright E2E Tests
- [ ] `items.spec.ts`:
  - User can create item with all fields
  - User can upload item photo
  - User can add item to multiple categories
  - User can edit item details
  - User can delete item
  - User can adjust item quantity
- [ ] `item-search.spec.ts`:
  - User can search items by name
  - User can search items by SKU
  - User can filter by category
  - User can filter by vendor
  - User can filter by consumable/durable
  - User can filter by custom fields
- [ ] `item-checkout.spec.ts`:
  - User can check out durable item
  - System records who checked out and expected return
  - User can check in item
  - Overdue checkouts are highlighted

### Dependencies
- Phase 4 (Categories) must be complete
- Phase 5 (Vendors) must be complete

---

## Phase 7: Transfers & Transactions

### 7.1 Database Migrations
- [ ] `create_transfers_table`:
  - id, sender_location_id, receiver_location_id
  - status (pending/approved/rejected/cancelled/completed)
  - total_value (decimal), charge_to_account (boolean)
  - notes, initiated_by_user_id
  - approved_by_user_id, approved_at
  - completed_at, cancelled_at
  - created_at, updated_at
- [ ] `create_transfer_items_table`:
  - id, transfer_id, item_id, quantity_requested
  - quantity_approved (nullable), unit_value
  - matched_to_item_id (nullable for receiver matching)
  - created_at, updated_at
- [ ] `create_transactions_table`:
  - id, location_id, transactionable_type, transactionable_id
  - action (created/updated/deleted/transferred/adjusted/merged)
  - performed_by_user_id, before_state (JSON), after_state (JSON)
  - notes, created_at
- [ ] `create_item_merges_table`:
  - id, location_id, source_item_id, target_item_id
  - quantity_merged, performed_by_user_id
  - resolution_notes (JSON - field conflict resolutions)
  - created_at

### 7.2 Models
- [ ] `Transfer` model:
  - Relationships: senderLocation, receiverLocation, items, initiatedBy
  - Methods: approve(), reject(), cancel(), complete()
  - Scopes: pending(), forLocation()
- [ ] `TransferItem` model:
  - Relationships: transfer, item, matchedToItem
- [ ] `Transaction` model:
  - Polymorphic relationship: transactionable
  - Scopes: forLocation(), forItem(), byUser()
- [ ] `ItemMerge` model:
  - Relationships: location, sourceItem, targetItem, performedBy

### 7.3 Controllers & API Endpoints
- [ ] `TransferController`:
  - POST /locations/{id}/transfers - Create transfer
  - GET /locations/{id}/transfers - List transfers (sent/received)
  - GET /locations/{id}/transfers/{transferId} - Transfer details
  - PATCH /locations/{id}/transfers/{transferId} - Update transfer
  - POST /locations/{id}/transfers/{transferId}/approve - Approve (with partial)
  - POST /locations/{id}/transfers/{transferId}/reject - Reject
  - POST /locations/{id}/transfers/{transferId}/cancel - Cancel
  - POST /locations/{id}/transfers/{transferId}/complete - Complete receipt
- [ ] `TransferItemController`:
  - PATCH /transfer-items/{id}/match - Match to existing item
  - POST /transfer-items/{id}/create-new - Create new item from transfer
- [ ] `TransactionController`:
  - GET /locations/{id}/transactions - List transactions with filters
  - GET /locations/{id}/transactions/export - Export as CSV/JSON

### 7.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/Transfers/Index.vue` - List all transfers
- [ ] `Locations/Transfers/Create.vue` - Create transfer form
- [ ] `Locations/Transfers/Show.vue` - Transfer details
- [ ] `Locations/Transfers/Approve.vue` - Approve with partial quantities
- [ ] `Locations/Transfers/Receive.vue` - Receive and match items
- [ ] `Locations/Transactions/Index.vue` - Transaction log view
- [ ] Components: `TransferStatusBadge.vue`, `ItemMatcher.vue`
- [ ] Components: `TransactionTimeline.vue`, `ConflictResolver.vue`

### 7.5 Business Logic & Services
- [ ] `TransferService`:
  - Create transfer with trust validation
  - Check account balance before charging
  - Partial approval support
  - Cancel/complete workflow
- [ ] `TransactionService`:
  - Auto-log all model changes (Observer pattern)
  - Before/after state capture
- [ ] `ItemMergeService`:
  - Quantity merging
  - Conflict detection and resolution
  - Merge history tracking

### 7.6 Testing Requirements

#### Unit Tests
- [ ] `TransferTest` - Status transitions, relationships
- [ ] `TransferItemTest` - Quantity calculations
- [ ] `TransactionTest` - Polymorphic relationships
- [ ] `ItemMergeTest` - Merge logic

#### Feature Tests
- [ ] `TransferCreationTest` - Create with trust validation
- [ ] `TransferApprovalTest` - Full and partial approval
- [ ] `TransferCancellationTest` - Sender/receiver cancellation
- [ ] `TransferCompletionTest` - Item receipt and creation
- [ ] `ItemMatchingTest` - Match to existing items
- [ ] `ItemMergeTest` - Merge with conflict resolution
- [ ] `TransactionLoggingTest` - All actions logged correctly
- [ ] `TransactionExportTest` - CSV/JSON export

#### Playwright E2E Tests
- [ ] `transfers.spec.ts`:
  - User can create transfer to trusted location
  - Cannot create transfer to untrusted location
  - Receiver can view pending transfer
  - Receiver can approve full transfer
  - Receiver can partially approve transfer
  - Sender can cancel pending transfer
  - Receiver can reject transfer
- [ ] `transfer-receipt.spec.ts`:
  - User can receive transfer and create new items
  - User can match incoming item to existing item
  - Quantities merge correctly
  - User can resolve field conflicts
  - Merge history is recorded
- [ ] `transactions.spec.ts`:
  - All item changes appear in transaction log
  - User can filter transactions by type
  - User can filter transactions by date
  - User can export transactions

### Dependencies
- Phase 3 (Trust Relationships) must be complete
- Phase 6 (Items) must be complete

---

## Phase 8: Notifications

### 8.1 Database Migrations
- [ ] `create_notifications_table` (Laravel default)
- [ ] `create_notification_preferences_table`:
  - id, user_id, location_id (nullable)
  - notification_type, email_enabled, in_app_enabled
  - created_at, updated_at

### 8.2 Models
- [ ] Use Laravel's `DatabaseNotification`
- [ ] `NotificationPreference` model

### 8.3 Notification Classes
- [ ] `LowStockNotification` - Item below restock threshold
- [ ] `TransferRequestNotification` - New incoming transfer
- [ ] `TransferApprovedNotification` - Transfer was approved
- [ ] `TransferRejectedNotification` - Transfer was rejected
- [ ] `AccessRequestNotification` - New access request
- [ ] `TrustRequestNotification` - New trust request
- [ ] `TrustRevokedNotification` - Trust was revoked
- [ ] `OwnershipTransferNotification` - Ownership transferred
- [ ] `CheckoutOverdueNotification` - Checkout past due date

### 8.4 Controllers & API Endpoints
- [ ] `NotificationController`:
  - GET /notifications - List user notifications
  - PATCH /notifications/{id}/read - Mark as read
  - POST /notifications/read-all - Mark all as read
- [ ] `NotificationPreferenceController`:
  - GET /notification-preferences - Get preferences
  - PATCH /notification-preferences - Update preferences

### 8.5 Frontend Views (Inertia/Vue)
- [ ] `Notifications/Index.vue` - Notification center
- [ ] `Notifications/Preferences.vue` - Manage preferences
- [ ] Components: `NotificationBell.vue`, `NotificationDropdown.vue`

### 8.6 Business Logic & Services
- [ ] Notification dispatching with queue
- [ ] Email templates for each notification type
- [ ] Dashboard widget for notifications

### 8.7 Testing Requirements

#### Unit Tests
- [ ] `NotificationPreferenceTest` - Preference logic

#### Feature Tests
- [ ] `LowStockNotificationTest` - Trigger and delivery
- [ ] `TransferNotificationsTest` - All transfer-related notifications
- [ ] `NotificationPreferencesTest` - Preference respect

#### Playwright E2E Tests
- [ ] `notifications.spec.ts`:
  - User sees notification bell with count
  - User can view notifications dropdown
  - User can mark notification as read
  - User can mark all as read
  - User can access notification center
- [ ] `notification-preferences.spec.ts`:
  - User can disable email notifications
  - User can disable in-app notifications
  - Preferences are respected

### Dependencies
- Phase 6 (Items) for low stock notifications
- Phase 7 (Transfers) for transfer notifications

---

## Phase 9: Barcode/QR Code Integration

### 9.1 Database Migrations
- [ ] `add_barcode_to_items_table`:
  - barcode_type (enum: code128, ean13, qr, etc.)
  - barcode_value

### 9.2 Controllers & API Endpoints
- [ ] `BarcodeController`:
  - GET /locations/{id}/items/{itemId}/barcode - Generate barcode image
  - GET /locations/{id}/items/{itemId}/qr - Generate QR code
  - GET /locations/{id}/items/scan/{code} - Lookup item by barcode/QR
  - POST /locations/{id}/items/{itemId}/barcode - Assign barcode

### 9.3 Frontend Views (Inertia/Vue)
- [ ] `Locations/Items/Scan.vue` - Barcode scanner view
- [ ] Components: `BarcodeScanner.vue` - Camera-based scanner
- [ ] Components: `BarcodeGenerator.vue` - Generate/print barcodes
- [ ] Components: `QRCodeDisplay.vue` - Display QR code

### 9.4 Business Logic & Services
- [ ] `BarcodeService`:
  - Generate Code128, EAN-13 barcodes
  - Generate QR codes
  - Validate barcode formats
- [ ] Integration with browser camera API

### 9.5 Testing Requirements

#### Unit Tests
- [ ] `BarcodeServiceTest` - Generation and validation

#### Feature Tests
- [ ] `BarcodeGenerationTest` - Generate different types
- [ ] `BarcodeLookupTest` - Scan and find item
- [ ] `BarcodeAssignmentTest` - Assign to item

#### Playwright E2E Tests
- [ ] `barcodes.spec.ts`:
  - User can generate barcode for item
  - User can generate QR code for item
  - User can view/print barcode
  - User can assign existing barcode to item
- [ ] `barcode-scanner.spec.ts`:
  - Scanner UI loads correctly
  - Manual barcode entry works
  - Item details shown after scan

### Dependencies
- Phase 6 (Items) must be complete

---

## Phase 10: Reports & Dashboard

### 10.1 Controllers & API Endpoints
- [ ] `DashboardController`:
  - GET /locations/{id}/dashboard - Dashboard data
- [ ] `ReportController`:
  - GET /locations/{id}/reports/inventory-valuation - Inventory value report
  - GET /locations/{id}/reports/transfer-summary - Transfer summary
  - GET /locations/{id}/reports/usage-analytics - Usage analytics
  - GET /locations/{id}/reports/low-stock - Low stock report
  - POST /locations/{id}/reports/export - Export report

### 10.2 Frontend Views (Inertia/Vue)
- [ ] `Dashboard/Index.vue` - Main dashboard
- [ ] Widgets:
  - `LowStockWidget.vue` - Items below threshold
  - `RecentActivityWidget.vue` - Recent transactions
  - `TransferLimitsWidget.vue` - Trust account balances
  - `PendingTransfersWidget.vue` - Awaiting action
  - `OverdueCheckoutsWidget.vue` - Overdue items
- [ ] `Reports/InventoryValuation.vue` - Value report
- [ ] `Reports/TransferSummary.vue` - Transfer report
- [ ] `Reports/UsageAnalytics.vue` - Usage charts
- [ ] Components: `ReportFilters.vue`, `ChartComponent.vue`

### 10.3 Business Logic & Services
- [ ] `ReportService`:
  - Inventory valuation calculation
  - Transfer aggregation by period
  - Usage trends analysis
  - PDF/CSV export

### 10.4 Testing Requirements

#### Unit Tests
- [ ] `ReportServiceTest` - Calculation accuracy

#### Feature Tests
- [ ] `DashboardTest` - Data aggregation
- [ ] `InventoryValuationReportTest` - Correct totals
- [ ] `TransferSummaryReportTest` - Period aggregation
- [ ] `ReportExportTest` - Export formats

#### Playwright E2E Tests
- [ ] `dashboard.spec.ts`:
  - Dashboard loads with all widgets
  - Low stock widget shows correct items
  - Recent activity shows latest transactions
  - Pending transfers shown with action buttons
  - Trust account balances displayed
- [ ] `reports.spec.ts`:
  - User can view inventory valuation report
  - User can view transfer summary
  - User can filter reports by date range
  - User can export reports as CSV
  - User can export reports as PDF

### Dependencies
- All previous phases should be complete

---

## Phase 11: API Authentication & External Integration

### 11.1 Database Migrations
- [ ] `create_api_keys_table`:
  - id, location_id, name, key (hashed)
  - permissions (JSON), last_used_at
  - expires_at, created_at, updated_at

### 11.2 Models
- [ ] `ApiKey` model:
  - Relationships: location
  - Methods: hasPermission(), recordUsage()

### 11.3 Controllers & API Endpoints
- [ ] `ApiKeyController`:
  - POST /locations/{id}/api-keys - Create API key
  - GET /locations/{id}/api-keys - List API keys
  - DELETE /locations/{id}/api-keys/{keyId} - Revoke key
- [ ] Ensure all existing endpoints work with Sanctum token auth

### 11.4 Frontend Views (Inertia/Vue)
- [ ] `Locations/ApiKeys/Index.vue` - Manage API keys
- [ ] `Locations/ApiKeys/Create.vue` - Create with permissions

### 11.5 Business Logic & Services
- [ ] API key generation and hashing
- [ ] Permission-based access control
- [ ] Rate limiting per key

### 11.6 Testing Requirements

#### Unit Tests
- [ ] `ApiKeyTest` - Permission checking

#### Feature Tests
- [ ] `ApiKeyManagementTest` - CRUD operations
- [ ] `ApiAuthenticationTest` - Token authentication
- [ ] `ApiPermissionsTest` - Permission enforcement
- [ ] `ApiRateLimitTest` - Rate limiting

#### Playwright E2E Tests
- [ ] `api-keys.spec.ts`:
  - User can create API key
  - Key is shown only once after creation
  - User can set permissions for key
  - User can revoke API key

### Dependencies
- All CRUD phases must be complete for full API coverage

---

## Phase 12: Final Polish & Optimization

### 12.1 Tasks
- [ ] Add database indexes for performance
- [ ] Implement caching for frequently accessed data
- [ ] Add request validation for all endpoints
- [ ] Implement proper error handling and messages
- [ ] Add loading states and skeleton screens
- [ ] Responsive design review and fixes
- [ ] Accessibility audit and improvements
- [ ] Security audit (CSRF, XSS, SQL injection)
- [ ] Performance testing and optimization
- [ ] Documentation (API docs, user guide)

### 12.2 Testing Requirements

#### Feature Tests
- [ ] `ValidationTest` - All form validations
- [ ] `ErrorHandlingTest` - Error responses
- [ ] `PerformanceTest` - Query optimization verification

#### Playwright E2E Tests
- [ ] `responsive.spec.ts`:
  - All pages render correctly on mobile
  - All pages render correctly on tablet
  - Navigation works on all screen sizes
- [ ] `accessibility.spec.ts`:
  - Keyboard navigation works
  - Screen reader compatibility
  - Color contrast requirements met
- [ ] `error-handling.spec.ts`:
  - 404 page displays correctly
  - Form validation errors display correctly
  - Server errors handled gracefully

### Dependencies
- All previous phases must be complete

---

## Implementation Order & Timeline

```
Phase 1: Authentication (Foundation)
    ↓
Phase 2: Locations & Roles
    ↓
    ├── Phase 3: Trust Relationships ──┐
    ├── Phase 4: Categories            │
    └── Phase 5: Vendors               │
              ↓                        │
        Phase 6: Items                 │
              ↓                        │
        Phase 7: Transfers ←───────────┘
              ↓
    ├── Phase 8: Notifications
    ├── Phase 9: Barcodes
    └── Phase 10: Reports
              ↓
        Phase 11: API Keys
              ↓
        Phase 12: Polish
```

---

## Testing Strategy Summary

### Test Execution Order
1. **Unit Tests**: Run after each model/service implementation
2. **Feature Tests**: Run after each controller/endpoint implementation
3. **Playwright E2E Tests**: Run after each phase is complete

### Test Commands
```bash
# Run all unit tests
./vendor/bin/sail test --testsuite=Unit

# Run all feature tests
./vendor/bin/sail test --testsuite=Feature

# Run specific test file
./vendor/bin/sail test tests/Feature/LocationTest.php

# Run Playwright tests
npx playwright test

# Run specific Playwright test
npx playwright test tests/e2e/locations.spec.ts
```

### Continuous Integration
- All tests must pass before merging
- Unit + Feature tests run on every push
- Playwright tests run on PR to main branch

---

## Progress Tracking

Use this document as a checklist. Mark items with:
- [ ] Not started
- [/] In progress
- [x] Complete

Update the Laravel task list (`update_tasks`) to track progress in real-time during implementation.

