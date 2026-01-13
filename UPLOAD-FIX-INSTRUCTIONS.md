# Item Import Upload Error - Fix Instructions

## Problem Identified

Your upload is failing due to a **PHP upload limit mismatch**:

- **Laravel allows**: 5MB files (`max:5120` in validation)
- **PHP allows**: Only 2MB files (`upload_max_filesize = 2M`)

Files larger than 2MB fail silently at the PHP level before reaching Laravel.

---

## Solution 1: Increase PHP Upload Limits (Recommended)

### For Development (php.ini)

1. Find your `php.ini` file:
   ```bash
   php --ini
   ```

2. Edit the file and update these values:
   ```ini
   upload_max_filesize = 10M
   post_max_size = 10M
   max_file_uploads = 20
   ```

3. Restart your web server:
   ```bash
   # For Laravel Sail
   ./vendor/bin/sail restart
   
   # For Valet
   valet restart
   
   # For built-in PHP server
   # Just stop and restart: php artisan serve
   ```

### For Production (.htaccess or nginx)

**Apache (.htaccess):**
```apache
php_value upload_max_filesize 10M
php_value post_max_size 10M
```

**Nginx (in server block):**
```nginx
client_max_body_size 10M;
```

---

## Solution 2: Reduce Laravel's File Size Limit

If you can't change PHP settings, reduce the Laravel limit to match:

**File:** `app/Http/Controllers/ItemImportController.php`

Change line 70 from:
```php
'max:5120', // 5MB
```

To:
```php
'max:2048', // 2MB
```

**Also update the frontend validation:**

**File:** `resources/js/Pages/Locations/Items/Import/Steps/UploadStep.vue`

Change line 31 from:
```javascript
const maxFileSize = 5 * 1024 * 1024; // 5MB
```

To:
```javascript
const maxFileSize = 2 * 1024 * 1024; // 2MB
```

---

## Verification Steps

1. **Check current PHP limits:**
   ```bash
   php -i | grep -E "upload_max_filesize|post_max_size"
   ```

2. **Test with the provided test file:**
   - The `test-import.csv` file (182 bytes) should work fine
   - Try uploading it through the web interface

3. **Monitor logs during upload:**
   ```bash
   tail -f storage/logs/laravel.log
   ```

4. **Check browser console:**
   - Open DevTools (F12)
   - Go to Console tab
   - Look for JavaScript errors
   - Go to Network tab
   - Try upload and check the response

---

## Additional Improvements Made

I've also added better error handling to the upload controller:

✅ **Added try-catch block** to `uploadFile()` method
✅ **Added error logging** for debugging
✅ **Added storage validation** to check if file was stored successfully
✅ **Better error messages** returned to frontend

These changes will now show specific error messages instead of the generic "An error occurred" message.

---

## Testing the Fix

1. **Start the application:**
   ```bash
   php artisan serve
   # or
   npm run dev
   ```

2. **Navigate to the import page:**
   - Go to any location
   - Click "Items" → "Import Items"

3. **Try uploading `test-import.csv`:**
   - This small file should work
   - If it fails, check the browser console and Laravel logs

4. **Check the logs:**
   ```bash
   tail -20 storage/logs/laravel.log
   ```

---

## Common Issues & Solutions

### Issue: "Failed to store uploaded file"
**Solution:** Check storage permissions:
```bash
chmod -R 755 storage/app/private/imports
```

### Issue: "CSRF token mismatch"
**Solution:** Clear cache and regenerate key:
```bash
php artisan config:clear
php artisan cache:clear
```

### Issue: "Unauthorized" or 403 error
**Solution:** Make sure you're logged in as an admin or inventory manager

### Issue: File uploads but parsing fails
**Solution:** Check file format:
- Must be CSV or XLSX
- First row must contain headers
- Headers should match importable fields

---

## Need More Help?

Run the diagnostic script:
```bash
./diagnose-import.sh
```

This will check:
- Storage permissions
- Disk space
- PHP upload limits
- Recent errors
- Test file status

