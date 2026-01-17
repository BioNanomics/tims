# Production Database Setup - Quick Reference

## 🚀 Quick Start (5 Minutes)

### Step 1: Update .env File

```bash
# Production Database Settings
DB_CONNECTION=mysql
DB_HOST=your-production-db-host.com
DB_PORT=3306
DB_DATABASE=tims_production
DB_USERNAME=tims_user
DB_PASSWORD=your-secure-password

# Connection Resilience (NEW - prevents "MySQL server has gone away")
DB_TIMEOUT=5
DB_PERSISTENT=false
DB_POOL_MIN=1
DB_POOL_MAX=10
```

### Step 2: Update MySQL Configuration

**Edit `/etc/mysql/my.cnf` or `/etc/my.cnf`:**

```ini
[mysqld]
# Prevent connection timeouts
wait_timeout = 28800
interactive_timeout = 28800

# Handle large data
max_allowed_packet = 64M

# Connection limits
max_connections = 200

# Performance
innodb_buffer_pool_size = 1G
```

**Restart MySQL:**
```bash
sudo systemctl restart mysql
```

### Step 3: Deploy Code

```bash
# Pull latest code
git pull origin main

# Install dependencies
composer install --no-dev --optimize-autoloader

# Clear all caches
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear

# Restart queue workers (if using)
php artisan queue:restart
```

### Step 4: Verify

```bash
# Test database connection
php artisan tinker
>>> DB::connection()->getPdo();
>>> DB::select('SELECT 1');
>>> exit

# Check logs
tail -f storage/logs/laravel.log
```

## ✅ What Was Fixed

### Files Modified

1. **config/database.php**
   - Added PDO timeout settings
   - Added connection pool configuration
   - Set session timeout variables

2. **app/Http/Middleware/EnsureDatabaseConnection.php** (NEW)
   - Checks connection before each request
   - Auto-reconnects on connection loss
   - Logs connection issues

3. **app/Providers/DatabaseServiceProvider.php** (NEW)
   - Monitors slow queries
   - Handles reconnection during query execution
   - Comprehensive error logging

4. **app/Providers/AppServiceProvider.php**
   - Added database error handling
   - Production-specific configuration

5. **bootstrap/app.php**
   - Registered EnsureDatabaseConnection middleware

## 🔍 Monitoring

### Check Connection Health

```bash
# View connection logs
tail -f storage/logs/laravel.log | grep -i "database\|connection"

# Check MySQL connections
mysql -u root -p -e "SHOW PROCESSLIST;"

# Check timeout settings
mysql -u root -p -e "SHOW VARIABLES LIKE '%timeout%';"
```

### Monitor Slow Queries

```bash
# Laravel logs slow queries (> 1 second) automatically
tail -f storage/logs/laravel.log | grep "Slow database query"
```

## 🛡️ Security Checklist

- [ ] Use strong database password
- [ ] Restrict database access to application server IP only
- [ ] Enable SSL for database connections (if available)
- [ ] Regular database backups configured
- [ ] Monitor failed connection attempts
- [ ] Keep MySQL/MariaDB updated

## 🔧 Common Issues

### Issue: "Access denied for user"

```bash
# Grant proper permissions
mysql -u root -p
GRANT ALL PRIVILEGES ON tims_production.* TO 'tims_user'@'%' IDENTIFIED BY 'password';
FLUSH PRIVILEGES;
```

### Issue: "Too many connections"

```sql
-- Increase max_connections
SET GLOBAL max_connections = 200;

-- Or edit my.cnf and restart MySQL
```

### Issue: Still getting "MySQL server has gone away"

1. Check MySQL error log: `sudo tail -f /var/log/mysql/error.log`
2. Verify timeout settings: `SHOW VARIABLES LIKE '%timeout%';`
3. Check for long-running queries: `SHOW PROCESSLIST;`
4. Increase `max_allowed_packet` if handling large data

## 📊 Performance Tips

### 1. Enable Query Caching

```php
// In your controllers
$items = Cache::remember('location.items', 3600, function () {
    return Item::with('categories')->get();
});
```

### 2. Use Database Indexes

```bash
# Check for missing indexes
php artisan db:show
```

### 3. Optimize Tables Regularly

```bash
# Monthly maintenance
mysql -u root -p -e "OPTIMIZE TABLE items, transfers, checkouts, item_history;"
```

## 🚨 Emergency Rollback

If issues occur after deployment:

```bash
# 1. Revert code
git revert HEAD
git push origin main

# 2. Restore previous .env
cp .env.backup .env

# 3. Clear caches
php artisan config:clear
php artisan cache:clear

# 4. Restart services
php artisan queue:restart
sudo systemctl restart php-fpm  # or php8.x-fpm
```

## 📞 Support

For detailed information, see:
- `docs/MYSQL_SERVER_GONE_AWAY_FIX.md` - Complete troubleshooting guide
- Laravel logs: `storage/logs/laravel.log`
- MySQL logs: `/var/log/mysql/error.log`

---

**Status**: ✅ Production Ready  
**Last Updated**: 2026-01-17

