Robotics Team Inventory Management App – Full Specification
Overview
A web and mobile app for robotics teams to manage inventory and transactions. Each location represents a team’s inventory space. Users can:
Create locations and become their admin.


Manage inventory (items, categories, vendors).


Transfer inventory between trusted locations.


Configure cumulative limits and approval requirements for transfers.


Use barcodes/QR codes for scanning.


Integrate with external systems via an API.


The app maintains a complete transaction log of all inventory activity.

Core Features
1. Users & Accounts
Any user can create a location.
Creator of a location automatically becomes its Owner.
Owners can:
Designate co-owners (unlimited).
Transfer ownership of the location to another user.
All users:
Can request access to locations.
Can set up their own locations.
Have a self-service password reset feature.



2. Locations
Each location = a robotics team or storage site.


Locations have:


Name, description, contact info.
Inventory items, categories, vendors.
$ Balance
Transaction log.


Categories and custom fields are defined per location (local scope).


Locations can form trust relationships:


Transfers only possible if both locations approve each other.


Locations can configure cumulative transfer limits:


Example: $500/year per destination.


Limit is tracked separately for each receiving location.


Transfers are cumulative within the defined interval.


Transfers under the cumulative limit auto-approved.


Once the cumulative total exceeds the limit, all subsequent transfers require manual approval until the interval resets.


Limit interval is configurable (e.g. yearly, monthly, quarterly).
There should be a good UI easily accessible on the users homepage to show current transaction limits



3. Inventory Items
Each item has:
id


name


itemNumber


sku


price


quantityOnHand


restockThreshold


consumable (boolean: consumable vs durable)


vendorId (dropdown, location-specific)


productLink (URL)


notes


photo (URL or upload)


storageLocation (text field, e.g. “Bin A3”)


categories (supports nesting: e.g. Fasteners → Bolts; location-specific)


customFieldValues (defined at category level, optional)



4. Categories & Custom Fields
Defined per location.


Categories can be hierarchical (multi-tier).


Items can belong to multiple categories.


Each category can define custom fields:


Example: Bolts → length, diameter, material, thread count, head type.


Fields are optional; items may omit them.
[Categories as model, with custom json blob field for custom fields]



5. Vendors
Vendors are global


Items reference vendors by vendorId.


Vendor fields:


id


name (required)


website (optional)



Vendors appear in a dropdown menu when creating/editing items.


Location admins maintain the vendor list.
5.5 Vendor Relationship
When a location works with a vendor, it will be their responsibility to select the relevant vendor from the global list or add a new one, and then add the relevant vendor relationship details (which will be a new model) to their location.
These will include
Vendor (pk to vendor id)
Contact Info:
Notes:

6. Transactions & Transfers
All changes (add, edit, transfer, adjust, delete) are logged.
If a durable item is checked out, the anticipated return date is logged.
Tracks both inventory transfers as well as money transfers from location to location.
Logs store: who, what, when, and before/after state.
Transfers:


Can be initiated by sender.
Receiver does not need to log in to accept (if sender is trusted).
Approval required if cumulative transfer limit exceeded.
On receipt:
Receiver can create a new item in their inventory, or
Match the incoming item to an existing one, even if categories, fields, or vendor definitions differ.



7. Notifications
Locations get email alerts for:


Low stock (below restock threshold).


Transfers requiring approval.


Ownership transfers.



8. QR/Barcode Integration
Items can be assigned barcodes/QR codes.


Scanning auto-fills item data for quick actions:


Adjust quantity.


Start transfer.


View details.



9. API & Integrations
API endpoints available for external system integration.


Admins can configure API keys and permissions.


Supports:


Inventory sync.


Transaction push/pull.


Category & vendor retrieval.


Transfer creation.



API Specification
Authentication
POST /auth/login


POST /auth/register


POST /auth/reset-password



Users
GET /users/me — Get profile


PATCH /users/me — Update profile



Locations
POST /locations — Create location


GET /locations — List accessible locations


GET /locations/{id} — Get location details


PATCH /locations/{id} — Update location


DELETE /locations/{id} — Delete location


POST /locations/{id}/trust/{otherLocationId} — Establish trust


POST /locations/{id}/admins — Add co-admin


PATCH /locations/{id}/owner — Transfer ownership



Inventory Items
POST /locations/{id}/items — Create item


GET /locations/{id}/items — List items (filter by category/custom fields/vendor/search)


GET /locations/{id}/items/{itemId} — Get item


PATCH /locations/{id}/items/{itemId} — Update item


DELETE /locations/{id}/items/{itemId} — Delete item


POST /locations/{id}/items/{itemId}/adjust — Adjust quantity



Categories
POST /locations/{id}/categories — Create category


GET /locations/{id}/categories — List categories (with hierarchy)


PATCH /locations/{id}/categories/{catId} — Update category


DELETE /locations/{id}/categories/{catId} — Delete category



Vendors
POST /locations/{id}/vendors — Add vendor


GET /locations/{id}/vendors — List vendors


GET /locations/{id}/vendors/{vendorId} — Get vendor


PATCH /locations/{id}/vendors/{vendorId} — Update vendor


DELETE /locations/{id}/vendors/{vendorId} — Delete vendor



Transfers
POST /locations/{id}/transfers — Create transfer request


GET /locations/{id}/transfers — List transfers


GET /locations/{id}/transfers/{transferId} — Transfer details


PATCH /locations/{id}/transfers/{transferId}/approve — Approve transfer


PATCH /locations/{id}/transfers/{transferId}/reject — Reject transfer


PATCH /locations/{id}/transfers/{transferId}/match-item — Match received item to existing item



Transactions
GET /locations/{id}/transactions — Get transaction log



Transfer Limits
POST /locations/{id}/transfer-limits — Configure limits (amount + interval)


GET /locations/{id}/transfer-limits — View limits and current cumulative usage



Search & Filtering
Items must be searchable by:


Name, SKU, item number.


Category (supports nested filtering, per location).


Vendor.


Custom fields (optional; filter only if populated).


Consumable/durable flag.



Example Transfer Limit Scenario
Location B sets a $500 yearly limit for transfers to each location.


Location A receives $200 worth → cumulative $200, no approval needed.


Location A receives $300 more → cumulative $500, no approval needed.


Location A requests another $50 → cumulative $550, approval now required.


Location C has $0 cumulative usage with Location B → transfers are still auto-approved until their own $500 threshold is reached.


At year-end, all cumulative totals reset.
