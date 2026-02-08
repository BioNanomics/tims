<?php

use App\Http\Controllers\Api\ProductScraperController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum'])->get('/user', function (Request $request) {
    return $request->user();
});

// Product scraper endpoint with rate limiting (10 requests per minute)
// Uses 'auth' middleware for session-based authentication (Inertia.js SPA)
Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/scrape-product', [ProductScraperController::class, 'scrape']);
});

