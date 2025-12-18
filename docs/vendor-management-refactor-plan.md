# Vendor Management Feature Refactor - Implementation Plan

## Executive Summary

This plan outlines the refactoring of the vendor management system to separate **global vendor information** (shared across all locations) from **location-specific vendor data** (notes and contacts that are private to each location).

## Current State Analysis

### Existing Tables
1. **`vendors`** - Contains vendor records with both global and location-specific fields
   - Global fields: `name`, `website`, `is_global`, `location_id`
   - Mixed fields (currently global but should be location-specific): `contact_name`, `email`, `phone`
   - Created by: `created_by_user_id`

2. **`vendor_relationships`** - Location-specific vendor relationship data (TO BE REMOVED)
   - Fields: `location_id`, `vendor_id`, `account_number`, `discount_rate`, `payment_terms`, `contact_name`, `contact_email`, `contact_phone`, `notes`
   - Unique constraint: `['location_id', 'vendor_id']`
   - **This table is unnecessary and will be removed**

### Current Issues
- The `vendors` table has `contact_name`, `email`, and `phone` fields that are global but should be location-specific
- The `vendor_relationships` table contains unnecessary business relationship data that is not needed
- No support for multiple contacts per vendor per location
- Location-specific notes are in `vendor_relationships` but should be more accessible
- No "Contact Role" field to identify the purpose of each contact

---

## Proposed Solution

### Design Principles
1. **Global Vendor Data**: Shared information about the vendor (name, customer service contact, website)
2. **Location-Specific Notes**: Private notes that each location can maintain about a vendor (optional)
3. **Location-Specific Contacts**: Multiple private contacts per vendor per location with role identification

### Data Model

```
vendors (Global Vendor Information)
├── id
├── name (required)
├── customer_service_email (optional, renamed from email)
├── customer_service_phone (optional, renamed from phone)
├── website (optional)
├── is_global
├── location_id (for location-specific vendors)
├── created_by_user_id
└── timestamps

location_vendor_notes (New Table - Location-Specific Notes)
├── id
├── location_id (FK to locations)
├── vendor_id (FK to vendors)
├── notes (text, optional)
├── timestamps
└── UNIQUE(location_id, vendor_id)

vendor_contacts (New Table - Location-Specific Contacts)
├── id
├── location_id (FK to locations)
├── vendor_id (FK to vendors)
├── contact_name (required)
├── contact_role (optional - e.g., "Sales Rep", "Account Manager", "Technical Support")
├── contact_email (required if phone is null)
├── contact_phone (required if email is null)
├── notes (text, optional)
├── timestamps
└── INDEX(location_id, vendor_id)
```

**Note**: The `vendor_relationships` table will be **removed** as it contains unnecessary business relationship data.

---

## Implementation Steps

### Phase 1: Database Schema Changes

#### Step 1.1: Create New Tables

**Migration 1: `create_location_vendor_notes_table.php`**
```php
Schema::create('location_vendor_notes', function (Blueprint $table) {
    $table->id();
    $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
    $table->foreignId('vendor_id')->constrained('vendors')->onDelete('cascade');
    $table->text('notes')->nullable();
    $table->timestamps();

    $table->unique(['location_id', 'vendor_id']);
    $table->index('vendor_id');
});
```

**Migration 2: `create_vendor_contacts_table.php`**
```php
Schema::create('vendor_contacts', function (Blueprint $table) {
    $table->id();
    $table->foreignId('location_id')->constrained('locations')->onDelete('cascade');
    $table->foreignId('vendor_id')->constrained('vendors')->onDelete('cascade');
    $table->string('contact_name');
    $table->string('contact_role')->nullable();
    $table->string('contact_email')->nullable();
    $table->string('contact_phone')->nullable();
    $table->text('notes')->nullable();
    $table->timestamps();

    $table->index(['location_id', 'vendor_id']);

    // Add a check constraint to ensure at least email or phone is provided
    // Note: This will be enforced at the application level in Laravel
});
```

#### Step 1.2: Migrate Existing Data

**Migration 3: `migrate_vendor_contact_data.php`**

