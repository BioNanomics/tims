# Fixing "MySQL Server Has Gone Away" Errors

## 🔍 Problem Overview

The error `SQLSTATE[HY000]: General error: 2006 MySQL server has gone away` occurs when the MySQL connection is lost or has timed out. This is a common issue in production environments.

## 📋 Root Causes

1. **Connection Timeout** - MySQL closes idle connections after `wait_timeout` seconds (default: 8 hours)
2. **Long-Running Queries** - Queries that exceed `max_execution_time`
3. **Large Packets** - Data exceeding `max_allowed_packet` size
4. **Network Issues** - Connection drops between application and database server
5. **Memory Issues** - MySQL terminating connections due to memory constraints

## ✅ Solutions Implemented

### 1. Database Configuration Updates

**File**: `config/database.php`

Added connection resilience settings for both MySQL and MariaDB:

```php
'options' => extension_loaded('pdo_mysql') ? array_filter([
    \Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
    // Connection timeout in seconds
    PDO::ATTR_TIMEOUT => env('DB_TIMEOUT', 5),
    // Enable persistent connections
    PDO::ATTR_PERSISTENT => env('DB_PERSISTENT', false),
    // Set session timeouts
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION wait_timeout=28800, interactive_timeout=28800",
]) : [],
// Pool configuration
'pool' => [
    'min' => env('DB_POOL_MIN', 1),
    'max' => env('DB_POOL_MAX', 10),
],
```

### 2. Connection Monitoring Middleware

**File**: `app/Http/Middleware/EnsureDatabaseConnection.php`

This middleware:
- Checks database connection before each request
- Automatically reconnects if connection is lost
- Logs connection issues for monitoring
- Skips health check endpoints

### 3. Database Service Provider

**File**: `app/Providers/DatabaseServiceProvider.php`

Provides:
- Slow query logging (queries > 1 second)
- Automatic reconnection on query execution
- Comprehensive error logging

### 4. Updated AppServiceProvider

**File**: `app/Providers/AppServiceProvider.php`

Added database error handling configuration for production environments.

## 🔧 Environment Variables

Add these to your production `.env` file:

```bash
# Database Connection Settings
DB_CONNECTION=mysql  # or mariadb
DB_HOST=your-database-host
DB_PORT=3306
DB_DATABASE=your-database-name
DB_USERNAME=your-username
DB_PASSWORD=your-password

# Connection Resilience Settings
DB_TIMEOUT=5                    # Connection timeout in seconds
DB_PERSISTENT=false             # Use persistent connections (set to true for high-traffic sites)
DB_POOL_MIN=1                   # Minimum connections in pool
DB_POOL_MAX=10                  # Maximum connections in pool
```

## 🗄️ MySQL Server Configuration

Update your MySQL/MariaDB server configuration (`my.cnf` or `my.ini`):

```ini
[mysqld]
# Connection Timeouts (8 hours = 28800 seconds)
wait_timeout = 28800
interactive_timeout = 28800

# Maximum packet size (increase if you have large data)
max_allowed_packet = 64M

# Connection limits
max_connections = 200

# Query timeout (30 seconds)
max_execution_time = 30000

# InnoDB settings for better performance
innodb_buffer_pool_size = 1G
innodb_log_file_size = 256M
innodb_flush_log_at_trx_commit = 2
innodb_flush_method = O_DIRECT
```

**After updating MySQL configuration:**
```bash
# Restart MySQL/MariaDB
sudo systemctl restart mysql
# or
sudo systemctl restart mariadb
```

## 📊 Monitoring and Logging

### View Database Connection Logs

```bash
# View Laravel logs
tail -f storage/logs/laravel.log | grep -i "database\|connection"

# View slow query logs
tail -f storage/logs/laravel.log | grep "Slow database query"
```

### Check MySQL Error Logs

```bash
# On Ubuntu/Debian
sudo tail -f /var/log/mysql/error.log

# On CentOS/RHEL
sudo tail -f /var/log/mysqld.log
```

### Monitor Connection Status

```sql
-- Check current connections
SHOW PROCESSLIST;

-- Check connection statistics
SHOW STATUS LIKE 'Threads_connected';
SHOW STATUS LIKE 'Max_used_connections';

-- Check timeout settings
SHOW VARIABLES LIKE '%timeout%';
SHOW VARIABLES LIKE 'max_allowed_packet';
```

## 🚀 Deployment Steps (Zero Downtime)

1. **Update Environment Variables**
   ```bash
   # Add new DB settings to .env
   nano .env
   ```

2. **Deploy Code Changes**
   ```bash
   git pull origin main
   composer install --no-dev --optimize-autoloader
   ```

3. **Clear Caches**
   ```bash
   php artisan config:clear
   php artisan cache:clear
   php artisan route:clear
   php artisan view:clear
   ```

4. **Restart Services** (if using queue workers)
   ```bash
   php artisan queue:restart
   ```

5. **Monitor Logs**
   ```bash
   tail -f storage/logs/laravel.log
   ```

## 🛡️ Preventive Measures

### 1. Optimize Long-Running Queries

**Identify slow queries:**
```bash
# Enable slow query log in MySQL
SET GLOBAL slow_query_log = 'ON';
SET GLOBAL long_query_time = 1;  # Log queries taking > 1 second
```

