# TIMS - Clarifying Questions & Analysis

## Overview

This document contains clarifying questions and initial analysis for the Robotics Team Inventory Management System (TIMS) based on the specification document.

---

## 1. Users & Authentication

### Questions:
1. **User Roles**: The spec mentions Owner, Co-owner, and Admin. Are these the only roles? Should there be additional roles like "Member" (view-only) or "Inventory Manager" (can edit items but not settings)?

Yes, we would want a user authorized to make inventory changes who is not a owner or admin (Inventory Manager), as well as a read-only user who can request inventory changes (Member)

2. **Access Requests**: When a user requests access to a location, what role should they be granted by default? Who approves these requests (Owner only, or any Co-owner)?

Users should be a Member by default. Any owner or co-owner can approve access requests.

3. **Multi-location Users**: Can a user be an Owner of multiple locations? Can they be a Co-owner at one location and Owner at another?

Yes to both questions

4. **Authentication Method**: Should we implement OAuth/social login (Google, GitHub) in addition to email/password, or is email/password sufficient for the initial release?

Email/password is preferred

5. **Session Management**: Should users be able to see/manage active sessions across devices?

No

---

## 2. Locations & Trust Relationships

### Questions:
1. **Trust Relationship Approval**: When Location A requests trust with Location B, does Location B need to explicitly approve, or is it automatic once A initiates?

Location B needs to explicitly approve after Location A requests

2. **Trust Revocation**: Can trust be revoked unilaterally, or does it require mutual agreement? What happens to pending transfers when trust is revoked?

Trust can be revoked unilaterally but should notify the other location of the severance. Pending transfers should be manually resolved before trust is revoked

3. **Location Deletion**: What happens to items, transactions, and trust relationships when a location is deleted? Soft delete or hard delete?

Soft delete

4. **Balance Tracking**: The spec mentions "$ Balance" for locations. Is this:
   - A manual entry for tracking purposes only?
   - Automatically calculated from transactions?
   - Used for any business logic (e.g., preventing transfers if balance is low)?

Funds can be manually added, but transferring inventory should automatically subtract funds based on the value of the item if the sending location says it should (this should be a global setting for each location with the option to override per transaction). If the balance is too low, the transfer should be prevented

5. **Location Visibility**: Are all locations publicly discoverable, or should there be privacy settings (public/private/invite-only)?

By default, users should only be able to see locations that they're a member of and that their location has a trust relationship in place with

---

## 3. Inventory Items & Categories

### Questions:
1. **Item Uniqueness**: Should items be unique by SKU within a location, or can duplicate SKUs exist?

Duplicate SKUs should be allowed to exist just in case. They should not be a unique identifier

2. **Category Assignment**: When an item belongs to multiple categories with different custom fields, how should the UI handle displaying/editing all applicable fields?

Handle this in the best way you can think of

3. **Photo Storage**: For item photos, should we:
   - Store locally in the application?
   - Use cloud storage (S3, etc.)?
   - Support both URL references and uploads?

support both URL references and uploads that are stored locally in the application

4. **Quantity Tracking**: For durable items that are "checked out," should we track:
   - Who checked it out?
   - Expected return date (mentioned in spec)?
   - Actual return date?
   - Checkout history?

All of the above

5. **Restock Alerts**: How should low stock notifications be delivered?
   - Email only?
   - In-app notifications?
   - Dashboard widget?
   - All of the above?

All of the above

---

## 4. Vendors

### Questions:
1. **Global vs Local**: The spec says "Vendors are global" but also mentions "Location admins maintain the vendor list." Clarification needed:
   - Can any location admin add to the global vendor list?
   - Is there moderation/approval for new global vendors?
   - Or should vendors be location-specific with optional sharing?

Any location admin can add to the local vendor list. There is no active moderation but admins can remove global vendors. You can add a vendor as a team that is only for your location, in which case it will be encapsulated and private only viewable and usable by your location. But if the global box is ticked, it sets up the vendor in a global way any location can use

2. **Vendor Relationships**: The VendorRelationship model (section 5.5) - should this include:
   - Account numbers?
   - Discount rates?
   - Payment terms?
   - Order history?

Yes the vendor relationship model can contain this, but those fields shouldn't be required

---

## 5. Transfers & Transactions

### Questions:
1. **Transfer Types**: The spec mentions both inventory and money transfers. For money transfers:
   - Is this actual payment processing, or just record-keeping?
   - What payment methods should be supported (if any)?

just record keeping, the balance systems in this app are all virtual and stored in the database

2. **Partial Transfers**: Can a transfer request be partially approved (e.g., request 10 items, approve only 5)?