This migration will:
1. Migrate `vendors.contact_name`, `vendors.email`, `vendors.phone` to `vendor_contacts` table
2. Migrate `vendor_relationships.contact_name`, `vendor_relationships.contact_email`, `vendor_relationships.contact_phone` to `vendor_contacts` table
3. Migrate `vendor_relationships.notes` to `location_vendor_notes` table

```php
// Migrate vendor table contacts to vendor_contacts
// Only migrate if at least email or phone is present (required fields)
DB::statement("
    INSERT INTO vendor_contacts (location_id, vendor_id, contact_name, contact_email, contact_phone, created_at, updated_at)
    SELECT
        COALESCE(v.location_id, 1) as location_id, -- Use location_id or default to 1 for global vendors
        v.id as vendor_id,
        COALESCE(v.contact_name, 'Primary Contact') as contact_name,
        v.email as contact_email,
        v.phone as contact_phone,
        NOW(),
        NOW()
    FROM vendors v
    WHERE v.email IS NOT NULL OR v.phone IS NOT NULL
");

// Migrate vendor_relationships contacts to vendor_contacts (if different from vendor table)
// Only migrate if at least email or phone is present (required fields)
DB::statement("
    INSERT INTO vendor_contacts (location_id, vendor_id, contact_name, contact_email, contact_phone, created_at, updated_at)
    SELECT
        vr.location_id,
        vr.vendor_id,
        COALESCE(vr.contact_name, 'Primary Contact') as contact_name,
        vr.contact_email,
        vr.contact_phone,
        NOW(),
        NOW()
    FROM vendor_relationships vr
    WHERE (vr.contact_email IS NOT NULL OR vr.contact_phone IS NOT NULL)
    AND NOT EXISTS (
        SELECT 1 FROM vendor_contacts vc
        WHERE vc.location_id = vr.location_id
        AND vc.vendor_id = vr.vendor_id
        AND vc.contact_name = COALESCE(vr.contact_name, 'Primary Contact')
    )
");

// Migrate vendor_relationships notes to location_vendor_notes
DB::statement("
    INSERT INTO location_vendor_notes (location_id, vendor_id, notes, created_at, updated_at)
    SELECT
        vr.location_id,
        vr.vendor_id,
        vr.notes,
        NOW(),
        NOW()
    FROM vendor_relationships vr
    WHERE vr.notes IS NOT NULL
");
```

#### Step 1.3: Update Vendors Table

**Migration 4: `refactor_vendors_table_contact_fields.php`**

```php
// Rename existing contact fields to customer service fields
Schema::table('vendors', function (Blueprint $table) {
    $table->renameColumn('email', 'customer_service_email');
    $table->renameColumn('phone', 'customer_service_phone');
    $table->dropColumn('contact_name'); // Remove as it's now in vendor_contacts
});
```

#### Step 1.4: Remove Vendor Relationships Table

**Migration 5: `drop_vendor_relationships_table.php`**

```php
// Drop the vendor_relationships table as it's no longer needed
Schema::dropIfExists('vendor_relationships');
```

---

### Phase 2: Model Updates

#### Step 2.1: Create New Models

**`app/Models/LocationVendorNote.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationVendorNote extends Model
{
    protected $fillable = [
        'location_id',
        'vendor_id',
        'notes',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
```

**`app/Models/VendorContact.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorContact extends Model
{
    protected $fillable = [
        'location_id',
        'vendor_id',
        'contact_name',
        'contact_role',
        'contact_email',
        'contact_phone',
        'notes',
    ];

    /**
     * Validation rules for vendor contacts.
     * At least one of email or phone must be provided.
     */
    public static function validationRules(): array
    {
        return [
            'contact_name' => 'required|string|max:255',
            'contact_role' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255|required_without:contact_phone',
            'contact_phone' => 'nullable|string|max:255|required_without:contact_email',
            'notes' => 'nullable|string',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
```


#### Step 2.2: Update Existing Models

**Update `app/Models/Vendor.php`**

