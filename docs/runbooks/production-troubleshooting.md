# Production Troubleshooting Runbook

## Quick Reference

| Check | Command |
|-------|---------|
| App health | `curl https://your-domain.com/up` |
| DB health | `php artisan db:health --detailed` |
| Logs (tail) | `tail -f storage/logs/laravel.log` |
| Notification logs | `tail -f storage/logs/notifications.log` |
| Clear all caches | `php artisan optimize:clear` |
| Queue status | `php artisan queue:monitor database:default` |
| Failed jobs | `php artisan queue:failed` |

---

## 502 Bad Gateway

A 502 means the web server (Nginx) cannot reach PHP-FPM.

### Diagnose

1. **Check if PHP-FPM is running:**
   ```bash
   ps aux | grep php-fpm
   ```
   If no processes → PHP-FPM crashed. Restart it.

2. **Check PHP-FPM logs:**
   ```bash
   # Sail/Docker
   docker exec -it tims-laravel.test-1 cat /var/log/php8.4-fpm.log

   # Laravel Forge / bare metal
   tail -50 /var/log/php8.4-fpm.log
   ```

3. **Check Nginx error log:**
   ```bash
   tail -50 /var/log/nginx/error.log
   ```
   Look for `upstream timed out` or `connect() failed`.

### Common Causes & Fixes

#### PHP-FPM timeout (most common)

Symptom: 502 on specific pages (usually ones with heavy queries like item edit with many vendors/categories).

Fix: Increase PHP-FPM request timeout:
```ini
; /etc/php/8.4/fpm/pool.d/www.conf
request_terminate_timeout = 60
```

And Nginx proxy timeout:
```nginx
location ~ \.php$ {
    fastcgi_read_timeout 60;
}
```

#### Out of memory

Symptom: PHP-FPM workers die silently.

Check:
```bash
dmesg | grep -i "out of memory"
```

Fix: Increase PHP memory limit or reduce FPM worker count:
```ini
; php.ini
memory_limit = 256M

; pool.d/www.conf
pm.max_children = 10
```

#### Socket/port mismatch

Symptom: Nginx can't connect to PHP-FPM at all.

Check that the Nginx `fastcgi_pass` matches the PHP-FPM listen directive:
```bash
grep listen /etc/php/8.4/fpm/pool.d/www.conf
grep fastcgi_pass /etc/nginx/sites-enabled/*
```

### Recovery Steps

```bash
# 1. Restart PHP-FPM
sudo systemctl restart php8.4-fpm

# 2. Restart Nginx
sudo systemctl restart nginx

# 3. Clear Laravel caches (stale config/route cache can cause boot failures)
php artisan optimize:clear

# 4. Verify
curl -I https://your-domain.com/up
# Should return HTTP 200
```

---

## Slow Requests

The `LogSlowRequests` middleware logs any request taking >3 seconds.

### Find slow requests

```bash
grep "Slow HTTP request" storage/logs/laravel.log | tail -20
```

Output includes URL, duration, memory usage, and user ID.

### Find slow queries

In production, queries taking >1 second are logged by `DatabaseServiceProvider`:

```bash
grep "Slow database query" storage/logs/laravel.log | tail -20
```

Output includes the full SQL, bindings, and execution time.

### Common slow spots

| Page | Cause | Fix |
|------|-------|-----|
| Item edit | Eager-loading vendors + categories + storage locations | Add query caching or limit eager loads |
| Transfer list | Large result sets with many relationships | Add pagination limits |
| Dashboard | Multiple aggregate queries | Cache dashboard stats |

---

## Queue / Scheduled Tasks

The queue uses the `database` driver (table: `jobs`). Sessions also use the database.

### Check queue health

```bash
# View pending jobs
php artisan tinker --execute="echo DB::table('jobs')->count();"

# View failed jobs
php artisan queue:failed

# Retry a failed job
php artisan queue:retry {id}

# Retry all failed jobs
php artisan queue:retry all

# Clear all failed jobs
php artisan queue:flush
```

### Scheduled commands

These run via `schedule:run` (must be in crontab):

| Schedule | Command | Purpose |
|----------|---------|---------|
| Daily 8:00 AM | `notifications:generate-overdue-checkouts` | Overdue checkout alerts |
| Monday 8:00 AM | `notifications:generate-weekly-low-stock-summary` | Weekly low-stock digest |
| Daily 8:00 AM | `notifications:generate-daily-shopping-list-summary` | Daily shopping list digest |

Verify the scheduler is running:
```bash
crontab -l | grep schedule
# Should show: * * * * * cd /path/to/tims && php artisan schedule:run >> /dev/null 2>&1
```

---

## Notifications

Notification-specific logs are at `storage/logs/notifications.log` (daily rotation, 14-day retention).

### Test notifications

```bash
# Send a test notification (lists all 21 types)
php artisan notification:test

# Send a specific type
php artisan notification:test --type=low_stock
```

### Check notification health

```bash
# Via NotificationErrorMonitor service
php artisan tinker --execute="
    \$monitor = app(\App\Services\NotificationErrorMonitor::class);
    dump(\$monitor->getHealthStatus());
"
```

Returns failure rate, pending queue depth, and queue latency.

---

## Cache Issues

### Clear everything

```bash
php artisan optimize:clear
# Clears: config cache, route cache, view cache, event cache, compiled files, app cache
```

### Clear specific caches

```bash
php artisan cache:clear          # Application cache (Redis/database)
php artisan config:clear         # Config cache
php artisan route:clear          # Route cache
php artisan view:clear           # Compiled Blade views
```

### Category/storage location caches

These are cached per-location and cleared automatically by model observers. To manually clear:

```bash
php artisan tinker --execute="
    Cache::forget('location.{LOCATION_ID}.categories.hierarchy');
    Cache::forget('location.{LOCATION_ID}.storage_locations.tree');
"
```

---

## Deployment Checklist

```bash
# 1. Pull latest code
git pull origin main

# 2. Install dependencies
composer install --no-dev --optimize-autoloader

# 3. Run migrations
php artisan migrate --force

# 4. Cache config and routes for production performance
php artisan optimize

# 5. Build frontend
npm ci && npm run build

# 6. Restart queue workers (they cache the old code)
php artisan queue:restart

# 7. Restart PHP-FPM to pick up new code
sudo systemctl restart php8.4-fpm
```

---

## Environment

### Health check endpoint

`GET /up` — built-in Laravel health check. Returns 200 if the app can boot.

### Trusted proxies

The app trusts all proxies (`trustProxies(at: '*')`). This is required when behind a load balancer or reverse proxy (AWS ELB, Cloudflare, etc.) so that `$request->ip()` returns the real client IP.

### Key environment variables

| Variable | Production Value | Purpose |
|----------|-----------------|---------|
| `APP_ENV` | `production` | Environment mode |
| `APP_DEBUG` | `false` | **Must be false in production** |
| `DB_CONNECTION` | `mariadb` | Database driver |
| `QUEUE_CONNECTION` | `database` | Queue backend |
| `SESSION_DRIVER` | `database` | Session backend |
| `CACHE_STORE` | `database` or `redis` | Cache backend |
| `LOG_CHANNEL` | `stack` | Logging |
| `LOG_LEVEL` | `warning` or `error` | Log verbosity |
