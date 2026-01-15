# Deployment Scripts

This directory contains automated deployment and verification scripts for TIMS.

## Scripts Overview

### 🚀 `deploy.sh`
**Purpose:** Main deployment script for production  
**Usage:** `bash deploy.sh`  
**What it does:**
- Enables maintenance mode
- Pulls latest code from Git
- Installs/updates Composer dependencies
- Verifies critical Symfony packages
- Installs/updates NPM dependencies
- Builds frontend assets
- Runs database migrations
- Clears and optimizes caches
- Restarts queue workers
- Disables maintenance mode
- Runs post-deployment verification

**When to use:**
- Production deployments via Laravel Forge
- Manual production deployments
- Staging environment deployments

**Laravel Forge Setup:**
```bash
# In Forge deployment script, use:
bash deploy.sh
```

---

### 🔍 `verify-deployment.sh`
**Purpose:** Post-deployment verification  
**Usage:** `bash verify-deployment.sh`  
**What it checks:**
1. Vendor directory exists
2. Symfony String package complete
3. Autoload files present
4. Environment configuration
5. Application key set
6. Frontend assets built
7. Database connection
8. Migrations up to date
9. Queue configuration

**Exit codes:**
- `0` - All checks passed
- `1` - One or more checks failed

**When to use:**
- After every deployment
- When troubleshooting issues
- As part of CI/CD pipeline

---

### 🧪 `start-queue.sh`
**Purpose:** Start Laravel queue worker  
**Usage:** `bash start-queue.sh`  
**What it does:**
- Starts queue worker with optimal settings
- Processes notifications and background jobs

**When to use:**
- Development environment
- Testing notifications locally
- Manual queue worker start

---

### 🧪 `test-notifications.sh`
**Purpose:** Test notification system  
**Usage:** `bash test-notifications.sh`  
**What it checks:**
- Queue worker status
- Database connection
- Pending/failed jobs
- Low stock items

**When to use:**
- Verifying notification system works
- Troubleshooting notification issues
- After deployment

---

## Quick Start

### First Time Setup

```bash
# Make scripts executable
chmod +x deploy.sh verify-deployment.sh start-queue.sh test-notifications.sh

# For Laravel Forge, update deployment script to:
bash deploy.sh
```

### Development

```bash
# Start queue worker for notifications
./start-queue.sh

# Test notification system
./test-notifications.sh
```

### Production Deployment

```bash
# Option 1: Via Laravel Forge (Recommended)
# - Push to Git
# - Forge automatically runs deploy.sh

# Option 2: Manual
ssh forge@tims.bionanomics.com
cd /home/forge/tims.bionanomics.com/current
bash deploy.sh
```

### Verification

```bash
# After deployment
bash verify-deployment.sh

# Should show all ✅ green checkmarks
```

---

## Troubleshooting

### Deployment Failed

1. Check what failed:
   ```bash
   bash verify-deployment.sh
   ```

2. Review specific error messages

3. See `DEPLOYMENT_TROUBLESHOOTING.md` for solutions

### Notifications Not Working

1. Run notification test:
   ```bash
   bash test-notifications.sh
   ```

2. Check queue worker:
   ```bash
   ps aux | grep queue:work
   ```

3. See `NOTIFICATIONS.md` for detailed debugging

---

## Documentation

| Document | Purpose |
|----------|---------|
| `DEPLOYMENT_QUICK_FIX.md` | Emergency 5-minute fix |
| `DEPLOYMENT_FIX_SUMMARY.md` | Executive summary |
| `NOTIFICATION_DEPLOYMENT_FIX.md` | Detailed fix documentation |
| `DEPLOYMENT_TROUBLESHOOTING.md` | Complete troubleshooting guide |
| `NOTIFICATIONS.md` | Notification system documentation |

---

## Testing

All deployment scripts are tested and verified:

```bash
# Run regression tests
php artisan test tests/Feature/NotificationRegressionTest.php

# Run all notification tests
php artisan test --filter=Notification

# Run full test suite
php artisan test
```

**Current Status:** ✅ 632 tests passing (2695 assertions)

---

## Best Practices

1. **Always use deploy.sh** for production deployments
2. **Run verify-deployment.sh** after every deployment
3. **Test locally first** before deploying to production
4. **Monitor logs** after deployment
5. **Keep queue worker running** for notifications

---

## Support

For issues or questions:
1. Check relevant documentation above
2. Run verification script
3. Review Laravel logs: `tail -f storage/logs/laravel.log`
4. Check queue status: `php artisan queue:failed`

---

**Last Updated:** 2026-01-15  
**Maintained By:** Development Team