Add new relationships:
```php
/**
 * Get location-specific notes for this vendor.
 */
public function locationNotes(): HasMany
{
    return $this->hasMany(LocationVendorNote::class);
}

/**
 * Get location-specific contacts for this vendor.
 */
public function contacts(): HasMany
{
    return $this->hasMany(VendorContact::class);
}

/**
 * Get the location-specific note for a given location.
 */
public function noteForLocation(int $locationId): ?LocationVendorNote
{
    return $this->locationNotes()->where('location_id', $locationId)->first();
}

/**
 * Get contacts for a specific location.
 */
public function contactsForLocation(int $locationId)
{
    return $this->contacts()->where('location_id', $locationId)->get();
}
```

Update fillable fields:
```php
protected $fillable = [
    'name',                      // required
    'customer_service_email',    // optional, renamed from 'email'
    'customer_service_phone',    // optional, renamed from 'phone'
    'website',                   // optional
    'location_id',
    'is_global',
    'created_by_user_id',
];

/**
 * Validation rules for vendors.
 * Only name and website are required.
 */
public static function validationRules(): array
{
    return [
        'name' => 'required|string|max:255',
        'website' => 'nullable|url|max:255',
        'customer_service_email' => 'nullable|email|max:255',
        'customer_service_phone' => 'nullable|string|max:255',
        'is_global' => 'required|boolean',
        'location_id' => 'nullable|required_if:is_global,false|exists:locations,id',
    ];
}
```

**Update `app/Models/Location.php`**

Add new relationships:
```php
/**
 * Get vendor notes for this location.
 */
public function vendorNotes(): HasMany
{
    return $this->hasMany(LocationVendorNote::class);
}

/**
 * Get vendor contacts for this location.
 */
public function vendorContacts(): HasMany
{
    return $this->hasMany(VendorContact::class);
}
```

**Remove `app/Models/VendorRelationship.php`**

This model is no longer needed and should be deleted.

---

### Phase 3: Controller Updates

#### Step 3.1: Update VendorController

**Update `app/Http/Controllers/VendorController.php`**

Update the `show()` method to include location-specific data:
```php
public function show(Vendor $vendor, ?int $locationId = null): Response
{
    $vendor->load('createdBy', 'location');

    // Get items from this vendor
    $items = $vendor->items()
        ->with('location')
        ->orderBy('name')
        ->get();

    // If viewing from a location context, load location-specific data
    $locationNote = null;
    $locationContacts = [];

    if ($locationId) {
        $locationNote = $vendor->noteForLocation($locationId);
        $locationContacts = $vendor->contactsForLocation($locationId);
    }

    return Inertia::render('Vendors/Show', [
        'vendor' => $vendor,
        'items' => $items,
        'locationNote' => $locationNote,
        'locationContacts' => $locationContacts,
        'locationId' => $locationId,
    ]);
}
```

Update validation in `store()` and `update()` methods:
```php
// Use the validation rules from the Vendor model
$validated = $request->validate(Vendor::validationRules());
```

#### Step 3.2: Create New Controllers

**Create `app/Http/Controllers/LocationVendorNoteController.php`**
```php
<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Vendor;
use App\Models\LocationVendorNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocationVendorNoteController extends Controller
{
    /**
     * Store or update a location's note for a vendor.
     */
    public function store(Request $request, Location $location, Vendor $vendor)
    {
        Gate::authorize('manageInventory', $location);

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        LocationVendorNote::updateOrCreate(
            [
                'location_id' => $location->id,
                'vendor_id' => $vendor->id,
            ],
            $validated
        );

        return back()->with('success', 'Vendor note updated successfully.');
    }

    /**
     * Delete a location's note for a vendor.
     */
    public function destroy(Location $location, Vendor $vendor)
    {
        Gate::authorize('manageInventory', $location);

        LocationVendorNote::where('location_id', $location->id)
            ->where('vendor_id', $vendor->id)
            ->delete();

        return back()->with('success', 'Vendor note deleted successfully.');
    }
}
```

