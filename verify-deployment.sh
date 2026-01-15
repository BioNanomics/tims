#!/bin/bash

echo "=========================================="
echo "Deployment Verification Script"
echo "=========================================="
echo ""

ERRORS=0

# Check if vendor directory exists
echo "1. Checking vendor directory..."
if [ -d "vendor" ]; then
    echo "   ✅ Vendor directory exists"
else
    echo "   ❌ Vendor directory missing"
    ERRORS=$((ERRORS + 1))
fi

# Check critical Symfony packages
echo ""
echo "2. Checking Symfony String package..."
if [ -f "vendor/symfony/string/Resources/data/wcswidth_table_zero.php" ]; then
    echo "   ✅ Symfony String resources found"
else
    echo "   ❌ Symfony String resources missing"
    echo "      This was the cause of the previous deployment error"
    ERRORS=$((ERRORS + 1))
fi

# Check if autoload files exist
echo ""
echo "3. Checking autoload files..."
if [ -f "vendor/autoload.php" ]; then
    echo "   ✅ Autoload file exists"
else
    echo "   ❌ Autoload file missing"
    ERRORS=$((ERRORS + 1))
fi

# Check if .env file exists
echo ""
echo "4. Checking environment configuration..."
if [ -f ".env" ]; then
    echo "   ✅ .env file exists"
else
    echo "   ❌ .env file missing"
    ERRORS=$((ERRORS + 1))
fi

# Check if application key is set
echo ""
echo "5. Checking application key..."
if grep -q "APP_KEY=base64:" .env 2>/dev/null; then
    echo "   ✅ Application key is set"
else
    echo "   ❌ Application key not set"
    ERRORS=$((ERRORS + 1))
fi

# Check if frontend assets are built
echo ""
echo "6. Checking frontend assets..."
if [ -f "public/build/manifest.json" ]; then
    echo "   ✅ Frontend assets built"
else
    echo "   ❌ Frontend assets missing"
    ERRORS=$((ERRORS + 1))
fi

# Check database connection
echo ""
echo "7. Checking database connection..."
if php artisan db:show > /dev/null 2>&1; then
    echo "   ✅ Database connection successful"
else
    echo "   ❌ Database connection failed"
    ERRORS=$((ERRORS + 1))
fi

# Check if migrations are up to date
echo ""
echo "8. Checking migrations..."
PENDING_MIGRATIONS=$(php artisan migrate:status --pending 2>/dev/null | grep -c "Pending" || echo "0")
if [ "$PENDING_MIGRATIONS" -eq 0 ]; then
    echo "   ✅ All migrations are up to date"
else
    echo "   ⚠️  $PENDING_MIGRATIONS pending migrations found"
fi

# Check queue configuration
echo ""
echo "9. Checking queue configuration..."
QUEUE_CONNECTION=$(php artisan tinker --execute="echo config('queue.default');" 2>/dev/null | tail -n 1)
echo "   Queue connection: $QUEUE_CONNECTION"
if [ "$QUEUE_CONNECTION" != "sync" ]; then
    echo "   ✅ Queue is configured for async processing"
else
    echo "   ⚠️  Queue is using sync driver (notifications won't be queued)"
fi

# Summary
echo ""
echo "=========================================="
echo "Verification Summary"
echo "=========================================="
echo ""

if [ $ERRORS -eq 0 ]; then
    echo "✅ All checks passed! Deployment is successful."
    exit 0
else
    echo "❌ $ERRORS error(s) found. Please review the issues above."
    echo ""
    echo "Common fixes:"
    echo "  - Run: composer install --no-dev --optimize-autoloader"
    echo "  - Run: npm ci && npm run build"
    echo "  - Run: php artisan key:generate"
    echo "  - Check .env configuration"
    exit 1
fi

