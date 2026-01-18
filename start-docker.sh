#!/bin/bash

# TIMS Docker/Sail Startup Script
# This script helps you start the Docker development environment

set -e

echo "🐳 Starting TIMS Docker Environment..."
echo ""

# Check if Docker is running
if ! docker info > /dev/null 2>&1; then
    echo "❌ Error: Docker is not running!"
    echo "Please start Docker Desktop and try again."
    exit 1
fi

echo "✅ Docker is running"
echo ""

# Check if .env exists
if [ ! -f .env ]; then
    echo "❌ Error: .env file not found!"
    echo "Please copy .env.example to .env and configure it."
    exit 1
fi

echo "✅ .env file found"
echo ""

# Start Docker containers
echo "🚀 Starting Docker containers..."
./vendor/bin/sail up -d

# Wait for database to be ready
echo ""
echo "⏳ Waiting for database to be ready..."
sleep 5

# Check if database needs to be migrated
echo ""
echo "🔍 Checking database status..."
if ./vendor/bin/sail artisan migrate:status 2>&1 | grep -q "No migrations found"; then
    echo "📦 Running initial database setup..."
    ./vendor/bin/sail artisan migrate:fresh --seed
else
    echo "✅ Database already set up"
    read -p "Do you want to refresh the database? (y/N): " -n 1 -r
    echo
    if [[ $REPLY =~ ^[Yy]$ ]]; then
        echo "🔄 Refreshing database..."
        ./vendor/bin/sail artisan migrate:fresh --seed
    fi
fi

# Install/update npm dependencies if needed
echo ""
echo "📦 Checking frontend dependencies..."
if [ ! -d "node_modules" ]; then
    echo "Installing npm dependencies..."
    npm install
fi

# Build frontend assets
echo ""
echo "🎨 Building frontend assets..."
npm run build

echo ""
echo "✅ Docker environment is ready!"
echo ""
echo "📍 Your application is available at:"
echo "   🌐 App: http://localhost"
echo "   📧 Mailpit: http://localhost:8025"
echo ""
echo "🔑 Test Accounts (password: 'password' for all):"
echo "   • Global Admin: admin@tims.local"
echo "   • Inventory Manager: alpha-invmgr@tims.local"
echo "   • Regular Member: alpha-member@tims.local"
echo ""
echo "📝 Useful commands:"
echo "   • View logs: ./vendor/bin/sail logs -f"
echo "   • Run tests: ./vendor/bin/sail artisan test"
echo "   • Stop containers: ./vendor/bin/sail down"
echo "   • Access shell: ./vendor/bin/sail shell"
echo ""