**Create `app/Http/Controllers/VendorContactController.php`**
```php
<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VendorContactController extends Controller
{
    /**
     * Store a new vendor contact for a location.
     */
    public function store(Request $request, Location $location, Vendor $vendor)
    {
        Gate::authorize('manageInventory', $location);

        // Use validation rules from VendorContact model
        $validated = $request->validate(VendorContact::validationRules());

        $contact = VendorContact::create([
            'location_id' => $location->id,
            'vendor_id' => $vendor->id,
            ...$validated,
        ]);

        return back()->with('success', 'Vendor contact created successfully.');
    }

    /**
     * Update a vendor contact.
     */
    public function update(Request $request, Location $location, Vendor $vendor, VendorContact $contact)
    {
        Gate::authorize('manageInventory', $location);

        // Ensure the contact belongs to this location and vendor
        abort_if($contact->location_id !== $location->id || $contact->vendor_id !== $vendor->id, 404);

        // Use validation rules from VendorContact model
        $validated = $request->validate(VendorContact::validationRules());

        $contact->update($validated);

        return back()->with('success', 'Vendor contact updated successfully.');
    }

    /**
     * Delete a vendor contact.
     */
    public function destroy(Location $location, Vendor $vendor, VendorContact $contact)
    {
        Gate::authorize('manageInventory', $location);

        // Ensure the contact belongs to this location and vendor
        abort_if($contact->location_id !== $location->id || $contact->vendor_id !== $vendor->id, 404);

        $contact->delete();

        return back()->with('success', 'Vendor contact deleted successfully.');
    }
}
```

---

### Phase 4: Routes

**Add to `routes/web.php`**

```php
// Location-specific vendor notes
Route::post('/locations/{location}/vendors/{vendor}/notes', [LocationVendorNoteController::class, 'store'])
    ->name('locations.vendors.notes.store');
Route::delete('/locations/{location}/vendors/{vendor}/notes', [LocationVendorNoteController::class, 'destroy'])
    ->name('locations.vendors.notes.destroy');

// Location-specific vendor contacts
Route::post('/locations/{location}/vendors/{vendor}/contacts', [VendorContactController::class, 'store'])
    ->name('locations.vendors.contacts.store');
Route::put('/locations/{location}/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'update'])
    ->name('locations.vendors.contacts.update');
Route::delete('/locations/{location}/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'destroy'])
    ->name('locations.vendors.contacts.destroy');
```

---

### Phase 5: Frontend Updates

#### Step 5.1: Update TypeScript Interfaces

**Update vendor interfaces in Vue components**

```typescript
interface Vendor {
    id: number;
    name: string;
    customer_service_email: string | null;  // renamed from 'email'
    customer_service_phone: string | null;  // renamed from 'phone'
    website: string | null;
    is_global: boolean;
    location: Location | null;
}

interface VendorContact {
    id: number;
    location_id: number;
    vendor_id: number;
    contact_name: string;
    contact_role: string | null;
    contact_email: string | null;  // required if phone is null
    contact_phone: string | null;  // required if email is null
    notes: string | null;
    created_at: string;
    updated_at: string;
}

interface LocationVendorNote {
    id: number;
    location_id: number;
    vendor_id: number;
    notes: string | null;
    created_at: string;
    updated_at: string;
}
```

#### Step 5.2: Update Vendor Show Page

**Update `resources/js/Pages/Vendors/Show.vue`**

Add sections for:
1. Global vendor information (customer service email/phone)
2. Location-specific notes (if viewing from location context)
3. Location-specific contacts list (if viewing from location context)
4. Add/Edit/Delete contact functionality

Example structure:
```vue
<template>
    <div>
        <!-- Global Vendor Information -->
        <section>
            <h2>Vendor Information</h2>
            <div>Name: {{ vendor.name }}</div>
            <div>Website: {{ vendor.website }}</div>
            <div>Customer Service Email: {{ vendor.customer_service_email }}</div>
            <div>Customer Service Phone: {{ vendor.customer_service_phone }}</div>
        </section>

        <!-- Location-Specific Notes (only if viewing from location) -->
        <section v-if="locationId">
            <h2>Location Notes</h2>
            <form @submit.prevent="saveNote">
                <textarea v-model="noteForm.notes" />
                <button type="submit">Save Note</button>
            </form>
        </section>

        <!-- Location-Specific Contacts (only if viewing from location) -->
        <section v-if="locationId">
            <h2>Contacts</h2>
            <div v-for="contact in locationContacts" :key="contact.id">
                <div>{{ contact.contact_name }}</div>
                <div v-if="contact.contact_role">{{ contact.contact_role }}</div>
                <div>{{ contact.contact_email }}</div>
                <div>{{ contact.contact_phone }}</div>
                <div>{{ contact.notes }}</div>
                <button @click="editContact(contact)">Edit</button>
                <button @click="deleteContact(contact)">Delete</button>
            </div>
            <button @click="showAddContactModal = true">Add Contact</button>
        </section>

        <!-- Items from this vendor -->
        <section>
            <h2>Items</h2>
            <!-- existing items list -->
        </section>
    </div>
</template>
```

