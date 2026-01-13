# Quick Fix for Upload Error

## TL;DR - The Problem

**PHP upload limit (2MB) is smaller than Laravel's limit (5MB)**

Files larger than 2MB fail silently before reaching Laravel.

---

## Quick Fix (Choose One)

### Option A: Increase PHP Limit (Recommended)

1. Find php.ini:
   ```bash
   php --ini
   ```

2. Edit and change:
   ```ini
   upload_max_filesize = 10M
   post_max_size = 10M
   ```

3. Restart server:
   ```bash
   # Sail
   ./vendor/bin/sail restart
   
   # Valet
   valet restart
   
   # Built-in
   # Stop and restart: php artisan serve
   ```

### Option B: Reduce Laravel Limit

Edit `app/Http/Controllers/ItemImportController.php` line 70:
```php
'max:2048', // 2MB (was 5120)
```

Edit `resources/js/Pages/Locations/Items/Import/Steps/UploadStep.vue` line 31:
```javascript
const maxFileSize = 2 * 1024 * 1024; // 2MB (was 5MB)
```

Then rebuild frontend:
```bash
npm run build
```

---

## Verify Fix

```bash
php -i | grep upload_max_filesize
```

Should show at least `5M` or higher.

---

## Test Upload

1. Use the provided `test-import.csv` file (182 bytes - very small)
2. Navigate to: Location → Items → Import Items
3. Upload the test file
4. Check browser console (F12) for errors
5. Check logs: `tail -f storage/logs/laravel.log`

---

## What Was Fixed

✅ Added error handling to upload controller
✅ Added detailed error logging
✅ Better error messages to frontend
✅ Storage validation checks

Now you'll see specific errors instead of generic "An error occurred" message.