Yes

3. **Transfer Cancellation**: Can a sender cancel a pending transfer? What about after it's been approved but before receipt confirmation?

Yes and yes

4. **Item Matching on Receipt**: When matching an incoming item to an existing one:
   - Should quantities be merged?
   - What happens to the original item's metadata (price, vendor, etc.)?
   - Should there be a merge history?

Quantities should be merged, and conflicts in item metadata should be manually resolved by the user initiating the merge. There should be a merge history.

5. **Transaction Log Retention**: How long should transaction logs be retained? Is there a need for archiving or export functionality?

forever, yes


---

## 6. Transfer Limits

### Questions:
1. **Limit Direction**: Are limits set by:
   - The sending location (outbound limits)?
   - The receiving location (inbound limits)?
   - Both?

Limit functionality will be replaced by the account system, where additional funds can be added and subtracted at any time. The account is maintained per location for each trust relationship.

2. **Limit Scope**: Is the limit:
   - Per destination location (as described in the example)?
   - Global across all destinations?
   - Configurable per trust relationship?

Limit functionality will be replaced by the account system, where additional funds can be added and subtracted at any time. The account is maintained per location for each trust relationship.

3. **Limit Reset**: When limits reset (yearly/monthly/quarterly):
   - Is this calendar-based (Jan 1) or rolling (365 days from first transfer)?
   - Should there be a manual reset option?

Limit functionality will be replaced by the account system, where additional funds can be added and subtracted at any time. There should no longer be a set reset timeline.

4. **Limit Exceptions**: Can specific transfers be exempted from limits (e.g., emergency supplies)?

Limit functionality will be replaced by the account system, where additional funds can be added and subtracted at any time. There should be an emergency override in the account system.


---

## 7. Technical & UI Considerations

### Questions:
1. **Mobile App**: The spec mentions "web and mobile app." Should we:
   - Build a responsive web app that works on mobile?
   - Build native mobile apps (iOS/Android)?
   - Build a PWA (Progressive Web App)?

   we are just talking about a responsive web app here


2. **Offline Support**: Should the app work offline (especially for barcode scanning)?

not necessary, this is going to live on the web


3. **Barcode/QR Generation**: Should the app:
   - Generate barcodes/QR codes for items?
   - Only read existing barcodes?
   - Both?

both

4. **Real-time Updates**: Should inventory changes be reflected in real-time across users (WebSockets), or is polling/refresh acceptable?

Refresh is fine

5. **Reporting**: Are there specific reports needed beyond the transaction log?
   - Inventory valuation reports?
   - Transfer summaries?
   - Usage analytics?

I like the idea of all of these reports


---

## Initial Architecture Thoughts

### Database Schema (High-Level)
- **Users**: Standard auth with roles
- **Locations**: Core entity with settings, balance
- **LocationUsers**: Pivot table with role (owner/co-owner/member)
- **TrustRelationships**: Bidirectional trust between locations
- **Items**: Inventory items with all specified fields
- **Categories**: Hierarchical with JSON custom fields
- **Vendors**: Global vendor list
- **VendorRelationships**: Location-specific vendor details
- **Transfers**: Transfer requests with status workflow
- **TransferItems**: Items in each transfer
- **Transactions**: Audit log for all changes
- **TransferLimits**: Configurable limits per location

### Key Technical Challenges
1. **Hierarchical Categories**: Implementing nested categories with custom fields inheritance
2. **Transfer Limit Tracking**: Cumulative tracking with configurable reset intervals
3. **Item Matching**: Flexible matching when categories/fields differ between locations
4. **Audit Trail**: Comprehensive logging without performance impact
5. **Barcode Integration**: Cross-platform scanning support

### Suggested Tech Stack
- **Backend**: Laravel 12 with Sail (already set up)
- **Database**: MariaDB (configured)
- **Cache/Queue**: Redis (configured)
- **Frontend**: Consider Inertia.js with Vue/React, or Livewire for rapid development
- **API**: Laravel Sanctum for API authentication
- **Email**: Mailpit for development (configured), production TBD

---

## Priority Questions (Need Answers Before Building)

1. **User Roles**: Confirm the complete list of roles and their permissions
2. **Vendor Scope**: Clarify global vs. location-specific vendor management
3. **Mobile Strategy**: Web-only, PWA, or native apps?
4. **Money Transfers**: Record-keeping only, or actual payment processing?
5. **Transfer Limits Direction**: Sender-side, receiver-side, or both?

---

*Please review and provide answers to these questions before we proceed with building the application.*