#### Step 5.3: Update Vendor Forms

**Update `resources/js/Pages/Vendors/Create.vue` and `Edit.vue`**

Update form fields:
- Change `email` to `customer_service_email`
- Change `phone` to `customer_service_phone`
- Update labels to reflect "Customer Service" context

#### Step 5.4: Create Contact Management Components

**Create `resources/js/Components/VendorContactModal.vue`**

A modal component for adding/editing vendor contacts with fields:
- Contact Name (required)
- Contact Role (optional - e.g., "Sales Rep", "Account Manager", "Technical Support")
- Contact Email (required if phone is empty)
- Contact Phone (required if email is empty)
- Notes (optional)

The form should validate that at least one of email or phone is provided.

---

### Phase 6: Testing Strategy

#### Step 6.1: Database Migration Testing

1. **Test with existing data**:
   - Create test vendors with contact information
   - Create test vendor relationships with contacts and notes
   - Run migrations
   - Verify data is correctly migrated to new tables
   - Verify old columns are removed

2. **Test rollback**:
   - Ensure migrations can be rolled back safely
   - Verify data integrity after rollback

#### Step 6.2: Model Testing

Create tests for:
1. `LocationVendorNote` model
   - Creating notes
   - Updating notes
   - Deleting notes
   - Unique constraint (one note per location-vendor pair)

2. `VendorContact` model
   - Creating contacts (with at least email or phone required)
   - Contact role field (optional)
   - Multiple contacts per location-vendor pair
   - Updating contacts
   - Deleting contacts
   - Validation: at least one of email or phone must be provided

3. `Vendor` model relationships
   - `locationNotes()` relationship
   - `contacts()` relationship
   - `noteForLocation()` method
   - `contactsForLocation()` method

#### Step 6.3: Controller Testing

Create tests for:
1. `LocationVendorNoteController`
   - Store/update notes (authorization)
   - Delete notes (authorization)

2. `VendorContactController`
   - Create contacts (authorization)
   - Update contacts (authorization, ownership validation)
   - Delete contacts (authorization, ownership validation)
   - Multiple contacts per vendor

3. `VendorController` updates
   - Show method with location context
   - Create/update with new field names

#### Step 6.4: End-to-End Testing

Test scenarios:
1. **Global Vendor Management**:
   - Create global vendor with customer service info
   - View vendor from different locations
   - Verify customer service info is visible to all

2. **Location-Specific Notes**:
   - Add note for vendor at Location A
   - Verify note is visible at Location A
   - Verify note is NOT visible at Location B
   - Update note at Location A
   - Delete note at Location A

3. **Location-Specific Contacts**:
   - Add contact for vendor at Location A
   - Add different contact for same vendor at Location B
   - Verify Location A only sees their contact
   - Verify Location B only sees their contact
   - Add multiple contacts at Location A
   - Edit contact at Location A
   - Delete contact at Location A

4. **Vendor Creation**:
   - Create vendor with only name and website (all other fields optional)
   - Verify customer service email and phone are optional
   - Verify validation works correctly

---

### Phase 7: Migration Execution Plan

#### Pre-Migration Checklist
- [ ] Backup production database
- [ ] Test migrations on staging environment
- [ ] Verify all tests pass
- [ ] Review migration SQL for performance
- [ ] Plan maintenance window if needed

#### Migration Order
1. Run migration 1: Create `location_vendor_notes` table
2. Run migration 2: Create `vendor_contacts` table
3. Run migration 3: Migrate existing data from `vendors` and `vendor_relationships`
4. Verify data migration was successful
5. Run migration 4: Refactor `vendors` table (rename columns, drop contact_name)
6. Run migration 5: Drop `vendor_relationships` table

