# 502 Bad Gateway - Quick Production Fix

## 🚨 Emergency Fix (5 Minutes)

If you're experiencing 502 errors RIGHT NOW, follow these steps:

### 1. Increase PHP-FPM Timeout

```bash
# Edit PHP-FPM config
sudo nano /etc/php/8.4/fpm/pool.d/www.conf

# Find and change this line:
request_terminate_timeout = 60

# Save and restart
sudo systemctl restart php8.4-fpm
```

### 2. Increase Nginx Timeout

```bash
# Edit Nginx site config
sudo nano /etc/nginx/sites-available/your-site

# Add inside location ~ \.php$ block:
fastcgi_read_timeout 60s;

# Save and restart
sudo systemctl restart nginx
```

### 3. Clear Application Cache

```bash
cd /path/to/tims
php artisan cache:clear
php artisan config:clear
```

**Done!** The 502 errors should stop immediately.

---

## 📋 Permanent Fix (15 Minutes)

### 1. Deploy Code Changes

```bash
cd /path/to/tims
git pull origin main
composer install --no-dev --optimize-autoloader
php artisan cache:clear
php artisan config:clear
```

### 2. Configure PHP-FPM (Recommended Settings)

**File**: `/etc/php/8.4/fpm/pool.d/www.conf`

```ini
[www]
; Request timeout
request_terminate_timeout = 60

; Process manager
pm = dynamic
pm.max_children = 50
pm.start_servers = 10
pm.min_spare_servers = 5
pm.max_spare_servers = 20
pm.max_requests = 500

; PHP settings
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
```

**Restart**:
```bash
sudo systemctl restart php8.4-fpm
```

### 3. Configure Nginx (Recommended Settings)

**File**: `/etc/nginx/sites-available/your-site`

```nginx
server {
    # ... existing config ...
    
    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
        
        # Timeout settings
        fastcgi_read_timeout 60s;
        fastcgi_send_timeout 60s;
        fastcgi_connect_timeout 60s;
        
        # Buffer settings
        fastcgi_buffer_size 128k;
        fastcgi_buffers 256 16k;
        fastcgi_busy_buffers_size 256k;
    }
    
    # Client upload size
    client_max_body_size 10M;
}
```

**Restart**:
```bash
sudo nginx -t  # Test config
sudo systemctl restart nginx
```

### 4. Enable Redis Caching (Optional but Recommended)

```bash
# Install Redis
sudo apt install redis-server
sudo systemctl enable redis-server
sudo systemctl start redis-server

# Update .env
nano .env
```

Add/update:
```bash
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
```

```bash
# Clear config cache
php artisan config:clear
```

---

## 🔍 Verify Fix

### Test 1: Check PHP-FPM Status

```bash
sudo systemctl status php8.4-fpm
# Should show "active (running)"
```

### Test 2: Check Nginx Status

```bash
sudo systemctl status nginx
# Should show "active (running)"
```

### Test 3: Test Item Edit Page

1. Log into TIMS
2. Navigate to any item
3. Click "Edit" button
4. Page should load in <3 seconds

### Test 4: Check Logs

```bash
# Should see no new 502 errors
tail -f /var/log/nginx/error.log

# Should see performance improvements
tail -f /path/to/tims/storage/logs/laravel.log
```

---

## 📊 Monitoring

### Watch for Slow Requests

```bash
# Real-time monitoring
tail -f /path/to/tims/storage/logs/laravel.log | grep "Slow"
```

### Check PHP-FPM Pool Status

```bash
# View current connections
sudo systemctl status php8.4-fpm

# View detailed pool status (if status page enabled)
curl http://localhost/fpm-status
```

---

## 🆘 If Still Having Issues

### Check PHP-FPM Error Log

```bash
sudo tail -f /var/log/php8.4-fpm.log
```

Common errors:
- `max_execution_time exceeded` → Increase timeout further
- `Allowed memory size exhausted` → Increase memory_limit
- `pool seems busy` → Increase pm.max_children

### Check Database Connection

```bash
cd /path/to/tims
php artisan tinker
>>> DB::connection()->getPdo();
>>> DB::select('SELECT 1');
>>> exit
```

### Restart All Services

```bash
sudo systemctl restart php8.4-fpm
sudo systemctl restart nginx
sudo systemctl restart redis-server  # if using Redis
```

---

## 📞 Escalation

If the issue persists after following all steps:

1. **Collect Logs**:
   ```bash
   sudo journalctl -u php8.4-fpm -n 100 > php-fpm-errors.log
   sudo journalctl -u nginx -n 100 > nginx-errors.log
   tail -n 500 /path/to/tims/storage/logs/laravel.log > laravel-errors.log
   ```

2. **Check System Resources**:
   ```bash
   top  # Check CPU/Memory usage
   df -h  # Check disk space
   free -h  # Check available memory
   ```

3. **Contact DevOps** with:
   - Error logs collected above
   - System resource status
   - Exact steps to reproduce the issue

---

**Last Updated**: 2026-01-19  
**Severity**: Critical → Resolved

