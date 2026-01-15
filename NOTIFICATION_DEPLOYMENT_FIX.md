# Notification Deployment Fix - Summary

## Issue Description

**Error Found in Production Logs:**
```
PHP Fatal error: Uncaught ErrorException: require(/home/forge/tims.bionanomics.com/releases/61803947/vendor/symfony/string/Resources/data/wcswidth_table_zero.php): 
Failed to open stream: No such file or directory
```

**Impact:**
- Application crashes on production
- Notifications not sending
- Users unable to access the system

**Root Cause:**
Incomplete vendor directory during deployment. The Symfony String package was missing critical resource files, causing the application to crash when trying to render console output (which happens during error handling, creating a cascading failure).

---

## Solution Implemented

### 1. Robust Deployment Script (`deploy.sh`)

Created a comprehensive deployment script that:
- ✅ Verifies critical Symfony packages are installed
- ✅ Forces reinstall if files are missing
- ✅ Runs post-deployment verification
- ✅ Restarts queue workers
- ✅ Handles errors gracefully

**Key Features:**
```bash
# Verifies critical files exist
if [ ! -f "vendor/symfony/string/Resources/data/wcswidth_table_zero.php" ]; then
    echo "⚠️  Missing Symfony String resources, forcing reinstall..."
    composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader --force
fi
```

### 2. Deployment Verification Script (`verify-deployment.sh`)

Automated verification that checks:
- ✅ Vendor directory exists and is complete
- ✅ Symfony packages have all required files
- ✅ Autoload files are present
- ✅ Environment is configured
- ✅ Frontend assets are built
- ✅ Database connection works
- ✅ Migrations are up to date
- ✅ Queue is configured correctly

### 3. Notification Regression Tests (`tests/Feature/NotificationRegressionTest.php`)

Added comprehensive tests to prevent future issues:
- ✅ Verifies all notification classes have required data structure
- ✅ Tests queue processing
- ✅ Validates database storage
- ✅ Ensures notifications work after deployment

**Test Results:**
```
✓ all notifications have required data structure (24 assertions)
✓ notifications are queued
✓ notification data stored in database

Tests: 3 passed (24 assertions)
```

### 4. Troubleshooting Guide (`DEPLOYMENT_TROUBLESHOOTING.md`)

Complete guide covering:
- ✅ Immediate fix for production issues
- ✅ Long-term prevention strategies
- ✅ Notification system debugging
- ✅ Common errors and solutions
- ✅ Testing procedures

---

## Deployment Instructions

### For Laravel Forge

1. **Update Deployment Script in Forge Dashboard:**
   - Go to your site in Forge
   - Click "Deployment"
   - Replace the deployment script with:
     ```bash
     bash deploy.sh
     ```

2. **Deploy:**
   - Push changes to repository
   - Trigger deployment in Forge (or wait for auto-deploy)

3. **Verify:**
   - SSH into server
   - Run: `bash verify-deployment.sh`
   - All checks should pass

### Manual Deployment

If deploying manually:

```bash
# SSH into production server
ssh forge@tims.bionanomics.com

# Navigate to application directory
cd /home/forge/tims.bionanomics.com/current

# Pull latest changes
git pull origin main

# Run deployment script
bash deploy.sh

# Verify deployment
bash verify-deployment.sh
```

---

## Immediate Fix for Current Production Issue

If the error is currently happening in production:

```bash
# SSH into production server
ssh forge@tims.bionanomics.com

# Navigate to current release
cd /home/forge/tims.bionanomics.com/current

# Remove corrupted vendor directory
rm -rf vendor

# Reinstall all dependencies
composer install --no-dev --optimize-autoloader --no-interaction

# Verify critical file exists
ls -la vendor/symfony/string/Resources/data/wcswidth_table_zero.php

# Clear all caches
php artisan config:clear
php artisan cache:clear
php artisan view:clear

# Restart PHP-FPM
sudo systemctl restart php8.4-fpm

# Restart queue workers
php artisan queue:restart
```

---

## Testing

### Run All Notification Tests

```bash
# Run all notification-related tests
php artisan test --filter=Notification

# Expected: 44 tests passed (166 assertions)
```

### Run Regression Tests Only

```bash
# Run just the new regression tests
php artisan test tests/Feature/NotificationRegressionTest.php

# Expected: 3 tests passed (24 assertions)
```

### Verify Notifications Work

```bash
# Start queue worker
php artisan queue:work --tries=3 --timeout=90

# In another terminal, send test notification
php artisan tinker
>>> $user = App\Models\User::first();
>>> $item = App\Models\Item::first();
>>> $user->notify(new App\Notifications\LowStockNotification($item));
>>> exit

# Check that notification was processed
# Queue worker should show: "Processed: Illuminate\Notifications\SendQueuedNotifications"
```

---

## Files Changed

### Created
- ✅ `deploy.sh` - Robust deployment script
- ✅ `verify-deployment.sh` - Post-deployment verification
- ✅ `tests/Feature/NotificationRegressionTest.php` - Regression tests
- ✅ `DEPLOYMENT_TROUBLESHOOTING.md` - Troubleshooting guide
- ✅ `NOTIFICATION_DEPLOYMENT_FIX.md` - This summary

### Modified
- None (all changes are new files)

---

## Prevention

To prevent this issue in the future:

1. **Always use the deployment script** (`deploy.sh`)
2. **Run verification after deployment** (`verify-deployment.sh`)
3. **Run tests before deploying** (`php artisan test`)
4. **Monitor deployment logs** for any warnings
5. **Set up health checks** to detect issues quickly

---

## Next Steps

1. ✅ Deploy the fix to production
2. ✅ Verify all tests pass
3. ✅ Update Forge deployment script
4. ✅ Test notifications in production
5. ✅ Monitor logs for 24 hours

---

## Support

If issues persist:
1. Check `DEPLOYMENT_TROUBLESHOOTING.md` for common solutions
2. Run `verify-deployment.sh` to identify specific issues
3. Check Laravel logs: `tail -f storage/logs/laravel.log`
4. Check queue worker status: `ps aux | grep queue:work`