#### Post-Migration Verification
- [ ] Verify all vendor data is accessible
- [ ] Verify location-specific notes are correct
- [ ] Verify location-specific contacts are correct (including contact_role field)
- [ ] Verify `vendor_relationships` table has been removed
- [ ] Verify `VendorRelationship` model has been deleted
- [ ] Run full test suite
- [ ] Perform manual smoke tests

---

## Data Privacy & Security Considerations

1. **Location Isolation**: Location-specific notes and contacts are strictly isolated by `location_id`
2. **Authorization**: All controller methods check `manageInventory` permission
3. **Ownership Validation**: Contact update/delete methods verify the contact belongs to the location
4. **Cascade Deletes**:
   - Deleting a location cascades to delete its vendor notes and contacts
   - Deleting a vendor cascades to delete all associated notes and contacts

---

## Backward Compatibility

### Breaking Changes
1. **API Changes**:
   - `vendors.email` → `vendors.customer_service_email`
   - `vendors.phone` → `vendors.customer_service_phone`
   - `vendors.contact_name` removed (moved to `vendor_contacts`)
   - **`vendor_relationships` table completely removed**
   - `VendorRelationship` model deleted

2. **Validation Changes**:
   - Vendor creation now only requires `name` (website is optional)
   - Vendor contact creation requires `contact_name` and at least one of `contact_email` or `contact_phone`
   - Added `contact_role` field to vendor contacts (optional)

### Migration Path
- All existing data will be migrated automatically
- Frontend components will be updated to use new field names
- No manual intervention required for existing data

---

## Success Metrics

1. **Data Integrity**:
   - ✅ All existing vendor contact data migrated successfully
   - ✅ All existing vendor relationship notes migrated successfully
   - ✅ No data loss during migration

2. **Functionality**:
   - ✅ Global vendor information is shared across all locations
   - ✅ Location-specific notes are private to each location
   - ✅ Location-specific contacts are private to each location
   - ✅ Multiple contacts per vendor per location are supported

3. **Testing**:
   - ✅ All unit tests pass
   - ✅ All integration tests pass
   - ✅ All end-to-end tests pass

4. **Performance**:
   - ✅ No significant performance degradation
   - ✅ Proper indexes on foreign keys
   - ✅ Efficient queries for location-specific data

---

## Timeline Estimate

- **Phase 1** (Database Schema): 2-3 hours
- **Phase 2** (Models): 1-2 hours
- **Phase 3** (Controllers): 2-3 hours
- **Phase 4** (Routes): 30 minutes
- **Phase 5** (Frontend): 4-6 hours
- **Phase 6** (Testing): 4-6 hours
- **Phase 7** (Migration Execution): 1-2 hours

**Total Estimated Time**: 15-23 hours

---

## Questions for Review

1. **Data Migration**: Should we preserve the original contact data in `vendors` table for a grace period, or remove it immediately after migration?

Remove it immediately after migration.

2. **Default Location for Global Vendors**: When migrating contacts from global vendors (where `location_id` is null), which location should we assign them to? Options:
   - Create a "System" location
   - Assign to the location of the user who created the vendor
   - Skip migration for global vendor contacts (recommended)

Skip migration for global vendor contacts.

3. **UI/UX**: Should location-specific notes and contacts be displayed on:
   - The global vendor show page (when accessed from a location context)?
   - A separate location-specific vendor page?
   - Both?

The global vendor show page (when accessed from a location context).

4. **Permissions**: Should we create a separate permission for managing vendor contacts, or use the existing `manageInventory` permission?

It should use the existing `manageInventory` permission.

5. **Contact Role Examples**: Should we provide a predefined list of contact roles (dropdown), or allow free-form text entry? Suggested roles:
   - Sales Representative
   - Account Manager
   - Technical Support
   - Customer Service
   - Billing/Accounts Payable
   - Other (free-form)

Allow free-form text entry.

---

## Next Steps

1. **Review this plan** and provide feedback
2. **Answer the questions** above
3. **Approve the plan** to proceed with implementation
4. **Begin Phase 1** (Database Schema Changes)