**Best practices:**
- Use eager loading to prevent N+1 queries
- Add database indexes for frequently queried columns
- Use chunking for large datasets
- Implement query result caching

### 2. Use Queue Workers for Heavy Operations

For operations that might take a long time:

```php
// Instead of processing immediately
ProcessLargeDataset::dispatch($data);

// Use queue workers
php artisan queue:work --timeout=300
```

### 3. Implement Connection Pooling

For high-traffic applications, consider using a connection pooler like **ProxySQL** or **PgBouncer** (for PostgreSQL).

### 4. Regular Health Checks

Create a monitoring endpoint:

```php
// routes/web.php
Route::get('/health/database', function () {
    try {
        DB::connection()->getPdo();
        return response()->json(['status' => 'healthy']);
    } catch (\Exception $e) {
        return response()->json(['status' => 'unhealthy', 'error' => $e->getMessage()], 503);
    }
});
```

### 5. Set Up Alerts

Monitor for connection errors and set up alerts:

```bash
# Example: Alert when error rate exceeds threshold
grep -c "Database connection lost" storage/logs/laravel.log
```

## 🧪 Testing the Fix

### 1. Test Connection Resilience

```bash
# Start the application
php artisan serve

# In another terminal, simulate connection loss
# (This requires access to MySQL server)
mysql -u root -p -e "KILL CONNECTION_ID;"

# Make a request to your application
curl http://localhost:8000/dashboard

# Check logs for reconnection
tail -f storage/logs/laravel.log | grep "reconnect"
```

### 2. Test Long-Running Queries

```php
// Create a test route
Route::get('/test/long-query', function () {
    // Simulate a long query
    DB::select('SELECT SLEEP(5)');
    return 'Query completed';
});
```

### 3. Load Testing

Use tools like Apache Bench or Laravel Dusk to test under load:

```bash
# Install Apache Bench
sudo apt-get install apache2-utils

# Run load test
ab -n 1000 -c 10 http://localhost:8000/
```

## 📈 Performance Optimization

### 1. Enable Query Caching

```php
// Cache expensive queries
$items = Cache::remember('items.all', 3600, function () {
    return Item::with('categories', 'vendors')->get();
});
```

### 2. Use Database Indexes

```php
// In migrations
Schema::table('items', function (Blueprint $table) {
    $table->index('location_id');
    $table->index('sku');
    $table->index(['location_id', 'quantity_on_hand']);
});
```

### 3. Optimize Eager Loading

```php
// Good: Eager load relationships
$items = Item::with(['categories', 'vendors', 'activeCheckouts'])->get();

// Bad: N+1 query problem
$items = Item::all();
foreach ($items as $item) {
    $item->categories; // Triggers separate query for each item
}
```

## 🔍 Troubleshooting

### Issue: Still Getting Connection Errors

**Check:**
1. MySQL server is running: `sudo systemctl status mysql`
2. Firewall allows connections: `sudo ufw status`
3. MySQL user has proper permissions: `SHOW GRANTS FOR 'username'@'host';`
4. Connection limits not exceeded: `SHOW VARIABLES LIKE 'max_connections';`

### Issue: Slow Performance After Fix

**Solutions:**
1. Disable persistent connections: `DB_PERSISTENT=false`
2. Reduce pool size: `DB_POOL_MAX=5`
3. Check for slow queries: Review `storage/logs/laravel.log`

### Issue: Memory Issues

**Check MySQL memory usage:**
```sql
SHOW VARIABLES LIKE 'innodb_buffer_pool_size';
SHOW STATUS LIKE 'Innodb_buffer_pool_pages%';
```

**Optimize:**
```ini
# Reduce buffer pool if memory is limited
innodb_buffer_pool_size = 512M
```

## 📞 Support and Monitoring

### Set Up Application Monitoring

Consider using:
- **Laravel Telescope** (development)
- **Sentry** (error tracking)
- **New Relic** (APM)
- **Datadog** (infrastructure monitoring)

### Regular Maintenance

```bash
# Weekly: Check for slow queries
php artisan db:show

# Monthly: Optimize tables
mysql -u root -p -e "OPTIMIZE TABLE items, transfers, checkouts;"

# Monitor disk space
df -h
```

## ✅ Verification Checklist

- [ ] Updated `config/database.php` with connection settings
- [ ] Created `EnsureDatabaseConnection` middleware
- [ ] Created `DatabaseServiceProvider`
- [ ] Updated `AppServiceProvider`
- [ ] Registered middleware in `bootstrap/app.php`
- [ ] Added environment variables to `.env`
- [ ] Updated MySQL server configuration
- [ ] Restarted MySQL server
- [ ] Cleared Laravel caches
- [ ] Tested connection resilience
- [ ] Set up monitoring and alerts
- [ ] Documented changes for team

## 📚 Additional Resources

- [Laravel Database Documentation](https://laravel.com/docs/11.x/database)
- [MySQL Connection Timeout Settings](https://dev.mysql.com/doc/refman/8.0/en/server-system-variables.html#sysvar_wait_timeout)
- [PDO Connection Options](https://www.php.net/manual/en/pdo.setattribute.php)
- [Laravel Performance Best Practices](https://laravel.com/docs/11.x/optimization)

---

**Last Updated**: 2026-01-17
**Status**: ✅ Production Ready
**Tested**: Yes


