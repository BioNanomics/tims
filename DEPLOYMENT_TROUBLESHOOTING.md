# Deployment Troubleshooting Guide

## Critical Issue: Missing Symfony String Resources

### Symptoms
```
PHP Fatal error: Uncaught ErrorException: require(/path/to/vendor/symfony/string/Resources/data/wcswidth_table_zero.php): 
Failed to open stream: No such file or directory
```

### Root Cause
Incomplete or corrupted vendor directory during deployment. This happens when:
- Composer install fails silently
- Deployment script doesn't verify package integrity
- Network issues during package download
- Insufficient disk space or permissions

### Solution

#### Immediate Fix (Production Server)
```bash
# SSH into production server
ssh forge@tims.bionanomics.com

# Navigate to current release
cd /home/forge/tims.bionanomics.com/current

# Remove vendor directory
rm -rf vendor

# Reinstall all dependencies
composer install --no-dev --optimize-autoloader --no-interaction

# Verify critical files exist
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

#### Long-term Fix: Use Deployment Script
The project now includes a robust deployment script that prevents this issue:

```bash
# In Laravel Forge, set the deployment script to:
bash deploy.sh
```

This script:
- Verifies Symfony packages are installed correctly
- Forces reinstall if critical files are missing
- Runs post-deployment verification
- Restarts queue workers

---

## Notification System Issues

### Issue: Notifications Not Sending

#### Checklist
1. **Queue Worker Running?**
   ```bash
   # Check if queue worker is running
   ps aux | grep "queue:work"
   
   # If not running, start it
   php artisan queue:work --tries=3 --timeout=90 --daemon
   ```

2. **Queue Configuration Correct?**
   ```bash
   # Check queue driver
   php artisan tinker
   >>> config('queue.default')
   # Should be 'database' or 'redis', NOT 'sync'
   ```

3. **Failed Jobs?**
   ```bash
   # Check for failed jobs
   php artisan queue:failed
   
   # Retry failed jobs
   php artisan queue:retry all
   ```

4. **Database Connection?**
   ```bash
   # Test database connection
   php artisan db:show
   ```

### Issue: Queue Worker Stops After Deployment

**Cause**: Queue workers need to be restarted after code changes.

**Solution**:
```bash
# Gracefully restart queue workers
php artisan queue:restart

# Or if using Supervisor
sudo supervisorctl restart all
```

---

## Deployment Verification

### Run Verification Script
```bash
bash verify-deployment.sh
```

This checks:
- ✅ Vendor directory exists
- ✅ Symfony packages are complete
- ✅ Autoload files present
- ✅ Environment configured
- ✅ Frontend assets built
- ✅ Database connection works
- ✅ Migrations up to date
- ✅ Queue configured correctly

### Manual Verification Steps

1. **Check Application Health**
   ```bash
   curl -I https://tims.bionanomics.com
   # Should return 200 OK
   ```

2. **Test Notification System**
   ```bash
   php artisan tinker
   >>> $user = App\Models\User::first();
   >>> $item = App\Models\Item::first();
   >>> $user->notify(new App\Notifications\LowStockNotification($item));
   >>> DB::table('jobs')->count()
   # Should show 1 pending job
   ```

3. **Check Logs**
   ```bash
   tail -f storage/logs/laravel.log
   ```

---

## Laravel Forge Specific

### Deployment Script Configuration

In Laravel Forge dashboard:
1. Go to your site
2. Click "Deployment"
3. Set deployment script to:
   ```bash
   bash deploy.sh
   ```

### Environment Variables

Ensure these are set in Forge:
- `APP_ENV=production`
- `APP_DEBUG=false`
- `QUEUE_CONNECTION=database` (or redis)
- `MAIL_MAILER=mailgun` (for email notifications)

### Queue Worker Configuration

In Forge, set up a daemon:
- Command: `php artisan queue:work --tries=3 --timeout=90`
- User: `forge`
- Directory: `/home/forge/tims.bionanomics.com/current`

---

## Common Errors and Solutions

### Error: "Class not found"
**Solution**: Run `composer dump-autoload --optimize`

### Error: "No application encryption key"
**Solution**: Run `php artisan key:generate`

### Error: "SQLSTATE connection refused"
**Solution**: Check database credentials in `.env`

### Error: "Mix manifest not found"
**Solution**: Run `npm ci && npm run build`

---

## Testing After Deployment

Run the full test suite to verify everything works:

```bash
# Run all tests
php artisan test

# Run notification-specific tests
php artisan test --filter=Notification

# Run regression tests
php artisan test tests/Feature/NotificationRegressionTest.php
```

All tests should pass before considering deployment successful.

