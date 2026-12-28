<?php

use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\Admin\GlobalVendorApprovalController;
use App\Http\Controllers\Admin\FounderInvitationController as FounderInvitationAdminController;
use App\Http\Controllers\FounderInvitationController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\FinanceBudgetController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FinanceTransactionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GlobalItemSearchController;
use App\Http\Controllers\ItemCheckoutController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ItemImportController;
use App\Http\Controllers\LocationContactController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\LocationFavoriteController;
use App\Http\Controllers\LocationJoinController;
use App\Http\Controllers\LocationMemberInvitationController;
use App\Http\Controllers\LocationUserController;
use App\Http\Controllers\LocationVendorNoteController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RobotPartsController;
use App\Http\Controllers\ShoppingListController;
use App\Http\Controllers\StorageLocationController;
use App\Http\Controllers\TransferApprovalController;
use App\Http\Controllers\TransferCompletionController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TransferJoinController;
use App\Http\Controllers\TrustAccountController;
use App\Http\Controllers\TrustBalanceAdjustmentRequestController;
use App\Http\Controllers\TrustedInventoryController;
use App\Http\Controllers\TrustInvitationController;
use App\Http\Controllers\TrustInvitationTokenController;
use App\Http\Controllers\TrustRelationshipController;
use App\Http\Controllers\VendorContactController;
use App\Http\Controllers\VendorController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

// Public transfer join route (no auth required to view the join page)
Route::get('/transfers/join/{token}', [TransferJoinController::class, 'showJoinByToken'])
    ->name('transfers.join-by-token');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

// Theme preference: any signed-in user, verified or not. The theme toggle
// also appears on guest-layout pages used while logged in but unverified
// (e.g. Verify Email), where 'verified' would reject the save with a 403.
Route::patch('/profile/theme', [ProfileController::class, 'updateTheme'])
    ->middleware('auth')
    ->name('profile.theme.update');

