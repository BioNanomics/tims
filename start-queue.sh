#!/bin/bash

# Start Laravel Queue Worker
# This script starts the queue worker for processing notifications and other queued jobs

echo "Starting Laravel Queue Worker..."
php artisan queue:work --tries=3 --timeout=90

