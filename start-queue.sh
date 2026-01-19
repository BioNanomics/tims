#!/bin/bash

# Start Laravel Queue Worker
# This script starts the queue worker for processing notifications and other queued jobs
#
# Memory leak prevention:
# --max-time=3600: Restart worker every hour to clear accumulated memory
# --memory=128: Restart if memory usage exceeds 128MB

echo "Starting Laravel Queue Worker..."
php artisan queue:work --tries=3 --timeout=90 --max-time=3600 --memory=128

