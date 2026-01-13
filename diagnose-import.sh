#!/bin/bash

echo "========================================="
echo "Item Import Upload Diagnostic Script"
echo "========================================="
echo ""

# Check storage directory permissions
echo "1. Checking storage directory permissions..."
ls -la storage/app/private/ | grep imports
echo ""

# Check disk space
echo "2. Checking disk space..."
df -h . | tail -1
echo ""

# Check PHP upload limits
echo "3. Checking PHP upload limits..."
php -i | grep -E "upload_max_filesize|post_max_size|max_file_uploads"
echo ""

# Check if imports directory is writable
echo "4. Testing write permissions..."
if [ -w storage/app/private/imports ]; then
    echo "✓ Imports directory is writable"
else
    echo "✗ Imports directory is NOT writable"
    echo "  Run: chmod 755 storage/app/private/imports"
fi
echo ""

# Check recent log entries
echo "5. Checking recent Laravel logs for errors..."
if [ -f storage/logs/laravel.log ]; then
    echo "Last 20 lines of laravel.log:"
    tail -20 storage/logs/laravel.log
else
    echo "No log file found"
fi
echo ""

# Check if test file exists
echo "6. Test CSV file status..."
if [ -f test-import.csv ]; then
    echo "✓ Test file exists (test-import.csv)"
    echo "  File size: $(ls -lh test-import.csv | awk '{print $5}')"
else
    echo "✗ Test file not found"
fi
echo ""

echo "========================================="
echo "Diagnostic complete!"
echo "========================================="
echo ""
echo "Next steps:"
echo "1. Try uploading test-import.csv through the web interface"
echo "2. Open browser DevTools (F12) and check the Console tab"
echo "3. Check the Network tab for failed requests"
echo "4. Look for error details in the response"
echo ""

