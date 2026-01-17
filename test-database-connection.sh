#!/bin/bash

echo "=========================================="
echo "Database Connection Health Test"
echo "=========================================="
echo ""

# Colors for output
GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Check if .env file exists
if [ ! -f .env ]; then
    echo -e "${RED}✗ .env file not found${NC}"
    exit 1
fi

echo "1. Checking database configuration..."
echo ""

# Check if DB_CONNECTION is set
DB_CONNECTION=$(grep "^DB_CONNECTION=" .env | cut -d '=' -f2)
if [ -z "$DB_CONNECTION" ]; then
    echo -e "${RED}✗ DB_CONNECTION not set in .env${NC}"
else
    echo -e "${GREEN}✓ DB_CONNECTION: $DB_CONNECTION${NC}"
fi

# Check if new timeout settings are present
if grep -q "DB_TIMEOUT" .env; then
    echo -e "${GREEN}✓ DB_TIMEOUT configured${NC}"
else
    echo -e "${YELLOW}⚠ DB_TIMEOUT not set (recommended: add DB_TIMEOUT=5)${NC}"
fi

if grep -q "DB_POOL_MAX" .env; then
    echo -e "${GREEN}✓ DB_POOL_MAX configured${NC}"
else
    echo -e "${YELLOW}⚠ DB_POOL_MAX not set (recommended: add DB_POOL_MAX=10)${NC}"
fi

echo ""
echo "2. Testing database connection..."
echo ""

# Test database connection using artisan
php artisan tinker --execute="
try {
    DB::connection()->getPdo();
    echo '✓ Database connection successful\n';
    \$result = DB::select('SELECT 1 as test');
    echo '✓ Query execution successful\n';
} catch (Exception \$e) {
    echo '✗ Connection failed: ' . \$e->getMessage() . '\n';
    exit(1);
}
" 2>&1

if [ $? -eq 0 ]; then
    echo -e "${GREEN}✓ Database connection test passed${NC}"
else
    echo -e "${RED}✗ Database connection test failed${NC}"
fi

echo ""
echo "3. Running database health check..."
echo ""

php artisan db:health

echo ""
echo "4. Checking middleware registration..."
echo ""

if grep -q "EnsureDatabaseConnection" bootstrap/app.php; then
    echo -e "${GREEN}✓ EnsureDatabaseConnection middleware registered${NC}"
else
    echo -e "${RED}✗ EnsureDatabaseConnection middleware not registered${NC}"
fi

echo ""
echo "5. Checking service provider..."
echo ""

if [ -f "app/Providers/DatabaseServiceProvider.php" ]; then
    echo -e "${GREEN}✓ DatabaseServiceProvider exists${NC}"
else
    echo -e "${RED}✗ DatabaseServiceProvider not found${NC}"
fi

echo ""
echo "=========================================="
echo "Test Complete!"
echo "=========================================="
echo ""
echo "Next steps:"
echo "1. Add DB_TIMEOUT=5 to your .env file (if not present)"
echo "2. Add DB_POOL_MAX=10 to your .env file (if not present)"
echo "3. Update MySQL server configuration (see docs/PRODUCTION_DATABASE_SETUP.md)"
echo "4. Clear caches: php artisan config:clear"
echo "5. Monitor logs: tail -f storage/logs/laravel.log"
echo ""

