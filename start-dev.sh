#!/bin/bash

# Start all development services for TIMS

echo "🚀 Starting TIMS development environment..."

# Check if Docker is running
if ! docker info > /dev/null 2>&1; then
    echo "❌ Docker is not running. Starting Docker..."
    open -a Docker
    echo "⏳ Waiting for Docker to start..."
    while ! docker info > /dev/null 2>&1; do
        sleep 2
    done
    echo "✅ Docker is running"
fi

# Start Sail containers in detached mode
echo "📦 Starting Docker containers..."
./vendor/bin/sail up -d

# Wait for containers to be healthy
echo "⏳ Waiting for containers to be ready..."
sleep 5

# Check if containers are healthy
echo "🔍 Checking container status..."
./vendor/bin/sail ps

# Start queue worker and Vite using concurrently
echo ""
echo "🔧 Starting development services..."
echo "   - Queue Worker (for notifications)"
echo "   - Vite Dev Server (for frontend hot reload)"
echo ""
npx concurrently -c "#93c5fd,#fb7185" \
    "./vendor/bin/sail artisan queue:work --tries=3 --timeout=90" \
    "npm run dev" \
    --names=queue,vite \
    --kill-others

