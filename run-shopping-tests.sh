#!/bin/bash

echo "Running Shopping List and Purchase Order Tests..."
echo "=================================================="
echo ""

echo "1. Running Shopping List Feature Tests..."
php artisan test --filter=ShoppingListTest

echo ""
echo "2. Running Purchase Order Feature Tests..."
php artisan test --filter=PurchaseOrderTest

echo ""
echo "3. Running Shopping List Unit Tests..."
php artisan test tests/Unit/ShoppingListItemTest.php

echo ""
echo "4. Running Purchase Order Unit Tests..."
php artisan test tests/Unit/PurchaseOrderTest.php

echo ""
echo "5. Running Purchase Order Item Unit Tests..."
php artisan test tests/Unit/PurchaseOrderItemTest.php

echo ""
echo "=================================================="
echo "All tests complete!"

