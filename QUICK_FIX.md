# Quick Fix for Import Validation Error

## The Problem
Error: `Custom field 'Head Type' must be one of: Flat, Button, Cap, Hex, Shaft End`
CSV contains: `Button`

## Quick Diagnosis (30 seconds)

### Step 1: Check your custom field definition
```bash
php artisan debug:custom-fields YOUR_LOCATION_ID
```

Look for the "Head Type" field and check if the options have extra spaces:
```
Options:
  [0] 'Flat ' (length: 5, hex: 466c617420)  ← EXTRA SPACE!
  [1] 'Button ' (length: 7, hex: 427574746f6e20)  ← EXTRA SPACE!
```

### Step 2: If you see extra spaces, fix them

```bash
php artisan tinker
```

```php
// Find your category
$category = Category::where('name', 'Fasteners')->first();

// Get custom fields
$customFields = $category->custom_fields;

// Trim all option values
foreach ($customFields as &$field) {
    if ($field['name'] === 'Head Type' && isset($field['options'])) {
        $field['options'] = array_map('trim', $field['options']);
    }
}

// Save
$category->custom_fields = $customFields;
$category->save();

// Verify
print_r($category->custom_fields);
```

### Step 3: Try importing again

Your import should now work!

## Alternative: Recreate the Field

If the above doesn't work, recreate the custom field:

1. Go to **Categories** → **Edit Fasteners**
2. **Delete** the "Head Type" custom field
3. **Add** it again with these exact values:
   - Name: `Head Type`
   - Type: `Select`
   - Options: `Flat`, `Button`, `Cap`, `Hex`, `Shaft End`
4. **Save**
5. Try importing again

## Still Not Working?

Check the Laravel logs during import:
```bash
tail -f storage/logs/laravel.log
```

Look for entries like:
```
Select field validation
  field: Head Type
  value: Button
  match: false  ← This tells you why it's failing
```

Then see `IMPORT_DEBUG_GUIDE.md` for detailed troubleshooting.

