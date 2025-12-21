# Implementation Plan: Remove Supplier Location Type

## 1. Summary

This plan outlines the removal of the `is_supplier` location type functionality from the TIMS codebase. Currently, locations can be designated as either "Team" (default) or "Supplier" locations via the `is_supplier` boolean field. Supplier locations were intended to behave differently by absorbing payments rather than accumulating balance.

**Why this is being removed:**
- All locations should behave uniformly as team locations
- There is no need to distinguish between "Team" and "Supplier" location types
- Simplifies the location model and reduces unnecessary complexity

**Current behavior being removed:**
- `is_supplier` boolean field on the `locations` table
- UI display showing "Supplier" vs "Team" location type badges
- Admin-only checkbox to toggle supplier status
- Any special handling for supplier locations (Note: currently no business logic uses this field)

---

## 2. Database Changes

### New Migration Required
**File to create:** `database/migrations/YYYY_MM_DD_HHMMSS_remove_is_supplier_from_locations_table.php`

```php
public function up(): void
{
    Schema::table('locations', function (Blueprint $table) {
        $table->dropColumn('is_supplier');
    });
}

public function down(): void
{
    Schema::table('locations', function (Blueprint $table) {
        $table->boolean('is_supplier')->default(false)->after('settings');
    });
}
```

### Original Migration (historical reference only - no changes needed)
- `database/migrations/2025_12_10_162615_add_inventory_only_to_locations_table.php` - Added the `is_supplier` column (will remain as historical record)

---

## 3. Backend Changes

### 3.1 Model Updates

**File:** `app/Models/Location.php`
- **Line 20:** Remove `'is_supplier'` from `$fillable` array
- **Line 30:** Remove `'is_supplier' => 'boolean'` from `casts()` method

### 3.2 Controller Updates

**File:** `app/Http/Controllers/LocationController.php`
- **Line 105:** Remove `'is_supplier' => $location->is_supplier,` from `show()` method data
- **Line 136:** Remove `'is_supplier' => $location->is_supplier,` from `edit()` method data
- **Line 154:** Remove `'is_supplier' => 'boolean',` from `update()` validation rules
- **Lines 158-161:** Remove the global admin check logic for `is_supplier`:
  ```php
  // Only global admins can set is_supplier
  if (!$request->user()->isAdmin()) {
      unset($validated['is_supplier']);
  }
  ```

### 3.3 Other Backend Files
- **No other backend files reference `is_supplier`** (confirmed via grep search)
- The `TransferController.php` and `TrustAccountController.php` do NOT use `is_supplier` in any business logic

---

## 4. Frontend Changes

### 4.1 Show.vue Component

**File:** `resources/js/Pages/Locations/Show.vue`
- **Line 12:** Remove `is_supplier: boolean;` from the Location interface
- **Lines 107-115:** Remove the "Location Type" display section:
  ```vue
  <div>
      <dt class="text-sm font-medium text-gray-500">Location Type</dt>
      <dd class="mt-1 text-sm">
          <span v-if="location.is_supplier" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
              Supplier
          </span>
          <span v-else class="text-gray-900">Team</span>
      </dd>
  </div>
  ```

### 4.2 Edit.vue Component

**File:** `resources/js/Pages/Locations/Edit.vue`
- **Line 15:** Remove `is_supplier: boolean;` from the Location interface
- **Line 29:** Remove `is_supplier: props.location.is_supplier,` from the form object
- **Lines 115-126:** Remove the supplier toggle section (admin-only checkbox):
  ```vue
  <!-- Supplier toggle - only visible to global admins -->
  <div v-if="isGlobalAdmin" class="flex items-center">
      <input
          id="is_supplier"
          v-model="form.is_supplier"
          type="checkbox"
          class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
      />
      <label for="is_supplier" class="ml-2 text-sm text-gray-600">
          Supplier location (does not accumulate balance - absorbs payments)
      </label>
  </div>
  ```

### 4.3 Built Assets
- **Files:** `public/build/assets/Show-fnff8Orb.js` and `public/build/assets/Edit-Cki6XPVH.js`
- These will be automatically regenerated when Vite rebuilds the frontend

---

## 5. Factory and Seeder Changes

### 5.1 LocationFactory

**File:** `database/factories/LocationFactory.php`
- **No changes needed** - The factory does not currently include `is_supplier`

### 5.2 LocationSeeder

**File:** `database/seeders/LocationSeeder.php`
- **Line 22:** Remove `'is_supplier' => true,` from Central Supply creation
- **Line 31:** Remove `'is_supplier' => false,` from Team Alpha creation
- **Line 40:** Remove `'is_supplier' => false,` from Team Beta creation

---

## 6. Test Changes

- **No test files reference `is_supplier`** (confirmed via grep search of `tests/` directory)
- No test changes required

---

## 7. Documentation Updates

**File:** `README.md`
- **Lines 118-121:** Remove the "Location Types" section:
  ```markdown
  ### Location Types

  - **Team Locations**: Regular locations with a balance that increases/decreases with transfers
  - **Supplier Locations**: Central organizations that provision inventory. They don't accumulate balance - payments are absorbed. Set via `is_supplier = true` (admin only)
  ```

---

## 8. Implementation Order

1. Create and run database migration to drop `is_supplier` column
2. Update `app/Models/Location.php` (remove from fillable and casts)
3. Update `app/Http/Controllers/LocationController.php` (remove from show, edit, update)
4. Update `resources/js/Pages/Locations/Show.vue` (remove interface property and display)
5. Update `resources/js/Pages/Locations/Edit.vue` (remove interface property, form field, and checkbox)
6. Update `database/seeders/LocationSeeder.php` (remove is_supplier from all seeds)
7. Update `README.md` (remove Location Types section)
8. Rebuild frontend assets (Vite)
9. Run tests to verify no regressions

---

## 9. Verification Steps

After implementation:
1. Run `php artisan migrate` to apply the migration
2. Run `npm run build` to rebuild frontend assets
3. Run `php artisan test` to verify all tests pass
4. Manually verify:
   - Location show page no longer displays "Location Type"
   - Location edit page no longer shows supplier checkbox (even for global admins)
   - Locations can still be created and updated without issues

---

## Awaiting Approval

Please review this implementation plan and confirm approval before proceeding with the code changes.

