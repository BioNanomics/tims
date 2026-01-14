# Item Import Select Field Debugging Guide

## Problem
Getting validation error: `Custom field 'Head Type' must be one of: Flat, Button, Cap, Hex, Shaft End`
Even though the CSV contains: `Button`

## Step-by-Step Debugging

### Step 1: Check Your Custom Field Definition

Run this command to inspect your custom field definitions:

```bash
php artisan debug:custom-fields YOUR_LOCATION_ID
```

This will show you:
- The exact field name (including any hidden whitespace)
- The exact options (including any hidden whitespace)
- Hex representation to detect invisible characters

**Look for:**
- Extra spaces in field name: `"Head Type "` vs `"Head Type"`
- Extra spaces in options: `"Button "` vs `"Button"`
- Non-breaking spaces or other invisible characters

### Step 2: Check the Import Session Data

1. Start an import in the UI
2. After uploading your CSV, check the Laravel logs:

```bash
tail -f storage/logs/laravel.log
```

3. Look for log entries like:
```
Select field validation
  field: Head Type
  value: Button
  trimmed_value: Button
  value_lower: button
  options: ["Flat", "Button", "Cap", "Hex", "Shaft End"]
  options_lower: ["flat", "button", "cap", "hex", "shaft end"]
  match: true/false
```

### Step 3: Common Issues and Solutions

#### Issue 1: Field Name Mismatch
**Symptom:** The field name in your CSV doesn't exactly match the category definition

**Check:**
```sql
SELECT id, name, custom_fields 
FROM categories 
WHERE location_id = YOUR_LOCATION_ID 
AND custom_fields IS NOT NULL;
```

**Solution:** Ensure the CSV header exactly matches the field name in the database

#### Issue 2: Options Array Has Extra Whitespace
**Symptom:** Options like `["Flat ", "Button ", ...]` with trailing spaces

**Check:** Use the debug command above to see hex values

**Solution:** Update the category to remove whitespace:
```php
// In tinker: php artisan tinker
$category = Category::find(CATEGORY_ID);
$customFields = $category->custom_fields;
$customFields[0]['options'] = array_map('trim', $customFields[0]['options']);
$category->custom_fields = $customFields;
$category->save();
```

#### Issue 3: CSV Has Invisible Characters
**Symptom:** The CSV value looks like "Button" but has hidden characters

**Check:** Open CSV in a hex editor or run:
```bash
hexdump -C your_file.csv | grep Button
```

**Solution:** Re-export the CSV or clean it:
```bash
# Remove BOM and normalize line endings
sed '1s/^\xEF\xBB\xBF//' your_file.csv > clean_file.csv
```

#### Issue 4: Category Not Assigned to Item
**Symptom:** The custom field validation uses global definitions, but the item isn't assigned to the category

**Check:** Ensure your CSV has the Categories column with the correct category name

**Solution:** Add the category name to your CSV:
```csv
Name,Quantity,Head Type,Categories
Test Item,10,Button,Fasteners
```

### Step 4: Test with Minimal Example

Create a test CSV with just one row:

```csv
Name,Quantity,Head Type,Categories
Test Screw,10,Button,Fasteners
```

Try importing this. If it works, the issue is with your original CSV file.

### Step 5: Clear Caches

Sometimes Laravel caches can cause issues:

```bash
php artisan cache:clear
php artisan config:clear
php artisan view:clear
php artisan route:clear
```

### Step 6: Check Database Directly

```sql
-- Get the category with custom fields
SELECT id, name, custom_fields 
FROM categories 
WHERE location_id = YOUR_LOCATION_ID 
AND name = 'Fasteners';

-- Check if there are multiple categories with the same field name
SELECT c.id, c.name, cf.value->>'name' as field_name, cf.value->>'options' as options
FROM categories c
CROSS JOIN LATERAL jsonb_array_elements(c.custom_fields) cf
WHERE c.location_id = YOUR_LOCATION_ID
AND cf.value->>'name' = 'Head Type';
```

## Quick Fix: Recreate the Custom Field

If all else fails, try recreating the custom field:

1. Go to Categories → Edit your category
2. Delete the "Head Type" custom field
3. Add it again with these exact values:
   - Name: `Head Type` (no extra spaces)
   - Type: `Select`
   - Options: `Flat`, `Button`, `Cap`, `Hex`, `Shaft End` (no extra spaces)
4. Save
5. Try importing again

## Still Not Working?

If you've tried all the above and it's still not working, please provide:

1. Output of `php artisan debug:custom-fields YOUR_LOCATION_ID`
2. The exact CSV file (first few rows)
3. The Laravel log output during import
4. Screenshot of the category custom field configuration in the UI

This will help identify the exact issue.

