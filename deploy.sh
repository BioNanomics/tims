#!/bin/bash
set -e

echo "🚀 Starting deployment..."

# Navigate to the application directory
cd /home/forge/tims.bionanomics.com

# Enable maintenance mode
echo "📝 Enabling maintenance mode..."
php artisan down || true

# Pull the latest changes from the repository
echo "📥 Pulling latest changes..."
git pull origin main

# Install/update Composer dependencies
echo "📦 Installing Composer dependencies..."
composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader

# Verify critical Symfony packages are installed
echo "🔍 Verifying Symfony packages..."
if [ ! -f "vendor/symfony/string/Resources/data/wcswidth_table_zero.php" ]; then
    echo "⚠️  Missing Symfony String resources, forcing reinstall..."
    composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader --force
fi

# Install/update NPM dependencies
echo "📦 Installing NPM dependencies..."
npm ci --production

# Build frontend assets
echo "🏗️  Building frontend assets..."
npm run build

# Run database migrations
echo "🗄️  Running database migrations..."
php artisan migrate --force

# Clear and optimize caches
echo "🧹 Clearing caches..."
php artisan config:clear
php artisan cache:clear
php artisan view:clear
php artisan route:clear

echo "⚡ Optimizing application..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Optimize autoloader
echo "🔧 Optimizing autoloader..."
composer dump-autoload --optimize --no-dev

# Restart queue workers
echo "🔄 Restarting queue workers..."
php artisan queue:restart

# Disable maintenance mode
echo "✅ Disabling maintenance mode..."
php artisan up

echo "🎉 Deployment completed successfully!"

# Run post-deployment verification
echo ""
echo "🔍 Running post-deployment verification..."
bash verify-deployment.sh || echo "⚠️  Verification script not found or failed"