// location.not-suspended only acts on routes with a {location} parameter: a member
// suspended at that location is redirected to the dashboard (403 for JSON requests).
Route::middleware(['auth', 'verified', 'location.not-suspended'])->group(function () {
    // Profile routes
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Global item search
    Route::get('/search/items', [GlobalItemSearchController::class, 'search'])->name('search.items');

    // Location routes
    Route::resource('locations', LocationController::class);

    // Location favorite routes
    Route::post('/locations/{location}/favorite', [LocationFavoriteController::class, 'store'])
        ->name('locations.favorite.store');
    Route::delete('/locations/{location}/favorite', [LocationFavoriteController::class, 'destroy'])
        ->name('locations.favorite.destroy');

    // Location users routes
    Route::get('/locations/{location}/users', [LocationUserController::class, 'index'])
        ->name('locations.users.index');
    Route::get('/locations/{location}/users/create', [LocationUserController::class, 'create'])
        ->name('locations.users.create');
    Route::post('/locations/{location}/users', [LocationUserController::class, 'store'])
        ->name('locations.users.store');
    Route::post('/locations/{location}/users/add-member', [LocationUserController::class, 'addMember'])
        ->name('locations.users.add-member');
    Route::patch('/locations/{location}/users/{user}', [LocationUserController::class, 'update'])
        ->name('locations.users.update');
    Route::delete('/locations/{location}/users/{user}', [LocationUserController::class, 'destroy'])
        ->name('locations.users.destroy');
    Route::post('/locations/{location}/users/{user}/suspend', [LocationUserController::class, 'suspend'])
        ->name('locations.users.suspend');
    Route::post('/locations/{location}/users/{user}/unsuspend', [LocationUserController::class, 'unsuspend'])
        ->name('locations.users.unsuspend');
    Route::post('/locations/{location}/pending-joins/{pendingJoin}/approve', [LocationUserController::class, 'approveJoinRequest'])
        ->name('locations.pending-joins.approve');
    Route::post('/locations/{location}/pending-joins/{pendingJoin}/reject', [LocationUserController::class, 'rejectJoinRequest'])
        ->name('locations.pending-joins.reject');

    // Location join links routes
    Route::post('/locations/{location}/join-links', [LocationJoinController::class, 'store'])
        ->name('locations.join-links.store');
    Route::delete('/locations/{location}/join-links/{token}', [LocationJoinController::class, 'destroy'])
        ->name('locations.join-links.destroy');

    // Location member invitations routes
    Route::post('/locations/{location}/invitations', [LocationMemberInvitationController::class, 'store'])
        ->name('locations.invitations.store');
    Route::delete('/locations/{location}/invitations/{invitation}', [LocationMemberInvitationController::class, 'destroy'])
        ->name('locations.invitations.destroy');

    // Join location via token (public-ish, but requires auth).
    // Not gated by 'verified' — a freshly-registered user's email isn't verified yet,
    // and joining only creates a pending request that a location admin must approve anyway.
    Route::get('/locations/join/{token}', [LocationJoinController::class, 'show'])
        ->name('locations.join.show')
        ->withoutMiddleware('verified');
    Route::post('/locations/join/{token}', [LocationJoinController::class, 'join'])
        ->name('locations.join')
        ->withoutMiddleware('verified');

    // Accept invitation via token
    Route::get('/locations/invitations/{token}', [LocationMemberInvitationController::class, 'show'])
        ->name('locations.invitations.show');
    Route::post('/locations/invitations/{token}/accept', [LocationMemberInvitationController::class, 'accept'])
        ->name('locations.invitations.accept');

    // Access request routes
    Route::get('/locations/{location}/access-requests', [AccessRequestController::class, 'index'])
        ->name('locations.access-requests.index');
    Route::post('/locations/{location}/access-requests', [AccessRequestController::class, 'store'])
        ->name('locations.access-requests.store');
    Route::patch('/access-requests/{accessRequest}/approve', [AccessRequestController::class, 'approve'])
        ->name('access-requests.approve');
    Route::patch('/access-requests/{accessRequest}/reject', [AccessRequestController::class, 'reject'])
        ->name('access-requests.reject');

    // Trust relationship routes - GET routes (no rate limiting needed)
    Route::get('/locations/{location}/trust-relationships', [TrustRelationshipController::class, 'index'])
        ->name('locations.trust-relationships.index');
    Route::get('/locations/{location}/trust-relationships/{trustRelationship}', [TrustRelationshipController::class, 'show'])
        ->name('locations.trust-relationships.show');
    Route::get('/locations/{location}/trust-relationships/{trustRelationship}/export-csv', [TrustRelationshipController::class, 'exportCsv'])
        ->name('locations.trust-relationships.export-csv');
    Route::get('/locations/{location}/trust-requests/pending', [TrustRelationshipController::class, 'pending'])
        ->name('locations.trust-requests.pending');

    // Trust relationship routes - POST/PATCH/DELETE routes with rate limiting (30 requests per minute)
    // These are sensitive operations that should be rate limited
    Route::middleware(['throttle:30,1'])->group(function () {
        Route::post('/locations/{location}/trust-requests', [TrustRelationshipController::class, 'store'])
            ->name('locations.trust-requests.store');
        Route::patch('/trust-relationships/{trustRelationship}/approve', [TrustRelationshipController::class, 'approve'])
            ->name('trust-relationships.approve');
        Route::patch('/trust-relationships/{trustRelationship}/reject', [TrustRelationshipController::class, 'reject'])
            ->name('trust-relationships.reject');
        Route::delete('/locations/{location}/trust-relationships/{trustRelationship}', [TrustRelationshipController::class, 'destroy'])
            ->name('locations.trust-relationships.destroy');

        // Trust invitation token routes (rate limited)
        Route::post('/locations/{location}/trust-invitation-tokens', [TrustInvitationTokenController::class, 'store'])
            ->name('locations.trust-invitation-tokens.store');
        Route::delete('/locations/{location}/trust-invitation-tokens/{token}', [TrustInvitationTokenController::class, 'destroy'])
            ->name('locations.trust-invitation-tokens.destroy');

        // Trust invitation public routes - POST (rate limited)
        Route::post('/trust-invitations/{token}/request', [TrustInvitationController::class, 'request'])
            ->name('trust-invitations.request');

        // Trust account settings route (rate limited). Balance changes go through
        // adjustment requests below, which the other location approves.
        Route::patch('/locations/{location}/trust-accounts/{trustedLocation}', [TrustAccountController::class, 'update'])
            ->name('locations.trust-accounts.update');

        // Trust balance adjustment request routes (rate limited)
        Route::post('/locations/{location}/trust-balance-adjustment-requests/{trustedLocation}/request-credit', [TrustBalanceAdjustmentRequestController::class, 'requestCredit'])
            ->name('locations.trust-balance-adjustment-requests.request-credit');
        Route::post('/locations/{location}/trust-balance-adjustment-requests/{trustedLocation}/request-debit', [TrustBalanceAdjustmentRequestController::class, 'requestDebit'])
            ->name('locations.trust-balance-adjustment-requests.request-debit');
        Route::post('/locations/{location}/trust-balance-adjustment-requests/{adjustmentRequest}/approve', [TrustBalanceAdjustmentRequestController::class, 'approve'])
            ->name('locations.trust-balance-adjustment-requests.approve');
        Route::post('/locations/{location}/trust-balance-adjustment-requests/{adjustmentRequest}/reject', [TrustBalanceAdjustmentRequestController::class, 'reject'])
            ->name('locations.trust-balance-adjustment-requests.reject');
    });

    // Trust invitation token routes - GET (no rate limiting)
    Route::get('/locations/{location}/trust-invitation-tokens', [TrustInvitationTokenController::class, 'index'])
        ->name('locations.trust-invitation-tokens.index');

    // Trust invitation public routes - GET (no rate limiting)
    Route::get('/trust-invitations/{token}', [TrustInvitationController::class, 'show'])
        ->name('trust-invitations.show');

    // Trusted inventory browsing routes
    Route::get('/trusted-inventory/{trustedLocation}', [TrustedInventoryController::class, 'index'])
        ->name('trusted-inventory.index');

    // Category routes
    Route::get('/locations/{location}/categories', [CategoryController::class, 'index'])
        ->name('locations.categories.index');
    Route::get('/locations/{location}/categories/create', [CategoryController::class, 'create'])
        ->name('locations.categories.create');
    Route::post('/locations/{location}/categories', [CategoryController::class, 'store'])
        ->name('locations.categories.store');
    Route::post('/locations/{location}/categories/reorder', [CategoryController::class, 'reorder'])
        ->name('locations.categories.reorder');
    Route::get('/locations/{location}/categories/{category}', [CategoryController::class, 'show'])
        ->name('locations.categories.show');
    Route::get('/locations/{location}/categories/{category}/edit', [CategoryController::class, 'edit'])
        ->name('locations.categories.edit');
    Route::patch('/locations/{location}/categories/{category}', [CategoryController::class, 'update'])
        ->name('locations.categories.update');
    Route::delete('/locations/{location}/categories/{category}', [CategoryController::class, 'destroy'])
        ->name('locations.categories.destroy');
    Route::patch('/locations/{location}/categories/{category}/move', [CategoryController::class, 'move'])
        ->name('locations.categories.move');

    // Vendor routes - GET (no rate limiting)
    Route::get('/vendors', [VendorController::class, 'index'])
        ->name('vendors.index');
    Route::get('/vendors/create', [VendorController::class, 'create'])
        ->name('vendors.create');
    Route::get('/vendors/{vendor}', [VendorController::class, 'show'])
        ->name('vendors.show');
    Route::get('/vendors/{vendor}/edit', [VendorController::class, 'edit'])
        ->name('vendors.edit');
    Route::get('/locations/{location}/vendors', [VendorController::class, 'forLocation'])
        ->name('locations.vendors.index');

    // Vendor routes - POST/PATCH/DELETE with rate limiting (30 requests per minute)
    Route::middleware(['throttle:30,1'])->group(function () {
        Route::post('/vendors', [VendorController::class, 'store'])
            ->name('vendors.store');
        Route::patch('/vendors/{vendor}', [VendorController::class, 'update'])
            ->name('vendors.update');
        Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy'])
            ->name('vendors.destroy');

        // Location-specific vendor routes (rate limited)
        Route::post('/locations/{location}/vendors/quick', [VendorController::class, 'storeQuick'])
            ->name('locations.vendors.store-quick');

        // Location-specific vendor notes (rate limited)
        Route::post('/locations/{location}/vendors/{vendor}/notes', [LocationVendorNoteController::class, 'store'])
            ->name('locations.vendors.notes.store');
        Route::delete('/locations/{location}/vendors/{vendor}/notes', [LocationVendorNoteController::class, 'destroy'])
            ->name('locations.vendors.notes.destroy');

        // Location-specific vendor contacts (rate limited)
        Route::post('/locations/{location}/vendors/{vendor}/contacts', [VendorContactController::class, 'store'])
            ->name('locations.vendors.contacts.store');
        Route::put('/locations/{location}/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'update'])
            ->name('locations.vendors.contacts.update');
        Route::delete('/locations/{location}/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'destroy'])
            ->name('locations.vendors.contacts.destroy');

        // Location contacts (rate limited)
        Route::post('/locations/{location}/contacts', [LocationContactController::class, 'store'])
            ->name('locations.contacts.store');
        Route::put('/locations/{location}/contacts/{contact}', [LocationContactController::class, 'update'])
            ->name('locations.contacts.update');
        Route::delete('/locations/{location}/contacts/{contact}', [LocationContactController::class, 'destroy'])
            ->name('locations.contacts.destroy');
    });

    // Storage location routes
    Route::get('/locations/{location}/storage-locations', [StorageLocationController::class, 'index'])
        ->name('locations.storage-locations.index');
    Route::get('/locations/{location}/robots', [RobotPartsController::class, 'index'])
        ->name('locations.robots.index');
    Route::get('/locations/{location}/robots/{storageLocation}', [RobotPartsController::class, 'show'])
        ->name('locations.robots.show');
    Route::post('/locations/{location}/storage-locations', [StorageLocationController::class, 'store'])
        ->name('locations.storage-locations.store');
    Route::patch('/locations/{location}/storage-locations/{storageLocation}', [StorageLocationController::class, 'update'])
        ->name('locations.storage-locations.update');
    Route::delete('/locations/{location}/storage-locations/{storageLocation}', [StorageLocationController::class, 'destroy'])
        ->name('locations.storage-locations.destroy');
    Route::post('/locations/{location}/storage-locations/reorder', [StorageLocationController::class, 'reorder'])
        ->name('locations.storage-locations.reorder');
    Route::patch('/locations/{location}/storage-location-mode', [StorageLocationController::class, 'updateMode'])
        ->name('locations.storage-location-mode.update');

    // Item import routes (must be before {item} routes to avoid matching "import" as an item ID)
    Route::get('/locations/{location}/items/import', [ItemImportController::class, 'index'])
        ->name('locations.items.import.index');
    Route::post('/locations/{location}/items/import/upload', [ItemImportController::class, 'uploadFile'])
        ->name('locations.items.import.upload');
    Route::get('/locations/{location}/items/import/template', [ItemImportController::class, 'downloadTemplate'])
        ->name('locations.items.import.template');
    Route::get('/locations/{location}/items/import/{session}/parse', [ItemImportController::class, 'parseFile'])
        ->name('locations.items.import.parse');
    Route::get('/locations/{location}/items/import/{session}/suggested-mappings', [ItemImportController::class, 'getSuggestedMappings'])
        ->name('locations.items.import.suggested-mappings');
    Route::post('/locations/{location}/items/import/{session}/mapping', [ItemImportController::class, 'saveMapping'])
        ->name('locations.items.import.mapping');
    Route::get('/locations/{location}/items/import/{session}/validate', [ItemImportController::class, 'validateData'])
        ->name('locations.items.import.validate');
    Route::get('/locations/{location}/items/import/{session}/preview', [ItemImportController::class, 'previewImport'])
        ->name('locations.items.import.preview');
    Route::post('/locations/{location}/items/import/{session}/execute', [ItemImportController::class, 'executeImport'])
        ->name('locations.items.import.execute');
    Route::get('/locations/{location}/items/import/{session}/errors', [ItemImportController::class, 'downloadErrors'])
        ->name('locations.items.import.errors');
    Route::delete('/locations/{location}/items/import/{session}', [ItemImportController::class, 'destroy'])
        ->name('locations.items.import.destroy');

    // Item routes
    Route::get('/locations/{location}/items', [ItemController::class, 'index'])
        ->name('locations.items.index');
    Route::get('/locations/{location}/items/search', [ItemController::class, 'search'])
        ->name('locations.items.search');
    Route::get('/locations/{location}/items/export', [ItemController::class, 'export'])
        ->name('locations.items.export');
    Route::get('/locations/{location}/items/create', [ItemController::class, 'create'])
        ->name('locations.items.create');
    Route::get('/locations/{location}/items/inventory', [ItemController::class, 'inventory'])
        ->name('locations.items.inventory.index');
    Route::post('/locations/{location}/items/inventory', [ItemController::class, 'storeInventory'])
        ->name('locations.items.inventory.store');
    Route::get('/locations/{location}/items/clone-search', [ItemController::class, 'cloneSearch'])
        ->name('locations.items.clone-search');
    Route::post('/locations/{location}/items/duplicate-check', [ItemController::class, 'duplicateCheck'])
        ->name('locations.items.duplicate-check');
    Route::post('/locations/{location}/items', [ItemController::class, 'store'])
        ->name('locations.items.store');
    Route::get('/locations/{location}/items/{item}', [ItemController::class, 'show'])
        ->name('locations.items.show');
    Route::get('/locations/{location}/items/{item}/edit', [ItemController::class, 'edit'])
        ->name('locations.items.edit');
    Route::patch('/locations/{location}/items/{item}', [ItemController::class, 'update'])
        ->name('locations.items.update');
    Route::delete('/locations/{location}/items/{item}', [ItemController::class, 'destroy'])
        ->name('locations.items.destroy');
    Route::post('/locations/{location}/items/{item}/adjust', [ItemController::class, 'adjust'])
        ->name('locations.items.adjust');
    Route::post('/locations/{location}/items/{item}/review/flag', [ItemController::class, 'flagReview'])
        ->name('locations.items.review.flag');
    Route::post('/locations/{location}/items/{item}/review/resolve', [ItemController::class, 'resolveReview'])
        ->name('locations.items.review.resolve');
    Route::post('/locations/{location}/items/{item}/move-quantity', [ItemController::class, 'moveQuantity'])
        ->name('locations.items.move-quantity');
    Route::post('/locations/{location}/items/{item}/put-on-robot', [ItemController::class, 'putOnRobot'])
        ->name('locations.items.put-on-robot');
    Route::post('/locations/{location}/items/{item}/take-off-robot', [ItemController::class, 'takeOffRobot'])
        ->name('locations.items.take-off-robot');
    Route::post('/locations/{location}/items/{item}/photo', [ItemController::class, 'uploadPhoto'])
        ->name('locations.items.upload-photo');

    // Item checkout routes
    Route::get('/locations/{location}/checkouts', [ItemCheckoutController::class, 'index'])
        ->name('locations.checkouts.index');
    Route::post('/locations/{location}/items/{item}/checkout', [ItemCheckoutController::class, 'checkout'])
        ->name('locations.items.checkout');
    Route::post('/locations/{location}/items/{item}/checkouts/{checkout}/checkin', [ItemCheckoutController::class, 'checkin'])
        ->name('locations.items.checkin');

    // Shopping List routes
    Route::get('/locations/{location}/shopping-list', [ShoppingListController::class, 'index'])
        ->name('locations.shopping-list.index');
    Route::post('/locations/{location}/shopping-list', [ShoppingListController::class, 'store'])
        ->middleware(['throttle:60,1'])
        ->name('locations.shopping-list.store');
    Route::post('/locations/{location}/shopping-list/import-bom', [ShoppingListController::class, 'importBom'])
        ->middleware(['throttle:10,1'])
        ->name('locations.shopping-list.import-bom');
    Route::post('/locations/{location}/shopping-list/cart-link', [ShoppingListController::class, 'cartLink'])
        ->middleware(['throttle:20,1'])
        ->name('locations.shopping-list.cart-link');
    Route::patch('/locations/{location}/shopping-list/{shoppingListItem}', [ShoppingListController::class, 'update'])
        ->middleware(['throttle:60,1'])
        ->name('locations.shopping-list.update');
    Route::delete('/locations/{location}/shopping-list/{shoppingListItem}', [ShoppingListController::class, 'destroy'])
        ->middleware(['throttle:60,1'])
        ->name('locations.shopping-list.destroy');
    Route::post('/locations/{location}/items/{item}/add-to-shopping-list', [ShoppingListController::class, 'addItem'])
        ->middleware(['throttle:60,1'])
        ->name('locations.items.add-to-shopping-list');

    // Team finances (#297)
    Route::get('/locations/{location}/finances', [FinanceController::class, 'index'])
        ->name('locations.finances.index');
    Route::get('/locations/{location}/finances/budget', [FinanceBudgetController::class, 'index'])
        ->name('locations.finances.budget.index');
    Route::get('/locations/{location}/finances/transactions', [FinanceTransactionController::class, 'index'])
        ->name('locations.finances.transactions.index');
    Route::middleware(['throttle:60,1'])->group(function () {
        Route::post('/locations/{location}/finances/accounts', [FinanceController::class, 'storeAccount'])
            ->name('locations.finances.accounts.store');
        Route::patch('/locations/{location}/finances/accounts/{account}', [FinanceController::class, 'updateAccount'])
            ->name('locations.finances.accounts.update');
        Route::delete('/locations/{location}/finances/accounts/{account}', [FinanceController::class, 'destroyAccount'])
            ->name('locations.finances.accounts.destroy');
        Route::post('/locations/{location}/finances/categories', [FinanceController::class, 'storeCategory'])
            ->name('locations.finances.categories.store');
        Route::patch('/locations/{location}/finances/categories/{financeCategory}', [FinanceController::class, 'updateCategory'])
            ->name('locations.finances.categories.update');
        Route::delete('/locations/{location}/finances/categories/{financeCategory}', [FinanceController::class, 'destroyCategory'])
            ->name('locations.finances.categories.destroy');
        Route::put('/locations/{location}/finances/category-mappings', [FinanceController::class, 'updateMappings'])
            ->name('locations.finances.category-mappings.update');
        Route::post('/locations/{location}/finances/budget', [FinanceBudgetController::class, 'store'])
            ->name('locations.finances.budget.store');
        Route::patch('/locations/{location}/finances/budget/{budgetLine}', [FinanceBudgetController::class, 'update'])
            ->name('locations.finances.budget.update');
        Route::delete('/locations/{location}/finances/budget/{budgetLine}', [FinanceBudgetController::class, 'destroy'])
            ->name('locations.finances.budget.destroy');
        Route::post('/locations/{location}/finances/transactions', [FinanceTransactionController::class, 'store'])
            ->name('locations.finances.transactions.store');
        Route::patch('/locations/{location}/finances/transactions/{transaction}', [FinanceTransactionController::class, 'update'])
            ->name('locations.finances.transactions.update');
        Route::delete('/locations/{location}/finances/transactions/{transaction}', [FinanceTransactionController::class, 'destroy'])
            ->name('locations.finances.transactions.destroy');
    });

    // Purchase Order routes
    Route::get('/locations/{location}/purchase-orders', [PurchaseOrderController::class, 'index'])
        ->name('locations.purchase-orders.index');
    Route::get('/locations/{location}/purchase-orders/create', [PurchaseOrderController::class, 'create'])
        ->name('locations.purchase-orders.create');
    Route::post('/locations/{location}/purchase-orders', [PurchaseOrderController::class, 'store'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.store');
    Route::get('/locations/{location}/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
        ->name('locations.purchase-orders.show');
    Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])
        ->name('locations.purchase-orders.edit');
    Route::patch('/locations/{location}/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.update');
    Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])
        ->name('locations.purchase-orders.receive');
    Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'processReceive'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.process-receive');
    Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'unreceive'])
        ->name('locations.purchase-orders.unreceive');
    Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/unreceive', [PurchaseOrderController::class, 'processUnreceive'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.process-unreceive');
    Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/subscribe', [PurchaseOrderController::class, 'subscribe'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.subscribe');
    Route::delete('/locations/{location}/purchase-orders/{purchaseOrder}/unsubscribe', [PurchaseOrderController::class, 'unsubscribe'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.unsubscribe');
    Route::patch('/locations/{location}/purchase-orders/{purchaseOrder}/status', [PurchaseOrderController::class, 'updateStatus'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.update-status');
    Route::get('/locations/{location}/purchase-orders/{purchaseOrder}/confirmation', [PurchaseOrderController::class, 'downloadConfirmation'])
        ->name('locations.purchase-orders.download-confirmation');
    Route::post('/locations/{location}/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])
        ->middleware(['throttle:30,1'])
        ->name('locations.purchase-orders.cancel');

    // Transfer routes - GET routes (no rate limiting needed)
    Route::get('/locations/{location}/transfers', [TransferController::class, 'index'])
        ->name('locations.transfers.index');
    Route::get('/locations/{location}/transfers/create', [TransferController::class, 'create'])
        ->name('locations.transfers.create');
    Route::get('/locations/{location}/transfers/location-data', [TransferController::class, 'getLocationData'])
        ->name('locations.transfers.location-data');
    Route::get('/locations/{location}/transfers/join', [TransferJoinController::class, 'showJoinForm'])
        ->name('locations.transfers.join');
    Route::get('/locations/{location}/transfers/items-from/{sourceLocation}', [TransferController::class, 'getItemsFromLocation'])
        ->name('locations.transfers.items-from');
    Route::get('/locations/{location}/transfers/{transfer}', [TransferController::class, 'show'])
        ->name('locations.transfers.show');
    Route::get('/locations/{location}/transfers/{transfer}/configure-receipt', [TransferCompletionController::class, 'configureReceipt'])
        ->name('locations.transfers.configure-receipt');
    Route::get('/locations/{location}/transfers/{transfer}/export-pdf', [TransferController::class, 'exportPdf'])
        ->name('locations.transfers.export-pdf');

    // Transfer routes - POST routes with rate limiting (60 requests per minute)
    // These perform complex database operations and should be rate limited
    Route::middleware(['throttle:60,1'])->group(function () {
        Route::post('/locations/{location}/transfers/prepare-cart', [TransferController::class, 'prepareCartTransfer'])
            ->name('locations.transfers.prepare-cart');
        Route::post('/locations/{location}/transfers/join', [TransferJoinController::class, 'joinWithPairingCode'])
            ->name('locations.transfers.join.submit');
        Route::post('/locations/{location}/transfers/lookup-code', [TransferJoinController::class, 'lookupPairingCode'])
            ->name('locations.transfers.lookup-code');
        Route::post('/locations/{location}/transfers/suggested-matches', [TransferCompletionController::class, 'getSuggestedMatches'])
            ->name('locations.transfers.suggested-matches');
        Route::post('/locations/{location}/transfers', [TransferController::class, 'store'])
            ->name('locations.transfers.store');
        Route::post('/locations/{location}/transfers/{transfer}/approve', [TransferApprovalController::class, 'approve'])
            ->name('locations.transfers.approve');
        Route::post('/locations/{location}/transfers/{transfer}/sender-approve', [TransferApprovalController::class, 'senderApprove'])
            ->name('locations.transfers.sender-approve');
        Route::post('/locations/{location}/transfers/{transfer}/receiver-approve', [TransferApprovalController::class, 'receiverApprove'])
            ->name('locations.transfers.receiver-approve');
        Route::post('/locations/{location}/transfers/{transfer}/reject', [TransferApprovalController::class, 'reject'])
            ->name('locations.transfers.reject');
        Route::post('/locations/{location}/transfers/{transfer}/cancel', [TransferApprovalController::class, 'cancel'])
            ->name('locations.transfers.cancel');
        Route::post('/locations/{location}/transfers/{transfer}/accept-return', [TransferApprovalController::class, 'acceptReturn'])
            ->name('locations.transfers.accept-return');
        Route::post('/locations/{location}/transfers/{transfer}/withdraw-return', [TransferApprovalController::class, 'withdrawReturn'])
            ->name('locations.transfers.withdraw-return');
        Route::post('/locations/{location}/transfers/{transfer}/complete', [TransferCompletionController::class, 'complete'])
            ->name('locations.transfers.complete');
        Route::post('/locations/{location}/transfers/{transfer}/return', [TransferCompletionController::class, 'returnLoan'])
            ->name('locations.transfers.return');
        Route::post('/locations/{location}/transfers/{transfer}/approve-price-override', [TransferApprovalController::class, 'approvePriceOverride'])
            ->name('locations.transfers.approve-price-override');
        Route::post('/locations/{location}/transfers/{transfer}/reject-price-override', [TransferApprovalController::class, 'rejectPriceOverride'])
            ->name('locations.transfers.reject-price-override');
    });

    // Notification routes
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])
        ->name('notifications.destroy');

    // Notification preference routes
    Route::get('/notification-preferences', [NotificationPreferenceController::class, 'index'])
        ->name('notification-preferences.index');
    Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update'])
        ->name('notification-preferences.update');
    Route::delete('/notification-preferences', [NotificationPreferenceController::class, 'destroy'])
        ->name('notification-preferences.destroy');
});

// Admin routes (require system admin privileges)
Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    // Global vendor approval requests
    Route::get('/global-vendor-requests', [GlobalVendorApprovalController::class, 'index'])
        ->name('global-vendor-requests.index');
    Route::post('/global-vendor-requests/{vendor}/approve', [GlobalVendorApprovalController::class, 'approve'])
        ->name('global-vendor-requests.approve');
    Route::post('/global-vendor-requests/{vendor}/reject', [GlobalVendorApprovalController::class, 'reject'])
        ->name('global-vendor-requests.reject');

    // Global vendor management
    Route::patch('/global-vendors/{vendor}', [GlobalVendorApprovalController::class, 'update'])
        ->name('global-vendors.update');

    // Founder invitations: invite someone new to sign up and create their team (#256)
    Route::get('/founder-invitations', [FounderInvitationAdminController::class, 'index'])
        ->name('founder-invitations.index');
    Route::post('/founder-invitations', [FounderInvitationAdminController::class, 'store'])
        ->name('founder-invitations.store');
    Route::post('/founder-invitations/{invitation}/resend', [FounderInvitationAdminController::class, 'resend'])
        ->name('founder-invitations.resend');
    Route::delete('/founder-invitations/{invitation}', [FounderInvitationAdminController::class, 'destroy'])
        ->name('founder-invitations.destroy');
});

// Founder invitation link from the email (#256): leads to registration with the invited email
Route::get('/founder-invitations/{token}', [FounderInvitationController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('founder-invitations.show');

require __DIR__.'/auth.php';
