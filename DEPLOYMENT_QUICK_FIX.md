# Quick Fix for Production Deployment Error

## 🚨 Emergency Fix (5 minutes)

If production is down with the Symfony String error:

```bash
# 1. SSH into server
ssh forge@tims.bionanomics.com

# 2. Navigate to app
cd /home/forge/tims.bionanomics.com/current

# 3. Fix vendor directory
rm -rf vendor
composer install --no-dev --optimize-autoloader --no-interaction

# 4. Restart services
php artisan config:clear
php artisan cache:clear
sudo systemctl restart php8.4-fpm
php artisan queue:restart

# 5. Verify fix
ls -la vendor/symfony/string/Resources/data/wcswidth_table_zero.php
# Should show the file exists
```

**Done!** Application should be working now.

---

## 🔧 Long-term Fix (10 minutes)

### Step 1: Update Deployment Script in Laravel Forge

1. Go to Forge dashboard
2. Select your site
3. Click "Deployment"
4. Replace deployment script with:
   ```bash
   bash deploy.sh
   ```
5. Save

### Step 2: Deploy the Fix

```bash
# On your local machine
git add deploy.sh verify-deployment.sh tests/Feature/NotificationRegressionTest.php
git add DEPLOYMENT_TROUBLESHOOTING.md NOTIFICATION_DEPLOYMENT_FIX.md
git commit -m "Add robust deployment scripts and notification regression tests"
git push origin main
```

### Step 3: Verify

```bash
# SSH into server
ssh forge@tims.bionanomics.com
cd /home/forge/tims.bionanomics.com/current

# Run verification
bash verify-deployment.sh

# Should show all green checkmarks ✅
```

---

## ✅ Verification Checklist

After deploying the fix:

- [ ] Application loads without errors
- [ ] Can log in successfully
- [ ] Notifications appear in the UI
- [ ] Queue worker is running
- [ ] No errors in logs: `tail -f storage/logs/laravel.log`

---

## 📊 Test Notifications

```bash
# Start queue worker (if not running)
php artisan queue:work --tries=3 --timeout=90 &

# Send test notification
php artisan tinker
>>> $user = App\Models\User::first();
>>> $item = App\Models\Item::first();
>>> $user->notify(new App\Notifications\LowStockNotification($item));
>>> exit

# Check notifications in the app (bell icon)
```

---

## 📚 Full Documentation

For detailed information, see:
- `NOTIFICATION_DEPLOYMENT_FIX.md` - Complete fix summary
- `DEPLOYMENT_TROUBLESHOOTING.md` - Troubleshooting guide
- `NOTIFICATIONS.md` - Notification system documentation

---

## 🆘 Still Having Issues?

1. Check logs: `tail -f storage/logs/laravel.log`
2. Verify queue: `ps aux | grep queue:work`
3. Check database: `php artisan db:show`
4. Run tests: `php artisan test --filter=Notification`
5. See `DEPLOYMENT_TROUBLESHOOTING.md` for more solutions

